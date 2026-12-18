<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Closure;
use InvalidArgumentException;
use JsonException;
use Renesans\Redis\RedisClient;

final class RedisTimeStepStore implements TimeStepStoreInterface
{
    private const int SCAN_COUNT = 200;

    private const int MAX_SCAN_ITERATIONS = 1000000;

    private const string RESERVE_SCRIPT = <<<'LUA'
local step = tonumber(ARGV[1])
local now = tonumber(ARGV[2])
local expiresAt = tonumber(ARGV[3])
local member = ARGV[4]
if expiresAt <= now then
    return 0
end
local last = redis.call('GET', KEYS[1])
if last and step <= tonumber(last) then
    return 0
end
local existing = redis.call('GET', KEYS[2])
if existing and tonumber(existing) > now then
    return 0
end
redis.call('SET', KEYS[1], ARGV[1])
local ttl = expiresAt - now
if ttl < 1 then
    ttl = 1
end
redis.call('SET', KEYS[2], ARGV[3], 'EX', ttl)
redis.call('ZADD', KEYS[3], ARGV[3], member)
return 1
LUA;

    private const string CLEANUP_SCRIPT = <<<'LUA'
local now = tonumber(ARGV[1])
local usedPrefix = ARGV[2]
local members = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', ARGV[1])
local removed = 0
for _, member in ipairs(members) do
    local ok, decoded = pcall(cjson.decode, member)
    if ok and type(decoded) == 'table' and #decoded == 2 and type(decoded[1]) == 'string' and decoded[1] ~= '' and not string.find(decoded[1], string.char(0), 1, true) and type(decoded[2]) == 'number' and decoded[2] >= 0 and decoded[2] == math.floor(decoded[2]) then
        local usedKey = usedPrefix .. decoded[1] .. ':' .. string.format('%.0f', decoded[2])
        local value = redis.call('GET', usedKey)
        if value and tonumber(value) <= now then
            redis.call('DEL', usedKey)
            removed = removed + 1
        end
    end
    redis.call('ZREM', KEYS[1], member)
end
return removed
LUA;

    private readonly Closure $clock;

    private readonly string $prefix;

    private readonly string $lastUsedPrefix;

    private readonly string $usedPrefix;

    private readonly string $expiryIndexKey;

    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:time_step:',
        ?Closure $clock = null,
    ) {
        if ($prefix === '' || str_contains($prefix, "\0")) {
            throw new InvalidArgumentException('Redis time step prefix must be a non-empty string without null bytes.');
        }

        $this->prefix = $prefix;
        $this->lastUsedPrefix = $prefix . 'last:';
        $this->usedPrefix = $prefix . 'used:';
        $this->expiryIndexKey = $prefix . 'expiry';
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function reserve(string $key, int $step, int $expiresAt): bool
    {
        self::assertKey($key);

        if ($step < 0) {
            throw new InvalidArgumentException('Time step must not be negative.');
        }

        $now = ($this->clock)();

        if ($expiresAt <= $now) {
            return false;
        }

        $member = self::encodeMember($key, $step);
        $result = $this->redis->eval(
            self::RESERVE_SCRIPT,
            [$this->lastUsedKey($key), $this->usedKey($key, $step), $this->expiryIndexKey],
            [(string) $step, (string) $now, (string) $expiresAt, $member],
        );

        return (int) $result === 1;
    }

    public function cleanup(int $now): int
    {
        $result = $this->redis->eval(
            self::CLEANUP_SCRIPT,
            [$this->expiryIndexKey],
            [(string) $now, $this->usedPrefix],
        );

        return (int) $result;
    }

    public function lastUsed(string $key): ?int
    {
        self::assertKey($key);
        $raw = $this->redis->get($this->lastUsedKey($key));

        if ($raw === null || preg_match('/^-?[0-9]+$/D', $raw) !== 1) {
            return null;
        }

        return (int) $raw;
    }

    public function clear(): void
    {
        $cursor = '0';
        $iterations = 0;

        do {
            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new TwoFactorException('Redis time step clear exceeded scan iteration limit.');
            }

            $result = $this->redis->command(
                'SCAN',
                $cursor,
                'MATCH',
                $this->prefix . '*',
                'COUNT',
                self::SCAN_COUNT,
            );

            if (!is_array($result) || count($result) < 2) {
                break;
            }

            $cursor = is_scalar($result[0]) ? (string) $result[0] : '0';
            $keys = $result[1];

            if (is_array($keys) && $keys !== []) {
                $normalized = [];

                foreach ($keys as $key) {
                    if (is_string($key) && $key !== '') {
                        $normalized[] = $key;
                    }
                }

                if ($normalized !== []) {
                    $this->redis->del(...$normalized);
                }
            }
        } while ($cursor !== '0');
    }

    private function lastUsedKey(string $key): string
    {
        return $this->lastUsedPrefix . $key;
    }

    private function usedKey(string $key, int $step): string
    {
        return $this->usedPrefix . $key . ':' . $step;
    }

    private static function encodeMember(string $key, int $step): string
    {
        try {
            return json_encode([$key, $step], JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new TwoFactorException('Unable to encode time step reservation.', 0, $error);
        }
    }

    private static function assertKey(string $key): void
    {
        if ($key === '' || str_contains($key, "\0")) {
            throw new InvalidArgumentException('Time step key must be a non-empty string without null bytes.');
        }
    }
}
