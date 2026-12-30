<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store\Redis;

use Closure;
use InvalidArgumentException;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\FamilyRevokedException;
use Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface;
use Renesans\OAuth2\Server\Store\StoreException;
use Renesans\Redis\Exception\CommandException;
use Renesans\Redis\RedisClient;
use Throwable;

final class RedisRefreshTokenStore extends AbstractRedisStore implements RefreshTokenStoreInterface
{
    private const int PURGE_BATCH = 200;

    private const string SAVE_SCRIPT = <<<'LUA'
if redis.call('EXISTS', KEYS[2]) == 1 then
    return 0
end
local oldFamily = redis.call('HGET', KEYS[1], 'familyId')
if oldFamily and oldFamily ~= '' and oldFamily ~= ARGV[4] then
    local oldFamilyKey = ARGV[6] .. oldFamily
    redis.call('SREM', oldFamilyKey, ARGV[7])
    if redis.call('SCARD', oldFamilyKey) == 0 then
        redis.call('DEL', oldFamilyKey)
    end
end
redis.call('DEL', KEYS[1])
redis.call('HSET', KEYS[1], 'data', ARGV[1], 'revoked', ARGV[2], 'expiresAt', ARGV[3], 'familyId', ARGV[4])
redis.call('EXPIRE', KEYS[1], tonumber(ARGV[5]))
redis.call('SADD', ARGV[8], ARGV[7])
return 1
LUA;

    private const string DELETE_SCRIPT = <<<'LUA'
local familyId = redis.call('HGET', KEYS[1], 'familyId')
if familyId and familyId ~= '' then
    local familyKey = ARGV[1] .. familyId
    redis.call('SREM', familyKey, ARGV[2])
    if redis.call('SCARD', familyKey) == 0 then
        redis.call('DEL', familyKey)
    end
end
redis.call('DEL', KEYS[1])
return 1
LUA;

    private const string CONSUME_SCRIPT = <<<'LUA'
local values = redis.call('HMGET', KEYS[1], 'data', 'expiresAt', 'revoked')
local data = values[1]
if not data then
    return nil
end
local expiresAt = tonumber(values[2] or '0')
if expiresAt <= tonumber(ARGV[1]) then
    local familyId = redis.call('HGET', KEYS[1], 'familyId')
    if familyId and familyId ~= '' then
        local familyKey = ARGV[2] .. familyId
        redis.call('SREM', familyKey, ARGV[3])
        if redis.call('SCARD', familyKey) == 0 then
            redis.call('DEL', familyKey)
        end
    end
    redis.call('DEL', KEYS[1])
    return nil
end
if values[3] == '1' then
    return nil
end
redis.call('HSET', KEYS[1], 'revoked', '1')
return data
LUA;

    private const string REVOKE_SCRIPT = <<<'LUA'
if redis.call('EXISTS', KEYS[1]) == 1 then
    redis.call('HSET', KEYS[1], 'revoked', '1')
    return 1
end
return 0
LUA;

    private const string REVOKE_FAMILY_SCRIPT = <<<'LUA'
local now = tonumber(ARGV[3])
local defaultTtl = tonumber(ARGV[4])
local expiry = now + defaultTtl
local members = redis.call('SMEMBERS', KEYS[1])
local count = 0
for _, hash in ipairs(members) do
    local tokenKey = ARGV[1] .. hash
    if redis.call('EXISTS', tokenKey) == 1 then
        local familyId = redis.call('HGET', tokenKey, 'familyId')
        if familyId == ARGV[2] then
            local tokenExpiry = tonumber(redis.call('HGET', tokenKey, 'expiresAt') or '0')
            if tokenExpiry and tokenExpiry > expiry then
                expiry = tokenExpiry
            end
            redis.call('HSET', tokenKey, 'revoked', '1')
            count = count + 1
        end
    end
end
local ttl = expiry - now
if ttl < 1 then
    ttl = 1
end
redis.call('SET', KEYS[2], tostring(expiry), 'EX', ttl)
redis.call('DEL', KEYS[1])
return count
LUA;

    private const string PURGE_FAMILY_SCRIPT = <<<'LUA'
local tokenPrefix = ARGV[1]
for _, familyKey in ipairs(KEYS) do
    local members = redis.call('SMEMBERS', familyKey)
    local kept = 0
    for _, member in ipairs(members) do
        if redis.call('EXISTS', tokenPrefix .. member) == 1 then
            kept = kept + 1
        else
            redis.call('SREM', familyKey, member)
        end
    end
    if kept == 0 then
        redis.call('DEL', familyKey)
    end
end
return #KEYS
LUA;

    /**
     * @var \WeakMap<RefreshToken, string>|null
     */
    private static ?\WeakMap $payloadCache = null;

    public function __construct(
        RedisClient $redis,
        string $prefix = 'renesans:oauth2:',
        ?Closure $clock = null,
        private readonly int $tombstoneTtl = 2592000,
    ) {
        if ($this->tombstoneTtl < 1) {
            throw new InvalidArgumentException('Tombstone TTL must be positive');
        }

        parent::__construct($redis, $prefix, $clock);
    }

    public function save(RefreshToken $token): void
    {
        $ttl = $token->expiresAt - $this->now();

        if ($ttl <= 0) {
            $this->deleteByHash($token->tokenHash);

            return;
        }

        $payload = $this->encodePayload($token);
        $key = $this->key('refresh:' . $token->tokenHash);
        $familyKey = $this->key('refresh_family:' . $token->familyId);
        $revokedFamilyKey = $this->key('refresh_family_revoked:' . $token->familyId);
        $result = $this->execute(
            fn (): mixed => $this->redis->eval(
                self::SAVE_SCRIPT,
                [$key, $revokedFamilyKey],
                [
                    $payload,
                    $token->isRevoked() ? '1' : '0',
                    $token->expiresAt,
                    $token->familyId,
                    $ttl,
                    $this->key('refresh_family:'),
                    $token->tokenHash,
                    $familyKey,
                ],
            ),
            'Failed to save OAuth2 refresh token in Redis',
        );

        if ($result === 0) {
            throw new FamilyRevokedException('Refresh token family has been revoked');
        }

        if ($result !== 1) {
            throw new StoreException('Redis refresh token save returned an unexpected response');
        }
    }

    public function findByHash(string $tokenHash): ?RefreshToken
    {
        if ($tokenHash === '') {
            return null;
        }

        return $this->execute(function () use ($tokenHash): ?RefreshToken {
            $key = $this->key('refresh:' . $tokenHash);
            $values = $this->redis->hmget($key, 'data', 'revoked', 'expiresAt', 'familyId');
            $data = $values[0] ?? null;

            if ($data === null) {
                return null;
            }

            $expiresAt = $this->redisInt($values[2] ?? null);

            if ($expiresAt === null || $expiresAt <= $this->now()) {
                $this->removeToken($key, $tokenHash);

                return null;
            }

            $token = $this->decode($data, ($values[1] ?? null) === '1');

            if ($token === null) {
                $this->removeToken($key, $tokenHash);

                return null;
            }

            return $token;
        }, 'Failed to find OAuth2 refresh token in Redis');
    }

    public function findByToken(string $token): ?RefreshToken
    {
        if ($token === '') {
            return null;
        }

        return $this->findByHash(TokenGenerator::hash($token));
    }

    public function consumeByHash(string $tokenHash): ?RefreshToken
    {
        if ($tokenHash === '') {
            return null;
        }

        return $this->execute(function () use ($tokenHash): ?RefreshToken {
            $key = $this->key('refresh:' . $tokenHash);
            $raw = $this->redis->eval(
                self::CONSUME_SCRIPT,
                [$key],
                [$this->now(), $this->key('refresh_family:'), $tokenHash],
            );

            if (!is_string($raw)) {
                return null;
            }

            $token = $this->decode($raw, true);

            if ($token === null) {
                $this->removeToken($key, $tokenHash);

                return null;
            }

            return $token;
        }, 'Failed to consume OAuth2 refresh token in Redis');
    }

    public function revokeByHash(string $tokenHash): void
    {
        if ($tokenHash === '') {
            return;
        }

        $key = $this->key('refresh:' . $tokenHash);
        $this->execute(
            fn (): mixed => $this->redis->eval(self::REVOKE_SCRIPT, [$key], []),
            'Failed to revoke OAuth2 refresh token in Redis',
        );
    }

    public function revokeByToken(string $token): void
    {
        if ($token === '') {
            return;
        }

        $this->revokeByHash(TokenGenerator::hash($token));
    }

    public function revokeFamily(string $familyId): void
    {
        if ($familyId === '') {
            return;
        }

        $familyKey = $this->key('refresh_family:' . $familyId);
        $revokedFamilyKey = $this->key('refresh_family_revoked:' . $familyId);
        $this->execute(
            fn (): mixed => $this->redis->eval(
                self::REVOKE_FAMILY_SCRIPT,
                [$familyKey, $revokedFamilyKey],
                [$this->key('refresh:'), $familyId, $this->now(), $this->tombstoneTtl],
            ),
            'Failed to revoke OAuth2 refresh token family in Redis',
        );
    }

    public function deleteByHash(string $tokenHash): void
    {
        if ($tokenHash === '') {
            return;
        }

        $key = $this->key('refresh:' . $tokenHash);
        $this->execute(
            fn (): mixed => $this->redis->eval(
                self::DELETE_SCRIPT,
                [$key],
                [$this->key('refresh_family:'), $tokenHash],
            ),
            'Failed to delete OAuth2 refresh token from Redis',
        );
    }

    public function purge(): void
    {
        $this->execute(function (): void {
            $now = $this->now();
            $tokenPrefix = $this->key('refresh:');
            $tokenPrefixLength = strlen($tokenPrefix);
            $familyPrefix = $this->key('refresh_family:');

            foreach (array_chunk($this->scanKeys('refresh:'), self::PURGE_BATCH) as $keys) {
                $commands = [];

                foreach ($keys as $key) {
                    $commands[] = ['HMGET', $key, 'data', 'expiresAt', 'revoked'];
                }

                $results = $this->redis->pipeline($commands);
                $deleteCommands = [];

                foreach ($keys as $index => $key) {
                    $values = $results[$index] ?? null;

                    if ($values instanceof Throwable) {
                        if ($values instanceof CommandException && $values->errorType === 'WRONGTYPE') {
                            $deleteCommands[] = ['DEL', $key];

                            continue;
                        }

                        throw $values;
                    }

                    if (!is_array($values)) {
                        throw new StoreException('Redis pipeline returned an unexpected response');
                    }

                    $data = $this->pipelineString($values[0] ?? null);
                    $expiresAt = $this->redisInt($this->pipelineString($values[1] ?? null));
                    $expired = $expiresAt === null || $expiresAt <= $now;
                    $corrupted = $data === null || $this->decode($data, $this->pipelineString($values[2] ?? null) === '1') === null;

                    if ($expired || $corrupted) {
                        $tokenHash = substr($key, $tokenPrefixLength);
                        $deleteCommands[] = ['EVAL', self::DELETE_SCRIPT, 1, $key, $familyPrefix, $tokenHash];
                    }
                }

                if ($deleteCommands !== []) {
                    $deleteResults = $this->redis->pipeline($deleteCommands);

                    foreach ($deleteResults as $result) {
                        if ($result instanceof Throwable) {
                            throw $result;
                        }
                    }
                }
            }

            foreach (array_chunk($this->scanKeys('refresh_family:'), self::PURGE_BATCH) as $familyKeys) {
                $this->redis->eval(self::PURGE_FAMILY_SCRIPT, $familyKeys, [$tokenPrefix]);
            }
            foreach (array_chunk($this->scanKeys('refresh_family_revoked:'), self::PURGE_BATCH) as $revokedKeys) {
                $commands = [];

                foreach ($revokedKeys as $revokedKey) {
                    $commands[] = ['GET', $revokedKey];
                }

                $values = $this->redis->pipeline($commands);
                $deleteKeys = [];

                foreach ($revokedKeys as $index => $revokedKey) {
                    $value = $values[$index] ?? null;

                    if ($value instanceof Throwable) {
                        throw $value;
                    }

                    $expiresAt = $this->redisInt($this->pipelineString($value));

                    if ($expiresAt === null || $expiresAt <= $now) {
                        $deleteKeys[] = $revokedKey;
                    }
                }

                if ($deleteKeys !== []) {
                    $deleteCommands = [];

                    foreach ($deleteKeys as $deleteKey) {
                        $deleteCommands[] = ['DEL', $deleteKey];
                    }

                    $deleteResults = $this->redis->pipeline($deleteCommands);

                    foreach ($deleteResults as $result) {
                        if ($result instanceof Throwable) {
                            throw $result;
                        }
                    }
                }
            }

        }, 'Failed to purge OAuth2 refresh tokens in Redis');
    }

    public function count(): int
    {
        $this->purge();

        return $this->execute(
            fn (): int => $this->scanCount('refresh:'),
            'Failed to count OAuth2 refresh tokens in Redis',
        );
    }

    private function removeToken(string $key, string $tokenHash): void
    {
        $this->redis->eval(
            self::DELETE_SCRIPT,
            [$key],
            [$this->key('refresh_family:'), $tokenHash],
        );
    }

    private function encodePayload(RefreshToken $token): string
    {
        if (self::$payloadCache === null) {
            self::$payloadCache = new \WeakMap();
        }

        $cached = self::$payloadCache[$token] ?? null;

        if (is_string($cached)) {
            return $cached;
        }

        $payload = Payload::encode([
            'tokenHash' => $token->tokenHash,
            'clientId' => $token->clientId,
            'userId' => $token->userId,
            'scopes' => $token->scopes->toArray(),
            'expiresAt' => $token->expiresAt,
            'createdAt' => $token->createdAt,
            'familyId' => $token->familyId,
            'parentTokenHash' => $token->parentTokenHash,
            'dpopJkt' => $token->dpopJkt,
            'authTime' => $token->authTime,
        ]);

        self::$payloadCache[$token] = $payload;

        return $payload;
    }

    private function decode(string $raw, bool $revoked): ?RefreshToken
    {
        $data = Payload::decode($raw);

        if ($data === null) {
            return null;
        }

        try {
            return new RefreshToken(
                tokenHash: Payload::string($data, 'tokenHash'),
                clientId: Payload::string($data, 'clientId'),
                userId: Payload::nullableString($data, 'userId'),
                scopes: ScopeSet::fromArray(Payload::stringList($data, 'scopes')),
                expiresAt: Payload::int($data, 'expiresAt'),
                createdAt: Payload::int($data, 'createdAt'),
                familyId: Payload::string($data, 'familyId'),
                parentTokenHash: Payload::nullableString($data, 'parentTokenHash'),
                revoked: $revoked,
                dpopJkt: array_key_exists('dpopJkt', $data) ? Payload::nullableString($data, 'dpopJkt') : null,
                authTime: array_key_exists('authTime', $data) ? Payload::nullableInt($data, 'authTime') : null,
            );
        } catch (StoreException|InvalidArgumentException) {
            return null;
        }
    }
}
