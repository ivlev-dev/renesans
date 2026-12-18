<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Store\Redis;

use Closure;
use InvalidArgumentException;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Store\AuthorizationCodeStoreInterface;
use Renesans\OAuth2\Server\Store\StoreException;
use Renesans\Redis\Exception\CommandException;
use Renesans\Redis\RedisClient;
use Throwable;

final class RedisAuthorizationCodeStore extends AbstractRedisStore implements AuthorizationCodeStoreInterface
{
    private const int PURGE_BATCH = 200;

    private const string SAVE_SCRIPT = <<<'LUA'
redis.call('DEL', KEYS[1])
redis.call('HSET', KEYS[1], 'data', ARGV[1], 'used', ARGV[2], 'expiresAt', ARGV[3])
redis.call('EXPIRE', KEYS[1], tonumber(ARGV[4]))
return 1
LUA;

    private const string FIND_SCRIPT = <<<'LUA'
local values = redis.call('HMGET', KEYS[1], 'data', 'used', 'expiresAt')
local data = values[1]
if not data then
    return nil
end
local expiresAt = tonumber(values[3] or '0')
if expiresAt <= tonumber(ARGV[1]) then
    redis.call('DEL', KEYS[1])
    return nil
end
return {data, values[2] or '0'}
LUA;

    private const string CONSUME_SCRIPT = <<<'LUA'
local values = redis.call('HMGET', KEYS[1], 'data', 'expiresAt', 'used')
local data = values[1]
if not data then
    return nil
end
local expiresAt = tonumber(values[2] or '0')
if expiresAt <= tonumber(ARGV[1]) then
    redis.call('DEL', KEYS[1])
    return nil
end
if values[3] == '1' then
    return nil
end
redis.call('HSET', KEYS[1], 'used', '1')
return data
LUA;

    /**
     * @var \WeakMap<AuthorizationCode, string>|null
     */
    private static ?\WeakMap $payloadCache = null;

    public function __construct(
        RedisClient $redis,
        string $prefix = 'renesans:oauth2:',
        ?Closure $clock = null,
    ) {
        parent::__construct($redis, $prefix, $clock);
    }

    public function save(AuthorizationCode $code): void
    {
        $key = $this->key('code:' . $code->codeHash);
        $ttl = $code->expiresAt - $this->now();

        if ($ttl <= 0) {
            $this->execute(
                fn (): mixed => $this->redis->del($key),
                'Failed to delete expired OAuth2 authorization code from Redis',
            );

            return;
        }

        $payload = $this->encodePayload($code);

        $this->execute(
            fn (): mixed => $this->redis->eval(
                self::SAVE_SCRIPT,
                [$key],
                [$payload, $code->isUsed() ? '1' : '0', $code->expiresAt, $ttl],
            ),
            'Failed to save OAuth2 authorization code in Redis',
        );
    }

    public function find(string $codeHash): ?AuthorizationCode
    {
        if ($codeHash === '') {
            return null;
        }

        return $this->execute(function () use ($codeHash): ?AuthorizationCode {
            $key = $this->key('code:' . $codeHash);
            $raw = $this->redis->eval(
                self::FIND_SCRIPT,
                [$key],
                [$this->now()],
            );

            if (!is_array($raw) || !isset($raw[0]) || !is_string($raw[0])) {
                return null;
            }

            $used = isset($raw[1]) && is_string($raw[1]) && $raw[1] === '1';
            $code = $this->decode($raw[0], $used);

            if ($code === null) {
                $this->redis->del($key);

                return null;
            }

            return $code;
        }, 'Failed to find OAuth2 authorization code in Redis');
    }

    public function consume(string $codeHash): ?AuthorizationCode
    {
        if ($codeHash === '') {
            return null;
        }

        return $this->execute(function () use ($codeHash): ?AuthorizationCode {
            $key = $this->key('code:' . $codeHash);
            $raw = $this->redis->eval(
                self::CONSUME_SCRIPT,
                [$key],
                [$this->now()],
            );

            if (!is_string($raw)) {
                return null;
            }

            $code = $this->decode($raw, true);

            if ($code === null) {
                $this->redis->del($key);

                return null;
            }

            return $code;
        }, 'Failed to consume OAuth2 authorization code in Redis');
    }

    public function delete(string $codeHash): void
    {
        if ($codeHash === '') {
            return;
        }

        $this->execute(
            fn (): mixed => $this->redis->del($this->key('code:' . $codeHash)),
            'Failed to delete OAuth2 authorization code from Redis',
        );
    }

    public function purge(): void
    {
        $this->execute(function (): void {
            $now = $this->now();

            foreach (array_chunk($this->scanKeys('code:'), self::PURGE_BATCH) as $keys) {
                $commands = [];

                foreach ($keys as $key) {
                    $commands[] = ['HMGET', $key, 'data', 'expiresAt'];
                }

                $results = $this->redis->pipeline($commands);
                $deleteKeys = [];

                foreach ($keys as $index => $key) {
                    $values = $results[$index] ?? null;

                    if ($values instanceof Throwable) {
                        if ($values instanceof CommandException && $values->errorType === 'WRONGTYPE') {
                            $deleteKeys[] = $key;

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
                    $corrupted = $data === null || $this->decode($data, false) === null;

                    if ($expired || $corrupted) {
                        $deleteKeys[] = $key;
                    }
                }

                if ($deleteKeys !== []) {
                    $deleteCommands = [];

                    foreach ($deleteKeys as $key) {
                        $deleteCommands[] = ['DEL', $key];
                    }

                    $deleteResults = $this->redis->pipeline($deleteCommands);

                    foreach ($deleteResults as $result) {
                        if ($result instanceof Throwable) {
                            throw $result;
                        }
                    }
                }
            }
        }, 'Failed to purge OAuth2 authorization codes in Redis');
    }

    public function count(): int
    {
        $this->purge();

        return $this->execute(
            fn (): int => $this->scanCount('code:'),
            'Failed to count OAuth2 authorization codes in Redis',
        );
    }

    private function encodePayload(AuthorizationCode $code): string
    {
        if (self::$payloadCache === null) {
            self::$payloadCache = new \WeakMap();
        }

        $cached = self::$payloadCache[$code] ?? null;

        if (is_string($cached)) {
            return $cached;
        }

        $payload = Payload::encode([
            'codeHash' => $code->codeHash,
            'clientId' => $code->clientId,
            'userId' => $code->userId,
            'redirectUri' => $code->redirectUri,
            'scopes' => $code->scopes->toArray(),
            'expiresAt' => $code->expiresAt,
            'codeChallenge' => $code->codeChallenge,
            'codeChallengeMethod' => $code->codeChallengeMethod,
            'nonce' => $code->nonce,
            'authTime' => $code->authTime,
            'createdAt' => $code->createdAt,
            'dpopJkt' => $code->dpopJkt,
        ]);

        self::$payloadCache[$code] = $payload;

        return $payload;
    }

    private function decode(string $raw, bool $used): ?AuthorizationCode
    {
        $data = Payload::decode($raw);

        if ($data === null) {
            return null;
        }

        try {
            return new AuthorizationCode(
                codeHash: Payload::string($data, 'codeHash'),
                clientId: Payload::string($data, 'clientId'),
                userId: Payload::string($data, 'userId'),
                redirectUri: Payload::string($data, 'redirectUri'),
                scopes: ScopeSet::fromArray(Payload::stringList($data, 'scopes')),
                expiresAt: Payload::int($data, 'expiresAt'),
                codeChallenge: Payload::nullableString($data, 'codeChallenge'),
                codeChallengeMethod: Payload::nullableString($data, 'codeChallengeMethod'),
                nonce: Payload::nullableString($data, 'nonce'),
                authTime: Payload::nullableInt($data, 'authTime'),
                createdAt: Payload::int($data, 'createdAt'),
                used: $used,
                dpopJkt: array_key_exists('dpopJkt', $data) ? Payload::nullableString($data, 'dpopJkt') : null,
            );
        } catch (StoreException|InvalidArgumentException) {
            return null;
        }
    }
}
