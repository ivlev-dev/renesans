<?php

declare(strict_types=1);

namespace Renesans\Http\Cache;

use Renesans\Redis\RedisClient;

/**
 * Redis-backed response cache store for multi-worker deployments.
 *
 * Layout under the configured prefix:
 *  - <prefix>bucket:<sha256(baseKey)> — serialized list of Vary representations;
 *  - <prefix>lru — sorted set of "<bucketHash>|<varySignature>" scored by last use.
 *
 * All operations are executed through RedisClient and therefore must run in a
 * coroutine. Bucket updates are read-modify-write; concurrent writers for the
 * same baseKey are last-writer-wins.
 */
final class RedisResponseCacheStore implements ResponseCacheStoreInterface
{
    private const SCAN_COUNT = 200;

    private const MAX_SCAN_ITERATIONS = 1000000;

    private int $expiredCount = 0;

    private int $evictionCount = 0;

    public function __construct(
        private readonly RedisClient $redis,
        private readonly string $prefix = 'renesans:http:cache:',
    ) {
    }

    /**
     * @param callable(string): string $requestValueResolver
     */
    public function get(string $baseKey, callable $requestValueResolver): ?CacheEntry
    {
        $bucketHash = $this->bucketHash($baseKey);
        $entries = $this->loadBucketByHash($bucketHash);
        $now = microtime(true);
        $changed = false;
        $remaining = [];

        foreach ($entries as $entry) {
            if ($now >= $entry->expiresAt) {
                $this->expiredCount++;
                $changed = true;
                $this->removeLruMember($bucketHash, $entry);
                continue;
            }

            $remaining[] = $entry;
        }

        $match = null;

        foreach ($remaining as $entry) {
            if ($entry->matches($requestValueResolver)) {
                $match = $entry;
                break;
            }
        }

        if ($changed) {
            $this->saveBucketByHash($bucketHash, $remaining);
        }

        if ($match === null) {
            return null;
        }

        $this->touchLruMember($bucketHash, $match);

        return $match;
    }

    public function put(CacheEntry $entry, int $maxEntries): bool
    {
        if ($maxEntries <= 0) {
            return false;
        }

        $bucketHash = $this->bucketHash($entry->baseKey);
        $entries = $this->purgeExpired($bucketHash, $this->loadBucketByHash($bucketHash));

        foreach ($entries as $index => $existing) {
            if ($existing->hasSameVary($entry->varyNames, $entry->varyValues)) {
                $entries[$index] = $entry;
                $this->saveBucketByHash($bucketHash, $entries);
                $this->touchLruMember($bucketHash, $entry);

                return true;
            }
        }

        $count = (int) $this->redis->command('ZCARD', $this->lruKey());

        while ($count >= $maxEntries) {
            if (!$this->evictLeastRecentlyUsed()) {
                return false;
            }

            $count--;
        }

        // Eviction may have removed another representation of the same bucket.
        $entries = $this->loadBucketByHash($bucketHash);
        $entries[] = $entry;
        $this->saveBucketByHash($bucketHash, $entries);
        $this->touchLruMember($bucketHash, $entry);

        return true;
    }

    public function clear(): void
    {
        $pattern = $this->escapeGlob($this->prefix) . 'bucket:*';
        $cursor = '0';
        $iterations = 0;

        do {
            $response = $this->redis->command('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT);

            if (!is_array($response) || !array_key_exists(0, $response) || !array_key_exists(1, $response) || !is_array($response[1])) {
                throw new \RuntimeException('Redis SCAN returned an unexpected response');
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
                    $this->redis->del(...$chunk);
                }
            }

            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new \RuntimeException('Redis SCAN exceeded the maximum number of iterations');
            }
        } while ($cursor !== '0');

        $this->redis->del($this->lruKey());
    }

    /**
     * @param callable(CacheEntry): bool $predicate
     */
    public function removeWhere(callable $predicate): int
    {
        $pattern = $this->escapeGlob($this->prefix) . 'bucket:*';
        $cursor = '0';
        $iterations = 0;
        $removed = 0;
        $keyPrefixLength = strlen($this->prefix . 'bucket:');

        do {
            $response = $this->redis->command('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', self::SCAN_COUNT);

            if (!is_array($response) || !array_key_exists(0, $response) || !array_key_exists(1, $response) || !is_array($response[1])) {
                throw new \RuntimeException('Redis SCAN returned an unexpected response');
            }

            $cursor = (string) $response[0];

            foreach ($response[1] as $redisKey) {
                if (!is_string($redisKey)) {
                    continue;
                }

                $bucketHash = substr($redisKey, $keyPrefixLength);
                $entries = $this->loadBucketByKey($redisKey);

                if ($entries === []) {
                    continue;
                }

                $remaining = [];

                foreach ($entries as $entry) {
                    if ($predicate($entry)) {
                        $this->removeLruMember($bucketHash, $entry);
                        $removed++;
                        continue;
                    }

                    $remaining[] = $entry;
                }

                if (count($remaining) !== count($entries)) {
                    $this->saveBucketByKey($redisKey, $remaining);
                }
            }

            $iterations++;

            if ($iterations > self::MAX_SCAN_ITERATIONS) {
                throw new \RuntimeException('Redis SCAN exceeded the maximum number of iterations');
            }
        } while ($cursor !== '0');

        return $removed;
    }

    public function count(): int
    {
        return (int) $this->redis->command('ZCARD', $this->lruKey());
    }

    public function getEvictionCount(): int
    {
        return $this->evictionCount;
    }

    public function getExpiredCount(): int
    {
        return $this->expiredCount;
    }

    /**
     * @param list<CacheEntry> $entries
     * @return list<CacheEntry>
     */
    private function purgeExpired(string $bucketHash, array $entries): array
    {
        $now = microtime(true);
        $remaining = [];
        $changed = false;

        foreach ($entries as $entry) {
            if ($now >= $entry->expiresAt) {
                $this->expiredCount++;
                $this->removeLruMember($bucketHash, $entry);
                $changed = true;
                continue;
            }

            $remaining[] = $entry;
        }

        if ($changed) {
            $this->saveBucketByHash($bucketHash, $remaining);
        }

        return $remaining;
    }

    private function evictLeastRecentlyUsed(): bool
    {
        while (true) {
            $members = $this->redis->zrange($this->lruKey(), 0, 0);

            if ($members === []) {
                return false;
            }

            $member = $members[0];

            if (!is_string($member)) {
                $this->redis->command('ZREM', $this->lruKey(), $member);
                continue;
            }

            $partition = explode('|', $member, 2);

            if (count($partition) !== 2) {
                $this->redis->command('ZREM', $this->lruKey(), $member);
                continue;
            }

            [$bucketHash, $signature] = $partition;
            $entries = $this->loadBucketByHash($bucketHash);
            $remaining = [];
            $removed = false;

            foreach ($entries as $entry) {
                if (!$removed && $this->entrySignature($entry) === $signature) {
                    $removed = true;
                    continue;
                }

                $remaining[] = $entry;
            }

            if (!$removed) {
                $this->redis->command('ZREM', $this->lruKey(), $member);
                continue;
            }

            $this->saveBucketByHash($bucketHash, $remaining);
            $this->redis->command('ZREM', $this->lruKey(), $member);
            $this->evictionCount++;

            return true;
        }
    }

    /**
     * @return list<CacheEntry>
     */
    private function loadBucketByHash(string $bucketHash): array
    {
        return $this->loadBucketByKey($this->prefix . 'bucket:' . $bucketHash);
    }

    /**
     * @return list<CacheEntry>
     */
    private function loadBucketByKey(string $redisKey): array
    {
        $raw = $this->redis->command('GET', $redisKey);

        if (!is_string($raw) || $raw === '') {
            return [];
        }

        // Cached payload may be corrupt or stale; failure is reported via false.
        $decoded = @unserialize($raw, ['allowed_classes' => [CacheEntry::class]]);

        if (!is_array($decoded)) {
            return [];
        }

        $entries = [];

        foreach ($decoded as $entry) {
            if ($entry instanceof CacheEntry) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param list<CacheEntry> $entries
     */
    private function saveBucketByHash(string $bucketHash, array $entries): void
    {
        $this->saveBucketByKey($this->prefix . 'bucket:' . $bucketHash, $entries);
    }

    /**
     * @param list<CacheEntry> $entries
     */
    private function saveBucketByKey(string $redisKey, array $entries): void
    {
        if ($entries === []) {
            $this->redis->del($redisKey);

            return;
        }

        try {
            $payload = serialize($entries);
        } catch (\Throwable $error) {
            throw new \RuntimeException('Unable to serialize HTTP response cache bucket', 0, $error);
        }

        $this->redis->set($redisKey, $payload);
    }

    private function touchLruMember(string $bucketHash, CacheEntry $entry): void
    {
        $this->redis->command(
            'ZADD',
            $this->lruKey(),
            microtime(true),
            $this->lruMember($bucketHash, $entry),
        );
    }

    private function removeLruMember(string $bucketHash, CacheEntry $entry): void
    {
        $this->redis->command('ZREM', $this->lruKey(), $this->lruMember($bucketHash, $entry));
    }

    private function lruMember(string $bucketHash, CacheEntry $entry): string
    {
        return $bucketHash . '|' . $this->entrySignature($entry);
    }

    private function entrySignature(CacheEntry $entry): string
    {
        $values = [];

        foreach ($entry->varyNames as $name) {
            $values[] = $entry->varyValues[$name] ?? '';
        }

        return hash('sha256', serialize([$entry->varyNames, $values]));
    }

    private function bucketHash(string $baseKey): string
    {
        return hash('sha256', $baseKey);
    }

    private function lruKey(): string
    {
        return $this->prefix . 'lru';
    }

    private function escapeGlob(string $value): string
    {
        $escaped = '';

        foreach (str_split($value) as $character) {
            if (in_array($character, ['*', '?', '[', ']', '\\'], true)) {
                $escaped .= '\\';
            }

            $escaped .= $character;
        }

        return $escaped;
    }
}
