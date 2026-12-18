<?php

declare(strict_types=1);

namespace Renesans\Cache\Store;

use Renesans\Cache\Exception\RedisStoreException;
use Renesans\Redis\RedisClient;

final class RedisStore implements StoreInterface
{
    private const SCAN_COUNT = 200;

    private const MAX_SCAN_ITERATIONS = 1000000;

    private const MAX_CACHED_KEYS = 512;

    private readonly string $prefix;

    /** @var array<string, string> */
    private array $redisKeys = [];

    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:cache:',
    ) {
        $this->prefix = $prefix;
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

        $value = @unserialize($raw, ['allowed_classes' => true]);

        if ($value === false && $raw !== 'b:0;') {
            $this->delete($key);

            return null;
        }

        return new CacheEntry($value, null);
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

        try {
            $payload = serialize($value);
        } catch (\Throwable $error) {
            throw new RedisStoreException('Unable to serialize cache value', 0, $error);
        }

        if ($expiresAt === null) {
            $this->executeCommand('SET', $redisKey, $payload);

            return;
        }

        $ttl = max(1, (int) ceil(($expiresAt - microtime(true)) * 1000));

        $this->executeCommand('SET', $redisKey, $payload, 'PX', $ttl);
    }

    public function delete(string $key): bool
    {
        $redisKey = $this->redisKey($key);
        $result = $this->executeCommand('DEL', $redisKey);

        return is_int($result) ? $result > 0 : (is_numeric($result) && (int) $result > 0);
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
                foreach (array_chunk($keys, self::SCAN_COUNT) as $chunk) {
                    $this->executeCommand('DEL', ...$chunk);
                }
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

    private function redisKey(string $key): string
    {
        if (isset($this->redisKeys[$key])) {
            return $this->redisKeys[$key];
        }

        $redisKey = $this->prefix . hash('sha256', $key);

        if (count($this->redisKeys) >= self::MAX_CACHED_KEYS) {
            array_shift($this->redisKeys);
        }

        return $this->redisKeys[$key] = $redisKey;
    }

    private function globPattern(): string
    {
        $escaped = '';

        foreach (str_split($this->prefix) as $character) {
            if (in_array($character, ['*', '?', '[', ']', '\\'], true)) {
                $escaped .= '\\';
            }

            $escaped .= $character;
        }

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
