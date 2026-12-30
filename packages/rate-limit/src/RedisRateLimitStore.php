<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Renesans\Redis\Exception\CommandException;
use Renesans\Redis\Exception\RedisException;
use Renesans\Redis\RedisClient;

final class RedisRateLimitStore implements RateLimitStoreInterface
{
    /**
     * @var array<string, string>
     */
    private array $scriptShas = [];

    private const string FIXED_SCRIPT = <<<'LUA'
local now = tonumber(ARGV[1])
local limit = tonumber(ARGV[2])
local window = tonumber(ARGV[3])
local cost = tonumber(ARGV[4])
local peek = ARGV[5] == '1'
local windowStart = math.floor(now / window) * window
local resetAt = windowStart + window
local data = redis.call('HMGET', KEYS[1], 'used', 'window')
local used = tonumber(data[1] or '0')
local storedWindow = tonumber(data[2] or '-1')
if storedWindow ~= windowStart then
    used = 0
end
local allowed = 0
if used + cost <= limit then
    allowed = 1
end
local newUsed = used
if allowed == 1 and not peek then
    newUsed = used + cost
    redis.call('HSET', KEYS[1], 'used', tostring(newUsed), 'window', tostring(windowStart))
    local ttl = resetAt - now
    if ttl < 1 then
        ttl = 1
    end
    redis.call('PEXPIRE', KEYS[1], ttl * 1000)
end
local remaining = limit - newUsed
if remaining < 0 then
    remaining = 0
end
local retryAfter = 0
if allowed == 0 then
    retryAfter = resetAt - now
    if retryAfter < 1 then
        retryAfter = 1
    end
end
return {allowed, limit, remaining, resetAt, retryAfter, newUsed}
LUA;

    private const string SLIDING_SCRIPT = <<<'LUA'
local now = tonumber(ARGV[1])
local limit = tonumber(ARGV[2])
local window = tonumber(ARGV[3])
local cost = tonumber(ARGV[4])
local peek = ARGV[5] == '1'
local cutoff = now - window
local used = redis.call('ZCOUNT', KEYS[1], '(' .. tostring(cutoff), '+inf')
local allowed = 0
if used + cost <= limit then
    allowed = 1
end
local newUsed = used
if allowed == 1 and not peek then
    newUsed = used + cost
    redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', cutoff)
    for i = 0, cost - 1 do
        redis.call('ZADD', KEYS[1], now, tostring(now) .. ':' .. tostring(used + i))
    end
end
local entries = redis.call('ZRANGEBYSCORE', KEYS[1], '(' .. tostring(cutoff), '+inf', 'LIMIT', 0, 1, 'WITHSCORES')
local oldest = nil
if #entries >= 2 then
    oldest = tonumber(entries[2])
end
if oldest == nil then
    oldest = now
end
local resetAt = oldest + window
local retryAfter = 0
if allowed == 0 then
    retryAfter = resetAt - now
    if retryAfter < 1 then
        retryAfter = 1
    end
end
if allowed == 1 and not peek then
    local ttl = resetAt - now
    if ttl < 1 then
        ttl = 1
    end
    redis.call('PEXPIRE', KEYS[1], ttl * 1000)
end
local remaining = limit - newUsed
if remaining < 0 then
    remaining = 0
end
return {allowed, limit, remaining, resetAt, retryAfter, newUsed}
LUA;

    private const string TOKEN_BUCKET_SCRIPT = <<<'LUA'
local now = tonumber(ARGV[1])
local limit = tonumber(ARGV[2])
local window = tonumber(ARGV[3])
local cost = tonumber(ARGV[4])
local peek = ARGV[5] == '1'
local data = redis.call('HMGET', KEYS[1], 'tokens', 'ts')
local tokens = tonumber(data[1])
local ts = tonumber(data[2])
if tokens == nil or ts == nil then
    tokens = limit
    ts = now
end
local elapsed = now - ts
if elapsed < 0 then
    elapsed = 0
end
tokens = tokens + elapsed * limit / window
if tokens > limit then
    tokens = limit
end
local allowed = 0
if tokens + 1e-9 >= cost then
    allowed = 1
end
if allowed == 1 and not peek then
    tokens = tokens - cost
    if tokens < 0 then
        tokens = 0
    end
end
local remaining = math.floor(tokens + 1e-9)
if remaining > limit then
    remaining = limit
end
if remaining < 0 then
    remaining = 0
end
local used = limit - remaining
local resetAt = now + math.ceil((limit - tokens) * window / limit)
local retryAfter = 0
if allowed == 0 then
    retryAfter = math.ceil((cost - tokens) * window / limit)
    if retryAfter < 1 then
        retryAfter = 1
    end
end
if allowed == 1 and not peek then
    redis.call('HSET', KEYS[1], 'tokens', string.format('%.17g', tokens), 'ts', tostring(now))
    local ttl = resetAt - now
    if ttl < 1 then
        ttl = 1
    end
    redis.call('PEXPIRE', KEYS[1], ttl * 1000)
end
return {allowed, limit, remaining, resetAt, retryAfter, used}
LUA;

    public function __construct(
        private readonly RedisClient $client,
        private readonly string $keyPrefix = 'renesans:rate_limit:',
    ) {
        if (\trim($keyPrefix) === '') {
            throw new InvalidRateLimitException('Rate limit Redis key prefix must not be empty');
        }
    }

    public function attempt(RateLimitRule $rule, string $key, ?int $now = null): RateLimitResult
    {
        return $this->execute($rule, $key, $this->resolveNow($now), false);
    }

    public function peek(RateLimitRule $rule, string $key, ?int $now = null): RateLimitResult
    {
        return $this->execute($rule, $key, $this->resolveNow($now), true);
    }

    public function clear(string $key): void
    {
        if (\trim($key) === '') {
            throw new InvalidRateLimitException('Rate limit key must not be empty');
        }

        $keys = [];

        foreach (RateLimitAlgorithm::cases() as $algorithm) {
            $keys[] = $this->storageKey($algorithm, $key);
        }

        try {
            $this->client->del(...$keys);
        } catch (RedisException $exception) {
            throw new RateLimitStoreException('Failed to clear rate limit key in Redis', 0, $exception);
        }
    }

    public function keyPrefix(): string
    {
        return $this->keyPrefix;
    }

    private function execute(RateLimitRule $rule, string $key, int $now, bool $peek): RateLimitResult
    {
        if (\trim($key) === '') {
            throw new InvalidRateLimitException('Rate limit key must not be empty');
        }

        $storageKey = $this->storageKey($rule->algorithm, $key);
        $script = match ($rule->algorithm) {
            RateLimitAlgorithm::FixedWindow => self::FIXED_SCRIPT,
            RateLimitAlgorithm::SlidingWindow => self::SLIDING_SCRIPT,
            RateLimitAlgorithm::TokenBucket => self::TOKEN_BUCKET_SCRIPT,
        };

        try {
            $raw = $this->evalScript(
                $script,
                [$storageKey],
                [
                    $now,
                    $rule->maxAttempts,
                    $rule->decaySeconds,
                    $rule->cost,
                    $peek ? '1' : '0',
                ],
            );
        } catch (RedisException $exception) {
            throw new RateLimitStoreException('Rate limit store command failed', 0, $exception);
        }

        return $this->parseResult($raw, $rule, $key);
    }

    /**
     * @param list<string> $keys
     * @param list<mixed> $args
     */
    private function evalScript(string $script, array $keys, array $args): mixed
    {
        $sha = $this->scriptShas[$script] ??= \sha1($script);

        try {
            return $this->client->command(
                'EVALSHA',
                $sha,
                \count($keys),
                ...$keys,
                ...$args,
            );
        } catch (CommandException $exception) {
            if ($exception->errorType !== 'NOSCRIPT') {
                throw $exception;
            }

            return $this->client->eval($script, $keys, $args);
        }
    }

    private function parseResult(mixed $raw, RateLimitRule $rule, string $key): RateLimitResult
    {
        if (!\is_array($raw) || \count($raw) < 6) {
            throw new RateLimitStoreException('Rate limit store returned an unexpected response');
        }

        $values = \array_is_list($raw) ? $raw : \array_values($raw);
        $allowed = $this->intValue($values[0]);
        $limit = $this->intValue($values[1]);
        $remaining = $this->intValue($values[2]);
        $resetAt = $this->intValue($values[3]);
        $retryAfter = $this->intValue($values[4]);
        $used = $this->intValue($values[5]);

        return new RateLimitResult(
            $allowed === 1,
            $limit,
            $remaining,
            $resetAt,
            $retryAfter,
            $used,
            $rule->algorithm,
            $key,
        );
    }

    private function intValue(mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }

        if (\is_string($value) && \preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }

        throw new RateLimitStoreException('Rate limit store returned a non-integer value');
    }

    private function storageKey(RateLimitAlgorithm $algorithm, string $key): string
    {
        return $this->keyPrefix . $algorithm->value . ':' . $key;
    }

    private function resolveNow(?int $now): int
    {
        if ($now !== null) {
            if ($now < 0) {
                throw new InvalidRateLimitException('Rate limit timestamp must not be negative');
            }

            return $now;
        }

        return \time();
    }
}
