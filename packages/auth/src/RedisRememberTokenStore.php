<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Renesans\Auth\Contracts\AuthException;
use Renesans\Redis\RedisClient;

final class RedisRememberTokenStore implements RememberTokenStoreInterface
{
    private const int SCAN_COUNT = 200;

    private const int MAX_SCAN_ITERATIONS = 1000000;

    private const string SAVE_SCRIPT = <<<'LUA'
local old = redis.call('GET', KEYS[1])
if old then
    local ukPos = string.find(old, '"uk":"', 1, true)
    if ukPos then
        local start = ukPos + 6
        local endPos = string.find(old, '"', start, true)
        if endPos then
            local oldUk = string.sub(old, start, endPos - 1)
            if oldUk ~= ARGV[5] then
                redis.call('SREM', ARGV[6] .. oldUk, ARGV[3])
            end
        end
    else
        local ok, data = pcall(cjson.decode, old)
        if ok and type(data) == 'table' and type(data.userId) == 'string' and data.userId ~= ARGV[4] then
            return 'migrate:' .. data.userId
        end
    end
end
redis.call('SETEX', KEYS[1], ARGV[1], ARGV[2])
redis.call('SADD', KEYS[2], ARGV[3])
redis.call('EXPIRE', KEYS[2], ARGV[1])
redis.call('DEL', KEYS[3])
return 1
LUA;

    private const string DELETE_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
redis.call('DEL', KEYS[2])
if not raw then
    return 0
end
redis.call('DEL', KEYS[1])
local ok, data = pcall(cjson.decode, raw)
if ok and type(data) == 'table' then
    if type(data.uk) == 'string' then
        redis.call('SREM', ARGV[1] .. data.uk, ARGV[2])
    elseif type(data.userId) == 'string' and data.userId ~= '' then
        return 'legacy:' .. data.userId
    end
end
return 1
LUA;

    private const string CONSUME_SCRIPT = <<<'LUA'
local function ct_eq(a, b)
    if type(a) ~= 'string' or type(b) ~= 'string' or #a ~= #b then
        return false
    end
    local diff = 0
    for i = 1, #a do
        if string.byte(a, i) ~= string.byte(b, i) then
            diff = diff + 1
        end
    end
    return diff == 0
end
local raw = redis.call('GET', KEYS[1])
if not raw then
    local consumed = redis.call('GET', KEYS[2])
    if consumed then
        local okc, consumedData = pcall(cjson.decode, consumed)
        if okc and type(consumedData) == 'table' and type(consumedData.userId) == 'string' and consumedData.userId ~= '' and ct_eq(consumedData.validatorHash, ARGV[1]) then
            return {'reuse', consumedData.userId}
        end
    end
    return {'rejected'}
end
local ok, data = pcall(cjson.decode, raw)
if not ok or type(data) ~= 'table' then
    redis.call('DEL', KEYS[1])
    return {'rejected'}
end
local userId = data.userId
local validatorHash = data.validatorHash
local expiresAt = tonumber(data.expiresAt)
if type(userId) ~= 'string' or userId == '' or type(validatorHash) ~= 'string' or validatorHash == '' or not expiresAt or expiresAt < 0 then
    redis.call('DEL', KEYS[1])
    return {'rejected'}
end
local now = tonumber(ARGV[2])
if expiresAt <= now then
    redis.call('DEL', KEYS[1])
    if type(data.uk) == 'string' then
        redis.call('SREM', ARGV[3] .. data.uk, ARGV[4])
    end
    return {'rejected'}
end
if not ct_eq(validatorHash, ARGV[1]) then
    return {'rejected'}
end
redis.call('DEL', KEYS[1])
if type(data.uk) == 'string' then
    redis.call('SREM', ARGV[3] .. data.uk, ARGV[4])
end
local ttl = expiresAt - now
if ttl > 0 then
    local tomb = cjson.encode({userId = userId, validatorHash = validatorHash})
    redis.call('SETEX', KEYS[2], ttl, tomb)
end
return {'consumed', raw}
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
            if ok and type(decoded) == 'table' and type(decoded.userId) == 'string' and decoded.userId ~= '' and type(decoded.validatorHash) == 'string' and decoded.validatorHash ~= '' and type(decoded.expiresAt) == 'number' and decoded.expiresAt >= 0 then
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
        string $prefix = 'renesans:auth:remember:',
        ?\Closure $clock = null,
    ) {
        if ($prefix === '') {
            throw new InvalidArgumentException('Redis remember token prefix must not be empty.');
        }

        $this->prefix = $prefix;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function find(string $selector): ?RememberToken
    {
        if ($selector === '' || str_contains($selector, "\0")) {
            return null;
        }

        $key = $this->tokenKey($selector);
        $raw = $this->execute(fn (): mixed => $this->redis->get($key));

        if (!is_string($raw)) {
            if ($raw !== null) {
                $this->execute(fn (): mixed => $this->redis->del($key));
            }

            return null;
        }

        $token = $this->decodeToken($selector, $raw);

        if ($token === null) {
            $this->execute(fn (): mixed => $this->redis->del($key));

            return null;
        }

        if ($token->isExpired($this->now())) {
            $this->delete($selector);

            return null;
        }

        return $token;
    }

    public function consume(string $selector, string $validatorHash, int $now): RememberTokenConsumeResult
    {
        if ($selector === '' || str_contains($selector, "\0") || $validatorHash === '') {
            return RememberTokenConsumeResult::rejected();
        }

        $key = $this->tokenKey($selector);
        $consumedKey = $this->consumedKey($selector);
        $userPrefix = $this->userPrefix();
        $redis = $this->redis;

        $result = $this->execute(fn (): mixed => $redis->eval(
            self::CONSUME_SCRIPT,
            [$key, $consumedKey],
            [$validatorHash, $now, $userPrefix, $selector],
        ));

        if (!is_array($result) || !isset($result[0]) || !is_string($result[0])) {
            throw new AuthException('Redis remember token consume returned an unexpected response.');
        }

        if ($result[0] === 'reuse') {
            $userId = $result[1] ?? null;

            if (is_string($userId) && $userId !== '') {
                return RememberTokenConsumeResult::reused($userId);
            }

            return RememberTokenConsumeResult::rejected();
        }

        if ($result[0] === 'consumed') {
            $raw = $result[1] ?? null;

            if (!is_string($raw)) {
                return RememberTokenConsumeResult::rejected();
            }

            $token = $this->decodeToken($selector, $raw);

            return $token === null
                ? RememberTokenConsumeResult::rejected()
                : RememberTokenConsumeResult::consumed($token);
        }

        return RememberTokenConsumeResult::rejected();
    }

    public function save(RememberToken $token): void
    {
        $selector = $token->getSelector();

        if ($selector === '' || str_contains($selector, "\0")) {
            throw new InvalidArgumentException('Remember token selector must not contain null bytes.');
        }

        $ttl = $token->getExpiresAt() - $this->now();

        if ($ttl <= 0) {
            $this->delete($selector);

            return;
        }

        $userId = $token->getUserId();
        $userHash = hash('sha256', $userId);
        $payload = json_encode([
            'userId' => $userId,
            'validatorHash' => $token->getValidatorHash(),
            'expiresAt' => $token->getExpiresAt(),
            'uk' => $userHash,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $key = $this->tokenKey($selector);
        $userKey = $this->userPrefix() . $userHash;
        $userPrefix = $this->userPrefix();
        $redis = $this->redis;

        $consumedKey = $this->consumedKey($selector);

        $result = $this->execute(fn (): mixed => $redis->eval(
            self::SAVE_SCRIPT,
            [$key, $userKey, $consumedKey],
            [$ttl, $payload, $selector, $userId, $userHash, $userPrefix],
        ));

        if (is_string($result) && str_starts_with($result, 'migrate:')) {
            $oldUserId = substr($result, 8);

            if ($oldUserId !== '') {
                $redis = $this->redis;
                $this->execute(fn (): mixed => $redis->srem($this->userKey($oldUserId), $selector));
            }

            $redis = $this->redis;
            $this->execute(fn (): mixed => $redis->del($key));
            $this->execute(fn (): mixed => $redis->eval(
                self::SAVE_SCRIPT,
                [$key, $userKey, $consumedKey],
                [$ttl, $payload, $selector, $userId, $userHash, $userPrefix],
            ));
        }
    }

    public function delete(string $selector): void
    {
        if ($selector === '' || str_contains($selector, "\0")) {
            return;
        }

        $key = $this->tokenKey($selector);
        $userPrefix = $this->userPrefix();
        $redis = $this->redis;

        $consumedKey = $this->consumedKey($selector);

        $result = $this->execute(fn (): mixed => $redis->eval(
            self::DELETE_SCRIPT,
            [$key, $consumedKey],
            [$userPrefix, $selector],
        ));

        if (is_string($result) && str_starts_with($result, 'legacy:')) {
            $oldUserId = substr($result, 7);

            if ($oldUserId !== '') {
                $redis = $this->redis;
                $this->execute(fn (): mixed => $redis->srem($this->userKey($oldUserId), $selector));
            }
        }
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
            throw new InvalidArgumentException('Remember token GC timestamp must not be negative.');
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
        return count($this->scanTokenKeys());
    }

    /**
     * @return list<string>
     */
    private function scanTokenKeys(): array
    {
        return $this->scanKeys($this->globPattern($this->tokenPrefix()));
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
                throw new AuthException('Redis SCAN returned an unexpected response.');
            }

            $cursorRaw = $response[0];

            if (!is_string($cursorRaw) && !is_int($cursorRaw)) {
                throw new AuthException('Redis SCAN returned an unexpected cursor.');
            }

            $cursor = (string) $cursorRaw;

            foreach ($response[1] as $key) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
            }

            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new AuthException('Redis SCAN exceeded the maximum number of iterations.');
            }
        } while ($cursor !== '0');

        return $keys;
    }

    private function decodeToken(string $selector, string $raw): ?RememberToken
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
        $validatorHash = $data['validatorHash'] ?? null;
        $expiresAt = $data['expiresAt'] ?? null;

        if (!is_string($userId) || $userId === '' || !is_string($validatorHash) || $validatorHash === '' || !is_int($expiresAt) || $expiresAt < 0) {
            return null;
        }

        try {
            return new RememberToken($selector, $userId, $validatorHash, $expiresAt);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function tokenPrefix(): string
    {
        return $this->prefix . 'token:';
    }

    private function userPrefix(): string
    {
        return $this->prefix . 'user:';
    }

    private function tokenKey(string $selector): string
    {
        return $this->tokenPrefix() . $selector;
    }

    private function consumedPrefix(): string
    {
        return $this->prefix . 'consumed:';
    }

    private function consumedKey(string $selector): string
    {
        return $this->consumedPrefix() . $selector;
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
        } catch (AuthException $exception) {
            throw $exception;
        } catch (\Throwable $error) {
            throw new AuthException('Redis remember token operation failed: ' . $error->getMessage(), 0, $error);
        }
    }
}
