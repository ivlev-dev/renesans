<?php

declare(strict_types=1);

namespace Renesans\Http\Cache;

final class MemoryResponseCacheStore
{
    /** @var array<string, list<CacheEntry>> */
    private array $buckets = [];

    private int $count = 0;

    public int $expiredCount = 0;

    public int $evictionCount = 0;

    /**
     * @param callable(string): string $requestValueResolver
     */
    public function get(string $baseKey, callable $requestValueResolver): ?CacheEntry
    {
        $bucket = $this->buckets[$baseKey] ?? null;

        if ($bucket === null) {
            return null;
        }

        $now = \microtime(true);
        $count = \count($bucket);

        if ($count === 1) {
            $entry = $bucket[0];

            if ($now >= $entry->expiresAt) {
                $this->expiredCount++;
                $this->count--;
                unset($this->buckets[$baseKey]);

                return null;
            }

            return $entry->matches($requestValueResolver) ? $entry : null;
        }

        $hasExpired = false;

        foreach ($bucket as $entry) {
            if ($now >= $entry->expiresAt) {
                $hasExpired = true;
                break;
            }
        }

        if (!$hasExpired) {
            foreach ($bucket as $entry) {
                if ($entry->matches($requestValueResolver)) {
                    return $entry;
                }
            }

            return null;
        }

        $remaining = [];
        $match = null;

        foreach ($bucket as $entry) {
            if ($now >= $entry->expiresAt) {
                $this->expiredCount++;
                $this->count--;

                continue;
            }

            if ($match === null && $entry->matches($requestValueResolver)) {
                $match = $entry;
            }

            $remaining[] = $entry;
        }

        if ($remaining === []) {
            unset($this->buckets[$baseKey]);
        } else {
            $this->buckets[$baseKey] = $remaining;
        }

        return $match;
    }

    public function put(CacheEntry $entry, int $maxEntries): bool
    {
        if ($maxEntries <= 0) {
            return false;
        }

        $now = \microtime(true);
        $this->purgeExpired($now, $entry->baseKey);

        $bucket = $this->buckets[$entry->baseKey] ?? [];
        $replaced = false;

        foreach ($bucket as $index => $existing) {
            if ($existing->hasSameVary($entry->varyNames, $entry->varyValues)) {
                $bucket[$index] = $entry;
                $replaced = true;
                break;
            }
        }

        if (!$replaced) {
            while ($this->count >= $maxEntries) {
                if (!$this->evictOldest()) {
                    return false;
                }
            }

            $bucket[] = $entry;
            $this->count++;
        }

        $this->buckets[$entry->baseKey] = $bucket;

        return true;
    }

    public function clear(): void
    {
        $this->buckets = [];
        $this->count = 0;
    }

    /**
     * @param callable(CacheEntry): bool $predicate
     */
    public function removeWhere(callable $predicate): int
    {
        $removed = 0;

        foreach ($this->buckets as $baseKey => $bucket) {
            $remaining = [];

            foreach ($bucket as $entry) {
                if ($predicate($entry)) {
                    $removed++;
                    $this->count--;

                    continue;
                }

                $remaining[] = $entry;
            }

            if ($remaining === []) {
                unset($this->buckets[$baseKey]);
            } else {
                $this->buckets[$baseKey] = $remaining;
            }
        }

        return $removed;
    }

    public function count(): int
    {
        return $this->count;
    }

    private function purgeExpired(float $now, string $baseKey): void
    {
        $bucket = $this->buckets[$baseKey] ?? null;

        if ($bucket === null) {
            return;
        }

        $remaining = [];

        foreach ($bucket as $entry) {
            if ($now >= $entry->expiresAt) {
                $this->expiredCount++;
                $this->count--;

                continue;
            }

            $remaining[] = $entry;
        }

        if ($remaining === []) {
            unset($this->buckets[$baseKey]);
        } else {
            $this->buckets[$baseKey] = $remaining;
        }
    }

    private function evictOldest(): bool
    {
        $oldestBaseKey = null;
        $oldestStoredAt = \INF;

        foreach ($this->buckets as $baseKey => $bucket) {
            foreach ($bucket as $entry) {
                if ($entry->storedAt < $oldestStoredAt) {
                    $oldestStoredAt = $entry->storedAt;
                    $oldestBaseKey = $baseKey;
                }
            }
        }

        if ($oldestBaseKey === null) {
            return false;
        }

        $bucket = $this->buckets[$oldestBaseKey];
        foreach ($bucket as $index => $entry) {
            if ($entry->storedAt === $oldestStoredAt) {
                unset($bucket[$index]);
                $this->buckets[$oldestBaseKey] = \array_values($bucket);
                $this->count--;
                $this->evictionCount++;

                return true;
            }
        }

        return false;
    }
}
