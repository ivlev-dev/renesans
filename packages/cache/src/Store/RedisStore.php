<?php

declare(strict_types=1);

namespace Renesans\Cache\Store;

use Renesans\Cache\Exception\CacheException;
use Renesans\Cache\Exception\RedisStoreException;
use Renesans\Cache\Internal\ValueSerializer;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Future;
use Renesans\Redis\RedisClient;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class RedisStore implements BatchStoreInterface, LockingStoreInterface
{
    private const SCAN_COUNT = 200;

    private const LOCK_TTL_MS = 30_000;

    private const LOCK_WAIT_TIMEOUT_SECONDS = 30.0;

    private const LOCK_RETRY_SECONDS = 0.005;

    private const RELEASE_LOCK_SCRIPT = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
  return redis.call('DEL', KEYS[1])
end
return 0
LUA;

    private const RENEW_LOCK_SCRIPT = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
  return redis.call('PEXPIRE', KEYS[1], ARGV[2])
end
return 0
LUA;

    private const MAX_SCAN_ITERATIONS = 1000000;

    private const MAX_CACHED_KEYS = 512;

    private const BATCH_SIZE = 256;

    private readonly string $prefix;

    private readonly string $namespace;

    private readonly ValueSerializer $serializer;

    /** @var array<string, string> */
    private array $redisKeys = [];

    private readonly int $lockTtlMs;

    /**
     * @param array<array-key, mixed> $allowedClasses
     */
    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:cache:',
        array $allowedClasses = [],
        int $lockTtlMs = self::LOCK_TTL_MS,
    ) {
        if (trim($prefix) === '') {
            throw new RedisStoreException('Redis cache prefix must not be empty');
        }

        if ($lockTtlMs < 10) {
            throw new RedisStoreException('Redis cache lock TTL must be at least 10 milliseconds');
        }

        $this->lockTtlMs = $lockTtlMs;
        $this->prefix = $prefix;
        $this->namespace = $prefix . 'store:' . substr(hash('sha256', $prefix), 0, 16) . ':';

        try {
            $this->serializer = new ValueSerializer($allowedClasses);
        } catch (CacheException $error) {
            throw new RedisStoreException($error->getMessage(), 0, $error);
        }
    }

    public function get(string $key): ?CacheEntry
    {
        $redisKey = $this->redisKey($key);
        $raw = $this->executeCommand('GET', $redisKey);

        if ($raw === null || $raw === false) {
            return null;
        }

        if (!is_string($raw)) {
            throw new RedisStoreException('Redis GET returned an unexpected value');
        }

        $entry = $this->decodeEntry($raw);

        if ($entry === null) {
            $this->delete($key);

            return null;
        }

        return $entry;
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheEntry>
     */
    public function getMany(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $entries = [];
        $invalidKeys = [];

        foreach (array_chunk($keys, self::BATCH_SIZE, true) as $chunk) {
            $chunkRedisKeys = [];

            foreach ($chunk as $key) {
                $chunkRedisKeys[] = $this->redisKey($key);
            }

            $response = $this->executeCommand('MGET', ...$chunkRedisKeys);

            if (!is_array($response) || count($response) !== count($chunkRedisKeys)) {
                throw new RedisStoreException('Redis MGET returned an unexpected response');
            }

            $values = array_values($response);
            $chunkKeys = array_values($chunk);

            foreach ($chunkKeys as $index => $key) {
                $raw = $values[$index] ?? null;

                if ($raw === null || $raw === false) {
                    continue;
                }

                if (!is_string($raw)) {
                    throw new RedisStoreException('Redis MGET returned an unexpected value');
                }

                $entry = $this->decodeEntry($raw);

                if ($entry === null) {
                    $invalidKeys[] = $key;
                    continue;
                }

                $entries[$key] = $entry;
            }
        }

        if ($invalidKeys !== []) {
            $this->deleteMany($invalidKeys);
        }

        return $entries;
    }

    public function set(string $key, mixed $value, ?float $expiresAt): void
    {
        $redisKey = $this->redisKey($key);

        if ($expiresAt !== null) {
            $now = microtime(true);

            if ($expiresAt <= $now) {
                $this->delete($key);

                return;
            }
        }

        $payload = $this->encodeValue($value);

        if ($expiresAt === null) {
            $this->executeCommand('SET', $redisKey, $payload);

            return;
        }

        $ttl = max(1, (int) ceil(($expiresAt - microtime(true)) * 1000));

        $this->executeCommand('SET', $redisKey, $payload, 'PX', $ttl);
    }

    /**
     * @param array<string, CacheEntry> $entries
     */
    public function setMany(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $now = microtime(true);
        $payloads = [];
        $expiredKeys = [];
        $hasTtl = false;

        foreach ($entries as $key => $entry) {
            if ($entry->expiresAt !== null && $entry->expiresAt <= $now) {
                $expiredKeys[] = $key;
                continue;
            }

            $payloads[$key] = $this->encodeValue($entry->value);

            if ($entry->expiresAt !== null) {
                $hasTtl = true;
            }
        }

        if ($expiredKeys !== []) {
            $this->deleteMany($expiredKeys);
        }

        if ($payloads === []) {
            return;
        }

        if (!$hasTtl) {
            foreach (array_chunk($payloads, self::BATCH_SIZE, true) as $chunk) {
                $args = [];

                foreach ($chunk as $key => $payload) {
                    $args[] = $this->redisKey($key);
                    $args[] = $payload;
                }

                $this->executeCommand('MSET', ...$args);
            }

            return;
        }

        $commands = [];

        foreach ($payloads as $key => $payload) {
            $redisKey = $this->redisKey($key);
            $expiresAt = $entries[$key]->expiresAt;

            if ($expiresAt === null) {
                $commands[] = ['SET', $redisKey, $payload];
                continue;
            }

            $ttl = max(1, (int) ceil(($expiresAt - $now) * 1000));
            $commands[] = ['SET', $redisKey, $payload, 'PX', $ttl];
        }

        foreach (array_chunk($commands, self::BATCH_SIZE) as $chunk) {
            $this->executePipeline($chunk);
        }
    }

    public function delete(string $key): bool
    {
        $redisKey = $this->redisKey($key);
        $result = $this->executeCommand('DEL', $redisKey);

        return is_int($result) ? $result > 0 : (is_numeric($result) && (int) $result > 0);
    }

    /**
     * @param list<string> $keys
     */
    public function deleteMany(array $keys): bool
    {
        if ($keys === []) {
            return true;
        }

        $redisKeys = [];

        foreach ($keys as $key) {
            $redisKeys[$this->redisKey($key)] = true;
        }

        $this->deleteRedisKeys(array_keys($redisKeys));

        return true;
    }

    public function clear(): bool
    {
        $pattern = $this->globPattern();
        $cursor = '0';
        $iterations = 0;

        do {
            $response = $this->executeCommand('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT);

            if (!is_array($response) || !array_key_exists(0, $response) || !array_key_exists(1, $response) || !is_array($response[1])) {
                throw new RedisStoreException('Redis SCAN returned an unexpected response');
            }

            $cursor = (string) $response[0];
            $keys = [];

            foreach ($response[1] as $key) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
            }

            if ($keys !== []) {
                $this->deleteRedisKeys($keys);
            }

            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new RedisStoreException('Redis SCAN exceeded the maximum number of iterations');
            }
        } while ($cursor !== '0');

        return true;
    }

    public function has(string $key): bool
    {
        $redisKey = $this->redisKey($key);
        $result = $this->executeCommand('EXISTS', $redisKey);

        return is_int($result) ? $result > 0 : (is_numeric($result) && (int) $result > 0);
    }

    public function withLock(string $key, callable $callback): mixed
    {
        $lockKey = $this->lockKey($key);
        $token = bin2hex(random_bytes(16));
        $deadline = microtime(true) + self::LOCK_WAIT_TIMEOUT_SECONDS;

        while (true) {
            $result = $this->executeCommand('SET', $lockKey, $token, 'NX', 'PX', $this->lockTtlMs);

            if ($result === 'OK' || $result === true) {
                break;
            }

            if (microtime(true) >= $deadline) {
                throw new RedisStoreException('Unable to acquire Redis cache lock');
            }

            if (Coroutine::getCurrent() !== null) {
                delay(self::LOCK_RETRY_SECONDS);
            } else {
                usleep((int) (self::LOCK_RETRY_SECONDS * 1_000_000));
            }
        }

        $cancellation = null;
        $watchdog = null;

        if (Coroutine::getCurrent() !== null) {
            $cancellation = new CancellationSource();
            $cancellationToken = $cancellation->getToken();
            $interval = max(0.02, $this->lockTtlMs / 3000.0);
            $lockTtlMs = $this->lockTtlMs;

            $watchdog = async(function () use ($lockKey, $token, $interval, $lockTtlMs, $cancellationToken): void {
                try {
                    while (!$cancellationToken->isCancelled()) {
                        delay($interval, $cancellationToken);
                        $renewed = $this->executeCommand(
                            'EVAL',
                            self::RENEW_LOCK_SCRIPT,
                            1,
                            $lockKey,
                            $token,
                            $lockTtlMs,
                        );

                        if ((int) $renewed !== 1) {
                            return;
                        }
                    }
                } catch (\Throwable) {
                    return;
                }
            });
        }

        try {
            return $callback();
        } finally {
            if ($cancellation !== null) {
                try {
                    $cancellation->cancel();
                } catch (\Throwable $error) {
                    \error_log(sprintf(
                        'Redis cache lock watchdog cancellation failed: %s: %s',
                        $error::class,
                        $error->getMessage(),
                    ));
                }
            }

            if ($watchdog instanceof Future) {
                try {
                    $watchdog->await();
                } catch (OperationCancelledException) {
                    $watchdog = null;
                } catch (\Throwable $error) {
                    \error_log(sprintf(
                        'Redis cache lock watchdog failed: %s: %s',
                        $error::class,
                        $error->getMessage(),
                    ));
                }
            }

            $this->executeCommand('EVAL', self::RELEASE_LOCK_SCRIPT, 1, $lockKey, $token);
        }
    }

    private function decodeEntry(string $raw): ?CacheEntry
    {
        $decoded = $this->serializer->decode($raw);

        if (!$decoded['valid']) {
            return null;
        }

        return new CacheEntry($decoded['value'], null);
    }

    private function encodeValue(mixed $value): string
    {
        try {
            return $this->serializer->encode($value);
        } catch (CacheException $error) {
            throw new RedisStoreException($error->getMessage(), 0, $error);
        } catch (\Throwable $error) {
            throw new RedisStoreException('Unable to serialize cache value', 0, $error);
        }
    }

    /**
     * @param list<string> $redisKeys
     */
    private function deleteRedisKeys(array $redisKeys): int
    {
        $deleted = 0;

        foreach (array_chunk($redisKeys, self::BATCH_SIZE) as $chunk) {
            $result = $this->executeCommand('DEL', ...$chunk);

            if (is_int($result)) {
                $deleted += $result;
            } elseif (is_numeric($result)) {
                $deleted += (int) $result;
            }
        }

        return $deleted;
    }

    /**
     * @param list<list<mixed>> $commands
     * @return list<mixed>
     */
    private function executePipeline(array $commands): array
    {
        try {
            $results = $this->redis->pipeline($commands);
        } catch (RedisStoreException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new RedisStoreException('Redis operation failed: ' . $error->getMessage(), 0, $error);
        }

        foreach ($results as $result) {
            if ($result instanceof \Throwable) {
                throw new RedisStoreException('Redis operation failed: ' . $result->getMessage(), 0, $result);
            }
        }

        return $results;
    }

    private function redisKey(string $key): string
    {
        if (isset($this->redisKeys[$key])) {
            return $this->redisKeys[$key];
        }

        $redisKey = $this->namespace . hash('sha256', $key);

        if (count($this->redisKeys) >= self::MAX_CACHED_KEYS) {
            unset($this->redisKeys[array_key_first($this->redisKeys)]);
        }

        return $this->redisKeys[$key] = $redisKey;
    }

    private function lockKey(string $key): string
    {
        return 'renesans:cache-lock:' . hash('sha256', $this->prefix) . ':' . hash('sha256', $key);
    }

    private function globPattern(): string
    {
        $escaped = strtr($this->namespace, [
            '\\' => '\\\\',
            '*' => '\\*',
            '?' => '\\?',
            '[' => '\\[',
            ']' => '\\]',
        ]);

        return $escaped . '*';
    }

    private function executeCommand(string $name, mixed ...$args): mixed
    {
        try {
            return $this->redis->command($name, ...$args);
        } catch (RedisStoreException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new RedisStoreException('Redis operation failed: ' . $error->getMessage(), 0, $error);
        }
    }
}
