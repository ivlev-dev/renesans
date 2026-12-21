<?php

declare(strict_types=1);

namespace Renesans\Features\Store;

use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureStoreException;
use Renesans\Features\FeatureStoreInterface;
use Renesans\Features\Internal\FeatureFlagJson;
use Renesans\Redis\RedisClient;
use Throwable;

final class RedisFeatureStore implements FeatureStoreInterface
{
    private const int SCAN_COUNT = 200;

    private const int MAX_SCAN_ITERATIONS = 1_000_000;

    private readonly string $prefix;

    private readonly ?int $ttlSeconds;

    public function __construct(
        private readonly RedisClient $redis,
        string $prefix = 'renesans:features:',
        ?int $ttlSeconds = null,
    ) {
        if (trim($prefix) === '') {
            throw new FeatureStoreException('Redis feature store prefix must not be empty');
        }

        if (str_contains($prefix, "\0")) {
            throw new FeatureStoreException('Redis feature store prefix must not contain null bytes');
        }

        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            throw new FeatureStoreException('Redis feature store TTL must be a positive number of seconds');
        }

        $this->prefix = $prefix;
        $this->ttlSeconds = $ttlSeconds;
    }

    public function get(string $name): ?FeatureFlag
    {
        $raw = $this->execute(fn (): mixed => $this->redis->get($this->key($name)));

        if ($raw === null) {
            return null;
        }

        if (!is_string($raw)) {
            throw new FeatureStoreException('Redis GET returned an unexpected value');
        }

        return FeatureFlagJson::decode($raw, $name);
    }

    /**
     * @return array<string, FeatureFlag>
     */
    public function all(): array
    {
        $keys = $this->scanKeys();

        if ($keys === []) {
            return [];
        }

        $commands = [];
        foreach ($keys as $key) {
            $commands[] = ['GET', $key];
        }

        $response = $this->execute(fn (): mixed => $this->redis->pipeline($commands));

        if (!is_array($response)) {
            throw new FeatureStoreException('Redis pipeline returned an unexpected response');
        }

        $values = array_values($response);
        $flags = [];

        foreach ($keys as $index => $key) {
            $raw = $values[$index] ?? null;

            if ($raw === null) {
                continue;
            }

            if ($raw instanceof Throwable) {
                throw new FeatureStoreException('Redis operation failed: ' . $raw->getMessage(), 0, $raw);
            }

            if (!is_string($raw)) {
                throw new FeatureStoreException('Redis GET returned an unexpected value');
            }

            $flag = FeatureFlagJson::decode($raw);

            if ($this->key($flag->name) !== $key) {
                throw new FeatureStoreException('Redis feature flag key mismatch');
            }

            $flags[$flag->name] = $flag;
        }

        ksort($flags, SORT_STRING);

        return $flags;
    }

    public function set(FeatureFlag $flag): void
    {
        $payload = FeatureFlagJson::encode($flag);
        $key = $this->key($flag->name);
        $ttl = $this->ttlSeconds;
        $stored = $this->execute(fn (): mixed => $this->redis->set($key, $payload, $ttl));

        if ($stored !== true) {
            throw new FeatureStoreException('Redis failed to store feature flag');
        }
    }

    public function delete(string $name): void
    {
        $this->execute(fn (): mixed => $this->redis->del($this->key($name)));
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    private function key(string $name): string
    {
        return $this->prefix . 'flag:' . hash('sha256', $name);
    }

    /**
     * @return list<string>
     */
    private function scanKeys(): array
    {
        $pattern = self::escapeGlob($this->prefix) . 'flag:*';
        $cursor = '0';
        $iterations = 0;
        $keys = [];
        $seen = [];

        do {
            $response = $this->execute(
                fn (): mixed => $this->redis->command(
                    'SCAN',
                    $cursor,
                    'MATCH',
                    $pattern,
                    'COUNT',
                    self::SCAN_COUNT,
                ),
            );

            if (
                !is_array($response)
                || !array_key_exists(0, $response)
                || !array_key_exists(1, $response)
                || !is_array($response[1])
            ) {
                throw new FeatureStoreException('Redis SCAN returned an unexpected response');
            }

            $cursorRaw = $response[0];

            if (!is_string($cursorRaw) && !is_int($cursorRaw)) {
                throw new FeatureStoreException('Redis SCAN returned an unexpected cursor');
            }

            $cursor = (string) $cursorRaw;

            foreach ($response[1] as $key) {
                if (!is_string($key) || isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $keys[] = $key;
            }

            $iterations++;
            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new FeatureStoreException('Redis SCAN exceeded the maximum number of iterations');
            }
        } while ($cursor !== '0');

        return $keys;
    }

    private static function escapeGlob(string $value): string
    {
        $escaped = '';
        $length = strlen($value);

        for ($index = 0; $index < $length; $index++) {
            $character = $value[$index];

            if (in_array($character, ['*', '?', '[', ']', '\\'], true)) {
                $escaped .= '\\';
            }

            $escaped .= $character;
        }

        return $escaped;
    }

    private function execute(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (FeatureStoreException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new FeatureStoreException(
                'Redis feature store operation failed: ' . $error->getMessage(),
                0,
                $error,
            );
        }
    }
}
