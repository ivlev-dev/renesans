<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use Closure;
use InvalidArgumentException;
use Renesans\Redis\Exception\RedisException;
use Renesans\Redis\RedisClient;
use Renesans\WebAuthn\Internal\RedisStoreCodec;

final class RedisCredentialStore implements AtomicCredentialStoreInterface
{
    private const int KEY_CACHE_LIMIT = 256;

    private const string SAVE_SCRIPT = <<<'LUA'
local old = redis.call('GET', KEYS[1])
if old then
    local ok, decoded = pcall(cjson.decode, old)
    if ok and type(decoded) == 'table' and type(decoded.userIndex) == 'string' then
        if decoded.userIndex ~= KEYS[2] then
            redis.call('SREM', decoded.userIndex, ARGV[2])
        end
    end
end
redis.call('SET', KEYS[1], ARGV[1])
redis.call('SADD', KEYS[2], ARGV[2])
return 1
LUA;

    private const string SAVE_IF_ABSENT_SCRIPT = <<<'LUA'
if redis.call('EXISTS', KEYS[1]) == 1 then
    return 0
end
redis.call('SET', KEYS[1], ARGV[1])
redis.call('SADD', KEYS[2], ARGV[2])
return 1
LUA;

    private const string UPDATE_SIGN_COUNT_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then
    return 0
end
local ok, decoded = pcall(cjson.decode, raw)
if not ok or type(decoded) ~= 'table' then
    return -1
end
decoded.signCount = tonumber(ARGV[1])
decoded.updatedAt = tonumber(ARGV[2])
redis.call('SET', KEYS[1], cjson.encode(decoded))
return 1
LUA;

    private const string DELETE_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then
    return 0
end
local ok, decoded = pcall(cjson.decode, raw)
if ok and type(decoded) == 'table' and type(decoded.userIndex) == 'string' then
    redis.call('SREM', decoded.userIndex, ARGV[1])
end
redis.call('DEL', KEYS[1])
return 1
LUA;

    private const string FIND_BY_USER_SCRIPT = <<<'LUA'
local ids = redis.call('SMEMBERS', KEYS[1])
local count = #ids
if count == 0 then
    return {}
end
local prefix = ARGV[1]
local result = {}
local keys = {}
for i = 1, count do
    keys[#keys + 1] = prefix .. ids[i]
    if #keys == 256 then
        local values = redis.call('MGET', unpack(keys))
        for j = 1, #values do
            if values[j] then
                result[#result + 1] = values[j]
            end
        end
        keys = {}
    end
end
if #keys > 0 then
    local values = redis.call('MGET', unpack(keys))
    for j = 1, #values do
        if values[j] then
            result[#result + 1] = values[j]
        end
    end
end
return result
LUA;

    private readonly string $prefix;

    private readonly string $credentialIdPrefix;

    private readonly string $userIndexPrefix;

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @var array<string, string>
     */
    private array $credentialKeyCache = [];

    /**
     * @var array<string, string>
     */
    private array $userKeyCache = [];

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:webauthn:credential:',
        ?Closure $clock = null,
    ) {
        if ($prefix === '') {
            throw new InvalidArgumentException('WebAuthn credential Redis prefix must not be empty.');
        }

        $this->prefix = $prefix;
        $this->credentialIdPrefix = $prefix . 'id:';
        $this->userIndexPrefix = $prefix . 'user:';
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function save(Credential $credential): void
    {
        $credentialKey = $this->credentialKey($credential->credentialId);
        $userKey = $this->userKey($credential->userId);

        try {
            $payload = RedisStoreCodec::encodeCredential($credential, $userKey);
        } catch (InvalidArgumentException $exception) {
            throw new WebAuthnException('Unable to encode credential data.', 0, $exception);
        }

        $result = $this->execute(
            fn (): mixed => $this->redis->eval(
                self::SAVE_SCRIPT,
                [$credentialKey, $userKey],
                [$payload, $credential->credentialId],
            ),
        );

        if ($this->intValue($result) !== 1) {
            throw new WebAuthnException('Credential store returned an unexpected response.');
        }
    }

    public function saveIfAbsent(Credential $credential): bool
    {
        $credentialKey = $this->credentialKey($credential->credentialId);
        $userKey = $this->userKey($credential->userId);

        try {
            $payload = RedisStoreCodec::encodeCredential($credential, $userKey);
        } catch (InvalidArgumentException $exception) {
            throw new WebAuthnException('Unable to encode credential data.', 0, $exception);
        }

        $result = $this->execute(
            fn (): mixed => $this->redis->eval(
                self::SAVE_IF_ABSENT_SCRIPT,
                [$credentialKey, $userKey],
                [$payload, $credential->credentialId],
            ),
        );

        $status = $this->intValue($result);

        if ($status === 0) {
            return false;
        }

        if ($status !== 1) {
            throw new WebAuthnException('Credential store returned an unexpected response.');
        }

        return true;
    }

    public function findByCredentialId(string $credentialId): ?Credential
    {
        $raw = $this->execute(fn (): ?string => $this->redis->get($this->credentialKey($credentialId)));

        if ($raw === null) {
            return null;
        }

        return $this->decodeCredential($raw);
    }

    public function findByUserId(string $userId): array
    {
        $rawValues = $this->execute(
            fn (): mixed => $this->redis->eval(
                self::FIND_BY_USER_SCRIPT,
                [$this->userKey($userId)],
                [$this->credentialIdPrefix],
            ),
        );

        if (!is_array($rawValues)) {
            throw new WebAuthnException('Credential store returned an unexpected response.');
        }

        $credentials = [];

        foreach ($rawValues as $raw) {
            if (!is_string($raw)) {
                throw new WebAuthnException('Credential store returned an unexpected response.');
            }

            $credentials[] = $this->decodeCredential($raw);
        }

        return $credentials;
    }

    public function updateSignCount(string $credentialId, int $signCount): void
    {
        if ($signCount < 0) {
            throw new InvalidArgumentException('Sign count must not be negative.');
        }

        $result = $this->execute(
            fn (): mixed => $this->redis->eval(
                self::UPDATE_SIGN_COUNT_SCRIPT,
                [$this->credentialKey($credentialId)],
                [$signCount, $this->now()],
            ),
        );
        $status = $this->intValue($result);

        if ($status === 0) {
            throw new CredentialNotFoundException('Credential not found.');
        }

        if ($status !== 1) {
            throw new WebAuthnException('Stored credential data is invalid.');
        }
    }

    public function delete(string $credentialId): void
    {
        $result = $this->execute(
            fn (): mixed => $this->redis->eval(
                self::DELETE_SCRIPT,
                [$this->credentialKey($credentialId)],
                [$credentialId],
            ),
        );
        $status = $this->intValue($result);

        if ($status !== 0 && $status !== 1) {
            throw new WebAuthnException('Credential store returned an unexpected response.');
        }
    }

    public function keyPrefix(): string
    {
        return $this->prefix;
    }

    private function credentialKey(string $credentialId): string
    {
        if (isset($this->credentialKeyCache[$credentialId])) {
            return $this->credentialKeyCache[$credentialId];
        }

        $key = $this->credentialIdPrefix . $credentialId;

        if (count($this->credentialKeyCache) >= self::KEY_CACHE_LIMIT) {
            $oldest = array_key_first($this->credentialKeyCache);
            unset($this->credentialKeyCache[$oldest]);
        }

        $this->credentialKeyCache[$credentialId] = $key;

        return $key;
    }

    private function userKey(string $userId): string
    {
        if (isset($this->userKeyCache[$userId])) {
            return $this->userKeyCache[$userId];
        }

        $key = $this->userIndexPrefix . hash('sha256', $userId);

        if (count($this->userKeyCache) >= self::KEY_CACHE_LIMIT) {
            $oldest = array_key_first($this->userKeyCache);
            unset($this->userKeyCache[$oldest]);
        }

        $this->userKeyCache[$userId] = $key;

        return $key;
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private function decodeCredential(string $raw): Credential
    {
        try {
            return RedisStoreCodec::decodeCredential($raw);
        } catch (InvalidArgumentException $exception) {
            throw new WebAuthnException('Stored credential data is invalid.', 0, $exception);
        }
    }

    private function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }

        throw new WebAuthnException('Credential store returned a non-integer response.');
    }

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    private function execute(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (RedisException $exception) {
            throw new WebAuthnException('Credential store operation failed.', 0, $exception);
        }
    }
}
