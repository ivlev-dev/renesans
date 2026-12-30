<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Renesans\Auth\Contracts\AuthException;
use Renesans\Redis\RedisClient;

final class RedisApiTokenStore implements ApiTokenStoreInterface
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
            if oldUk ~= ARGV[4] then
                redis.call('SREM', ARGV[5] .. oldUk, ARGV[3])
            end
        end
    else
        local ok, data = pcall(cjson.decode, old)
        if ok and type(data) == 'table' and type(data.userId) == 'string' and data.userId ~= ARGV[6] then
            return 'migrate:' .. data.userId
        end
    end
end
if ARGV[1] == '0' then
    redis.call('SET', KEYS[1], ARGV[2])
else
    redis.call('SETEX', KEYS[1], ARGV[1], ARGV[2])
end
redis.call('SADD', KEYS[2], ARGV[3])
return 1
LUA;

    private const string TOUCH_SCRIPT = <<<'LUA'
local function validPrefix(raw)
    if string.find(raw, '{"id":"', 1, true) ~= 1 then
        return false
    end
    local needed = {'"name":', '"userId":', '"permissions":', '"expiresAt":', '"lastUsedAt":', '"revokedAt":', '"createdAt":', '"metadata":', '"tokenHash":', '"fingerprint":'}
    for i = 1, #needed do
        if string.find(raw, needed[i], 1, true) == nil then
            return false
        end
    end
    return true
end
local function extractUk(raw)
    local pos = string.find(raw, '"uk":"', 1, true)
    if not pos then
        return nil
    end
    local start = pos + 6
    local endPos = string.find(raw, '"', start, true)
    if not endPos then
        return nil
    end
    return string.sub(raw, start, endPos - 1)
end
local raw = redis.call('GET', KEYS[1])
if not raw then
    return false
end
if not validPrefix(raw) then
    redis.call('DEL', KEYS[1])
    return false
end
local now = tonumber(ARGV[2])
local lastUsedAt = tonumber(ARGV[3])
local expMarker = '"expiresAt":'
local expPos = string.find(raw, expMarker, 1, true)
if not expPos then
    redis.call('DEL', KEYS[1])
    return false
end
local expStart = expPos + #expMarker
local expStr = string.sub(raw, expStart, expStart + 19)
local expiresStr = expStr:match('^%-?%d+')
local hasExpiry = expiresStr ~= nil
local expiresAt = nil
if hasExpiry then
    expiresAt = tonumber(expiresStr)
elseif string.sub(expStr, 1, 4) ~= 'null' then
    redis.call('DEL', KEYS[1])
    return false
end
if hasExpiry and expiresAt <= now then
    redis.call('DEL', KEYS[1])
    local uk = extractUk(raw)
    if uk then
        redis.call('SREM', ARGV[4] .. uk, ARGV[1])
    end
    return false
end
local luMarker = '"lastUsedAt":'
local luPos = string.find(raw, luMarker, 1, true)
if not luPos then
    redis.call('DEL', KEYS[1])
    return false
end
local luStart = luPos + #luMarker
local commaPos = string.find(raw, ',', luStart, true)
if not commaPos then
    redis.call('DEL', KEYS[1])
    return false
end
local current = string.sub(raw, luStart, commaPos - 1)
if current ~= 'null' and current:match('^%-?%d+$') == nil then
    redis.call('DEL', KEYS[1])
    return false
end
if current ~= 'null' then
    local currentNum = tonumber(current)
    local interval = tonumber(ARGV[5] or '0')
    if interval and interval > 0 and lastUsedAt >= currentNum and lastUsedAt - currentNum < interval then
        return 1
    end
end
raw = string.sub(raw, 1, luStart - 1) .. tostring(lastUsedAt) .. string.sub(raw, commaPos)
if hasExpiry then
    redis.call('SETEX', KEYS[1], expiresAt - now, raw)
else
    redis.call('SET', KEYS[1], raw)
end
return 1
LUA;

    private const string REVOKE_SCRIPT = <<<'LUA'
local function validPrefix(raw)
    if string.find(raw, '{"id":"', 1, true) ~= 1 then
        return false
    end
    local needed = {'"name":', '"userId":', '"permissions":', '"expiresAt":', '"lastUsedAt":', '"revokedAt":', '"createdAt":', '"metadata":', '"tokenHash":', '"fingerprint":'}
    for i = 1, #needed do
        if string.find(raw, needed[i], 1, true) == nil then
            return false
        end
    end
    return true
end
local function extractUk(raw)
    local pos = string.find(raw, '"uk":"', 1, true)
    if not pos then
        return nil
    end
    local start = pos + 6
    local endPos = string.find(raw, '"', start, true)
    if not endPos then
        return nil
    end
    return string.sub(raw, start, endPos - 1)
end
local raw = redis.call('GET', KEYS[1])
if not raw then
    return false
end
if not validPrefix(raw) then
    redis.call('DEL', KEYS[1])
    return false
end
local revMarker = '"revokedAt":'
local revPos = string.find(raw, revMarker, 1, true)
if not revPos then
    redis.call('DEL', KEYS[1])
    return false
end
local revStart = revPos + #revMarker
local revComma = string.find(raw, ',', revStart, true)
if not revComma then
    redis.call('DEL', KEYS[1])
    return false
end
local revValue = string.sub(raw, revStart, revComma - 1)
if revValue:match('^%-?%d+$') ~= nil then
    return raw
end
if revValue ~= 'null' then
    redis.call('DEL', KEYS[1])
    return false
end
local now = tonumber(ARGV[2])
local revokedAt = tonumber(ARGV[3])
local expMarker = '"expiresAt":'
local expPos = string.find(raw, expMarker, 1, true)
if not expPos then
    redis.call('DEL', KEYS[1])
    return false
end
local expStart = expPos + #expMarker
local expStr = string.sub(raw, expStart, expStart + 19)
local expiresStr = expStr:match('^%-?%d+')
local hasExpiry = expiresStr ~= nil
local expiresAt = nil
if hasExpiry then
    expiresAt = tonumber(expiresStr)
elseif string.sub(expStr, 1, 4) ~= 'null' then
    redis.call('DEL', KEYS[1])
    return false
end
raw = string.sub(raw, 1, revStart - 1) .. tostring(revokedAt) .. string.sub(raw, revComma)
if hasExpiry and expiresAt <= now then
    redis.call('DEL', KEYS[1])
    local uk = extractUk(raw)
    if uk then
        redis.call('SREM', ARGV[4] .. uk, ARGV[1])
    end
    return raw
end
if hasExpiry then
    redis.call('SETEX', KEYS[1], expiresAt - now, raw)
else
    redis.call('SET', KEYS[1], raw)
end
return raw
LUA;

    private const string REVOKE_ALL_SCRIPT = <<<'LUA'
local function validPrefix(raw)
    if string.find(raw, '{"id":"', 1, true) ~= 1 then
        return false
    end
    local needed = {'"name":', '"userId":', '"permissions":', '"expiresAt":', '"lastUsedAt":', '"revokedAt":', '"createdAt":', '"metadata":', '"tokenHash":', '"fingerprint":'}
    for i = 1, #needed do
        if string.find(raw, needed[i], 1, true) == nil then
            return false
        end
    end
    return true
end
local members = redis.call('SMEMBERS', KEYS[1])
local count = 0
local tokenPrefix = ARGV[3]
local now = tonumber(ARGV[1])
local revokedAt = tonumber(ARGV[2])
for i = 1, #members do
    local id = members[i]
    local key = tokenPrefix .. id
    local raw = redis.call('GET', key)
    if raw then
        if not validPrefix(raw) then
            redis.call('DEL', key)
        else
            local revMarker = '"revokedAt":'
            local revPos = string.find(raw, revMarker, 1, true)
            local revStart = revPos and (revPos + #revMarker) or nil
            local revComma = revStart and string.find(raw, ',', revStart, true) or nil
            local revValue = (revStart and revComma) and string.sub(raw, revStart, revComma - 1) or nil
            if revValue ~= nil and revValue:match('^%-?%d+$') == nil then
                if revValue == 'null' then
                    count = count + 1
                    local expMarker = '"expiresAt":'
                    local expPos = string.find(raw, expMarker, 1, true)
                    local expStart = expPos and (expPos + #expMarker) or nil
                    local expStr = expStart and string.sub(raw, expStart, expStart + 19) or ''
                    local expiresStr = expStr:match('^%-?%d+')
                    local hasExpiry = expiresStr ~= nil
                    local expiresAt = hasExpiry and tonumber(expiresStr) or nil
                    raw = string.sub(raw, 1, revStart - 1) .. tostring(revokedAt) .. string.sub(raw, revComma)
                    if hasExpiry and expiresAt <= now then
                        redis.call('DEL', key)
                        redis.call('SREM', KEYS[1], id)
                    elseif hasExpiry and expiresAt ~= nil then
                        redis.call('SETEX', key, expiresAt - now, raw)
                    else
                        redis.call('SET', key, raw)
                    end
                else
                    redis.call('DEL', key)
                end
            end
        end
    end
end
return count
LUA;

    private const string LIST_FOR_USER_SCRIPT = <<<'LUA'
local members = redis.call('SMEMBERS', KEYS[1])
local result = {}
local tokenPrefix = ARGV[1]
for i = 1, #members do
    local id = members[i]
    local raw = redis.call('GET', tokenPrefix .. id)
    if raw then
        result[#result + 1] = id
        result[#result + 1] = raw
    end
end
return result
LUA;

    private const string DELETE_TOKEN_SCRIPT = <<<'LUA'
redis.call('DEL', KEYS[1])
if ARGV[2] ~= '' then
    redis.call('SREM', ARGV[1] .. ARGV[2], ARGV[3])
end
return 1
LUA;

    private const string GC_SCRIPT = <<<'LUA'
local function valid(data)
    if type(data) ~= 'table' then
        return false
    end
    if type(data.id) ~= 'string' or data.id == '' then
        return false
    end
    if type(data.name) ~= 'string' or data.name == '' then
        return false
    end
    if type(data.userId) ~= 'string' or data.userId == '' then
        return false
    end
    if data.permissions ~= nil and data.permissions ~= cjson.null and type(data.permissions) ~= 'table' then
        return false
    end
    if data.metadata ~= nil and data.metadata ~= cjson.null and type(data.metadata) ~= 'table' then
        return false
    end
    if data.createdAt ~= nil and data.createdAt ~= cjson.null and type(data.createdAt) ~= 'number' then
        return false
    end
    if data.expiresAt ~= nil and data.expiresAt ~= cjson.null and type(data.expiresAt) ~= 'number' then
        return false
    end
    if data.lastUsedAt ~= nil and data.lastUsedAt ~= cjson.null and type(data.lastUsedAt) ~= 'number' then
        return false
    end
    if data.revokedAt ~= nil and data.revokedAt ~= cjson.null and type(data.revokedAt) ~= 'number' then
        return false
    end
    if data.tokenHash ~= nil and data.tokenHash ~= cjson.null and type(data.tokenHash) ~= 'string' then
        return false
    end
    if data.fingerprint ~= nil and data.fingerprint ~= cjson.null and type(data.fingerprint) ~= 'string' then
        return false
    end
    return true
end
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
            if ok and valid(decoded) then
                data = decoded
                if decoded.expiresAt ~= nil and decoded.expiresAt ~= cjson.null and decoded.expiresAt <= now then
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
        string $prefix = 'renesans:auth:api-token:',
        ?\Closure $clock = null,
        private readonly int $touchIntervalSeconds = 60,
    ) {
        if ($prefix === '') {
            throw new InvalidArgumentException('Redis API token prefix must not be empty.');
        }

        if ($this->touchIntervalSeconds < 0) {
            throw new InvalidArgumentException('API token touch interval must not be negative.');
        }

        $this->prefix = $prefix;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function save(ApiToken $token): void
    {
        $id = $token->id;

        if (str_contains($id, "\0")) {
            throw new InvalidArgumentException('API token id must not contain null bytes.');
        }

        $ttl = $token->expiresAt === null ? null : $token->expiresAt - $this->now();

        if ($ttl !== null && $ttl <= 0) {
            $this->deleteToken($id, $token->userId);

            return;
        }

        $userId = $token->userId;
        $userHash = hash('sha256', $userId);
        $payload = $this->encode($token, $userHash);
        $key = $this->tokenKey($id);
        $userPrefix = $this->userPrefix();
        $userKey = $userPrefix . $userHash;
        $redis = $this->redis;

        $result = $this->execute(fn (): mixed => $redis->eval(
            self::SAVE_SCRIPT,
            [$key, $userKey],
            [$ttl === null ? '0' : (string) $ttl, $payload, $id, $userHash, $userPrefix, $userId],
        ));

        if (is_string($result) && str_starts_with($result, 'migrate:')) {
            $oldUserId = substr($result, 8);

            if ($oldUserId !== '') {
                $redis = $this->redis;
                $this->execute(fn (): mixed => $redis->srem($this->userKey($oldUserId), $id));
            }

            $redis = $this->redis;
            $this->execute(fn (): mixed => $redis->del($key));
            $redis = $this->redis;
            $this->execute(fn (): mixed => $redis->eval(
                self::SAVE_SCRIPT,
                [$key, $userKey],
                [$ttl === null ? '0' : (string) $ttl, $payload, $id, $userHash, $userPrefix, $userId],
            ));
        }
    }

    public function findBySelector(string $selector): ?ApiToken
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

        $token = $this->decode($raw);

        if ($token === null) {
            $this->execute(fn (): mixed => $this->redis->del($key));

            return null;
        }

        return $token;
    }

    public function findById(string $id): ?ApiToken
    {
        return $this->findBySelector($id);
    }

    public function listForUser(string $userId): array
    {
        if ($userId === '') {
            return [];
        }

        $userKey = $this->userKey($userId);
        $tokenPrefix = $this->tokenPrefix();
        $redis = $this->redis;
        $raws = $this->execute(fn (): mixed => $redis->eval(
            self::LIST_FOR_USER_SCRIPT,
            [$userKey],
            [$tokenPrefix],
        ));

        if (!is_array($raws) || $raws === []) {
            return [];
        }

        $result = [];
        $corrupt = [];

        foreach (array_chunk(array_values($raws), 2) as $pair) {
            if (count($pair) !== 2 || !is_string($pair[0]) || !is_string($pair[1])) {
                continue;
            }

            $token = $this->decode($pair[1]);

            if ($token === null) {
                $corrupt[] = $pair[0];
                continue;
            }

            if ($token->userId !== $userId) {
                continue;
            }

            $result[] = $token;
        }

        if ($corrupt !== []) {
            $keys = [];

            foreach ($corrupt as $id) {
                $keys[] = $this->tokenKey($id);
            }

            $redis = $this->redis;
            $this->execute(fn (): mixed => $redis->del(...$keys));
        }

        return $result;
    }

    public function revoke(string $id, int $revokedAt): ?ApiToken
    {
        if ($id === '' || str_contains($id, "\0")) {
            return null;
        }

        $key = $this->tokenKey($id);
        $userPrefix = $this->userPrefix();
        $now = $this->now();
        $redis = $this->redis;

        $raw = $this->execute(fn (): mixed => $redis->eval(
            self::REVOKE_SCRIPT,
            [$key],
            [$id, $now, $revokedAt, $userPrefix],
        ));

        if (!is_string($raw)) {
            return null;
        }

        return $this->decode($raw);
    }

    public function revokeAllForUser(string $userId, int $revokedAt): int
    {
        if ($userId === '') {
            return 0;
        }

        $userKey = $this->userKey($userId);
        $tokenPrefix = $this->tokenPrefix();
        $now = $this->now();
        $redis = $this->redis;

        $count = $this->execute(fn (): mixed => $redis->eval(
            self::REVOKE_ALL_SCRIPT,
            [$userKey],
            [$now, $revokedAt, $tokenPrefix],
        ));

        return is_int($count) ? $count : (is_string($count) ? (int) $count : 0);
    }

    public function touchLastUsed(string $id, int $lastUsedAt): void
    {
        if ($id === '' || str_contains($id, "\0")) {
            return;
        }

        $key = $this->tokenKey($id);
        $userPrefix = $this->userPrefix();
        $now = $this->now();
        $redis = $this->redis;

        $this->execute(fn (): mixed => $redis->eval(
            self::TOUCH_SCRIPT,
            [$key],
            [$id, $now, $lastUsedAt, $userPrefix, $this->touchIntervalSeconds],
        ));
    }

    public function gc(int $now): int
    {
        if ($now < 0) {
            throw new InvalidArgumentException('API token GC timestamp must not be negative.');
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

    private function deleteToken(string $id, string $userId): void
    {
        $key = $this->tokenKey($id);
        $userPrefix = $this->userPrefix();
        $userHash = hash('sha256', $userId);
        $redis = $this->redis;

        $this->execute(fn (): mixed => $redis->eval(
            self::DELETE_TOKEN_SCRIPT,
            [$key],
            [$userPrefix, $userHash, $id],
        ));
    }

    private function encode(ApiToken $token, string $userHash): string
    {
        return json_encode([
            'id' => $token->id,
            'name' => $token->name,
            'userId' => $token->userId,
            'permissions' => $token->permissions,
            'expiresAt' => $token->expiresAt,
            'lastUsedAt' => $token->lastUsedAt,
            'revokedAt' => $token->revokedAt,
            'createdAt' => $token->createdAt,
            'metadata' => $token->metadata,
            'tokenHash' => $token->tokenHash,
            'fingerprint' => $token->fingerprint,
            'uk' => $userHash,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function decode(string $raw): ?ApiToken
    {
        try {
            $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($data)) {
            return null;
        }

        $id = $data['id'] ?? null;
        $name = $data['name'] ?? null;
        $userId = $data['userId'] ?? null;
        $permissions = $data['permissions'] ?? [];
        $expiresAt = $data['expiresAt'] ?? null;
        $lastUsedAt = $data['lastUsedAt'] ?? null;
        $revokedAt = $data['revokedAt'] ?? null;
        $createdAt = $data['createdAt'] ?? 0;
        $metadata = $data['metadata'] ?? [];
        $tokenHash = $data['tokenHash'] ?? '';
        $fingerprint = $data['fingerprint'] ?? '';

        if (
            !is_string($id)
            || !is_string($name)
            || !is_string($userId)
            || !is_array($permissions)
            || ($expiresAt !== null && !is_int($expiresAt))
            || ($lastUsedAt !== null && !is_int($lastUsedAt))
            || ($revokedAt !== null && !is_int($revokedAt))
            || !is_int($createdAt)
            || !is_array($metadata)
            || !is_string($tokenHash)
            || !is_string($fingerprint)
        ) {
            return null;
        }

        try {
            return new ApiToken(
                $id,
                $name,
                $userId,
                array_values($permissions),
                $expiresAt,
                $lastUsedAt,
                $revokedAt,
                $createdAt,
                $metadata,
                $tokenHash,
                $fingerprint,
            );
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

    private function tokenPrefix(): string
    {
        return $this->prefix . 'token:';
    }

    private function userPrefix(): string
    {
        return $this->prefix . 'user:';
    }

    private function tokenKey(string $id): string
    {
        return $this->tokenPrefix() . $id;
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
            throw new AuthException('Redis API token operation failed: ' . $error->getMessage(), 0, $error);
        }
    }
}
