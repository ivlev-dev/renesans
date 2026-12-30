<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Renesans\Redis\RedisClient;

final class RedisEmailVerificationStore implements EmailVerificationStoreInterface
{
    private const int SCAN_COUNT = 200;

    private const int MAX_SCAN_ITERATIONS = 1000000;

    private const string SAVE_SCRIPT = <<<'LUA'
local old = redis.call('SMEMBERS', KEYS[1])
for i = 1, #old do
    if old[i] ~= '' then
        redis.call('DEL', ARGV[1] .. old[i])
    end
end
redis.call('DEL', KEYS[1])
redis.call('SETEX', KEYS[2], ARGV[2], ARGV[3])
redis.call('SADD', KEYS[1], ARGV[4])
redis.call('EXPIRE', KEYS[1], ARGV[2])
return 1
LUA;

    private const string CONSUME_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then
    return false
end
redis.call('DEL', KEYS[1])
local ok, data = pcall(cjson.decode, raw)
if ok and type(data) == 'table' and type(data.uk) == 'string' then
    redis.call('SREM', ARGV[1] .. data.uk, ARGV[2])
    return {raw, '1'}
end
return {raw, '0'}
LUA;

    private const string DELETE_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then
    return false
end
redis.call('DEL', KEYS[1])
local ok, data = pcall(cjson.decode, raw)
if ok and type(data) == 'table' then
    if type(data.uk) == 'string' then
        redis.call('SREM', ARGV[1] .. data.uk, ARGV[2])
        return {raw, '1'}
    end
    if type(data.userId) == 'string' and data.userId ~= '' then
        return {raw, '0'}
    end
end
return {raw, '1'}
LUA;

    private const string DELETE_FOR_USER_SCRIPT = <<<'LUA'
local members = redis.call('SMEMBERS', KEYS[1])
for i = 1, #members do
    if members[i] ~= '' then
        redis.call('DEL', ARGV[1] .. members[i])
    end
end
redis.call('DEL', KEYS[1])
return #members
LUA;

    private const string GC_SCRIPT = <<<'LUA'
local cursor = '0'
local removed = 0
local tokenPrefix = ARGV[1]
local userPrefix = ARGV[2]
local now = tonumber(ARGV[3])
local pattern = ARGV[4]
repeat
    local response = redis.call('SCAN', cursor, 'MATCH', pattern, 'COUNT', 200)
    cursor = response[1]
    local keys = response[2]
    for i = 1, #keys do
        local key = keys[i]
        local raw = redis.call('GET', key)
        local remove = false
        local data = nil
        if not raw then
            remove = true
        else
            local ok, decoded = pcall(cjson.decode, raw)
            if ok and type(decoded) == 'table' and type(decoded.userId) == 'string' and decoded.userId ~= '' and type(decoded.expiresAt) == 'number' and decoded.expiresAt >= 0 and type(decoded.createdAt) == 'number' and decoded.createdAt >= 0 then
                data = decoded
                if decoded.expiresAt <= now then
                    remove = true
                end
            else
                remove = true
                if ok and type(decoded) == 'table' then
                    data = decoded
                end
            end
        end
        if remove then
            redis.call('DEL', key)
            removed = removed + 1
            if data ~= nil and type(data.uk) == 'string' then
                redis.call('SREM', userPrefix .. data.uk, string.sub(key, #tokenPrefix + 1))
            end
        end
    end
until cursor == '0'
return removed
LUA;

    private const string PRUNE_SCRIPT = <<<'LUA'
local cursor = '0'
local tokenPrefix = ARGV[1]
local pattern = ARGV[2]
repeat
    local response = redis.call('SCAN', cursor, 'MATCH', pattern, 'COUNT', 200)
    cursor = response[1]
    local keys = response[2]
    for i = 1, #keys do
        local userKey = keys[i]
        local members = redis.call('SMEMBERS', userKey)
        local remaining = 0
        for j = 1, #members do
            local member = members[j]
            if member == '' or redis.call('EXISTS', tokenPrefix .. member) == 0 then
                redis.call('SREM', userKey, member)
            else
                remaining = remaining + 1
            end
        end
        if remaining == 0 then
            redis.call('DEL', userKey)
        end
    end
until cursor == '0'
return 1
LUA;

    private readonly string $prefix;

    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:auth:email-verification:',
        ?\Closure $clock = null,
    ) {
        if ($prefix === '') {
            throw new InvalidArgumentException('Redis email verification prefix must not be empty.');
        }

        $this->prefix = $prefix;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function save(EmailVerificationToken $token): void
    {
        $ttl = $token->expiresAt - $this->now();

        if ($ttl <= 0) {
            $this->deleteForUser($token->userId);

            return;
        }

        $userId = $token->userId;
        $userHash = hash('sha256', $userId);
        $userKey = $this->userPrefix() . $userHash;
        $key = $this->tokenKey($token->tokenHash);
        $payload = json_encode([
            'userId' => $userId,
            'expiresAt' => $token->expiresAt,
            'createdAt' => $token->createdAt,
            'email' => $token->email,
            'uk' => $userHash,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $tokenPrefix = $this->tokenPrefix();
        $redis = $this->redis;

        $this->execute(fn (): mixed => $redis->eval(
            self::SAVE_SCRIPT,
            [$userKey, $key],
            [$tokenPrefix, $ttl, $payload, $token->tokenHash],
        ));
    }

    public function findByTokenHash(string $tokenHash): ?EmailVerificationToken
    {
        if ($tokenHash === '' || str_contains($tokenHash, "\0")) {
            return null;
        }

        $key = $this->tokenKey($tokenHash);
        $raw = $this->execute(fn (): mixed => $this->redis->get($key));

        if (!is_string($raw)) {
            if ($raw !== null) {
                $this->execute(fn (): mixed => $this->redis->del($key));
            }

            return null;
        }

        $token = $this->decode($tokenHash, $raw);

        if ($token === null) {
            $this->execute(fn (): mixed => $this->redis->del($key));
        }

        return $token;
    }

    public function consume(string $tokenHash, int $now): ?EmailVerificationToken
    {
        if ($tokenHash === '' || str_contains($tokenHash, "\0")) {
            return null;
        }

        $redis = $this->redis;
        $response = $this->execute(fn (): mixed => $redis->eval(
            self::CONSUME_SCRIPT,
            [$this->tokenKey($tokenHash)],
            [$this->userPrefix(), $tokenHash],
        ));

        if (!is_array($response) || !isset($response[0]) || !is_string($response[0])) {
            return null;
        }

        $raw = $response[0];
        $indexed = isset($response[1]) && $response[1] === '1';
        $token = $this->decode($tokenHash, $raw);

        if ($token === null) {
            return null;
        }

        if (!$indexed) {
            $redis = $this->redis;
            $this->execute(fn (): mixed => $redis->srem($this->userKey($token->userId), $tokenHash));
        }

        if ($token->isExpired($now)) {
            return null;
        }

        return $token;
    }

    public function deleteByTokenHash(string $tokenHash): bool
    {
        if ($tokenHash === '' || str_contains($tokenHash, "\0")) {
            return false;
        }

        $redis = $this->redis;
        $response = $this->execute(fn (): mixed => $redis->eval(
            self::DELETE_SCRIPT,
            [$this->tokenKey($tokenHash)],
            [$this->userPrefix(), $tokenHash],
        ));

        if (!is_array($response) || !isset($response[0]) || !is_string($response[0])) {
            return false;
        }

        $indexed = isset($response[1]) && $response[1] === '1';

        if (!$indexed) {
            $userId = null;

            try {
                $decoded = json_decode($response[0], true, 32, JSON_THROW_ON_ERROR);

                if (is_array($decoded) && is_string($decoded['userId'] ?? null)) {
                    $userId = $decoded['userId'];
                }
            } catch (\JsonException) {
                // Malformed cached JSON is treated as a missing entry.
            }

            if ($userId !== null && $userId !== '') {
                $redis = $this->redis;
                $this->execute(fn (): mixed => $redis->srem($this->userKey($userId), $tokenHash));
            }
        }

        return true;
    }

    public function deleteForUser(string $userId): void
    {
        if ($userId === '') {
            return;
        }

        $userKey = $this->userKey($userId);
        $tokenPrefix = $this->tokenPrefix();
        $redis = $this->redis;

        $this->execute(fn (): mixed => $redis->eval(
            self::DELETE_FOR_USER_SCRIPT,
            [$userKey],
            [$tokenPrefix],
        ));
    }

    public function gc(int $now): int
    {
        if ($now < 0) {
            throw new InvalidArgumentException('Email verification token GC timestamp must not be negative.');
        }

        $redis = $this->redis;
        $result = $this->execute(fn (): mixed => $redis->eval(
            self::GC_SCRIPT,
            [],
            [$this->tokenPrefix(), $this->userPrefix(), $now, $this->globPattern($this->tokenPrefix())],
        ));

        $redis = $this->redis;
        $this->execute(fn (): mixed => $redis->eval(
            self::PRUNE_SCRIPT,
            [],
            [$this->tokenPrefix(), $this->globPattern($this->userPrefix())],
        ));

        return is_int($result) ? $result : (is_string($result) ? (int) $result : 0);
    }

    public function count(): int
    {
        return count($this->scanKeys($this->globPattern($this->tokenPrefix())));
    }

    private function decode(string $tokenHash, string $raw): ?EmailVerificationToken
    {
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($data)) {
            return null;
        }

        $userId = $data['userId'] ?? null;
        $expiresAt = $data['expiresAt'] ?? null;
        $createdAt = $data['createdAt'] ?? 0;
        $email = $data['email'] ?? null;

        if (!is_string($userId) || $userId === '' || !is_int($expiresAt) || !is_int($createdAt)) {
            return null;
        }

        if ($email !== null && (!is_string($email) || $email === '')) {
            return null;
        }

        try {
            return new EmailVerificationToken($userId, $tokenHash, $expiresAt, $createdAt, $email);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function scanKeys(string $pattern): array
    {
        $cursor = '0';
        $iterations = 0;
        $keys = [];

        do {
            $response = $this->execute(
                fn (): mixed => $this->redis->command('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT),
            );

            if (
                !is_array($response)
                || !array_key_exists(0, $response)
                || !array_key_exists(1, $response)
                || !is_array($response[1])
            ) {
                throw new EmailVerificationException('Redis SCAN returned an unexpected response.');
            }

            $cursorRaw = $response[0];

            if (!is_string($cursorRaw) && !is_int($cursorRaw)) {
                throw new EmailVerificationException('Redis SCAN returned an unexpected cursor.');
            }

            $cursor = (string) $cursorRaw;

            foreach ($response[1] as $key) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
            }

            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new EmailVerificationException('Redis SCAN exceeded the maximum number of iterations.');
            }
        } while ($cursor !== '0');

        return $keys;
    }

    private function tokenPrefix(): string
    {
        return $this->prefix . 'token:';
    }

    private function userPrefix(): string
    {
        return $this->prefix . 'user:';
    }

    private function tokenKey(string $tokenHash): string
    {
        return $this->tokenPrefix() . $tokenHash;
    }

    private function userKey(string $userId): string
    {
        return $this->userPrefix() . hash('sha256', $userId);
    }

    private function globPattern(string $prefix): string
    {
        $escaped = '';

        foreach (str_split($prefix) as $character) {
            if (in_array($character, ['*', '?', '[', ']', '\\'], true)) {
                $escaped .= '\\';
            }

            $escaped .= $character;
        }

        return $escaped . '*';
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    /**
     * @param \Closure(): mixed $callback
     */
    private function execute(\Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (EmailVerificationException $exception) {
            throw $exception;
        } catch (\Throwable $error) {
            throw new EmailVerificationException('Redis email verification operation failed: ' . $error->getMessage(), 0, $error);
        }
    }
}
