<?php

declare(strict_types=1);

namespace Renesans\Http\Cache;

use Renesans\Http\Cache\Internal\LruNode;

/**
 * In-memory response cache store with Vary buckets and O(1) LRU eviction.
 */
final class MemoryResponseCacheStore implements ResponseCacheStoreInterface
{
    /** @var array<string, array<int, LruNode>> baseKey => node id => node */
    private array $buckets = [];

    /** @var array<int, LruNode> node id => node */
    private array $nodes = [];

    private ?LruNode $head = null;

    private ?LruNode $tail = null;

    private int $count = 0;

    public int $expiredCount = 0;

    public int $evictionCount = 0;

    /**
     * @param callable(string): string $requestValueResolver
     */
    public function get(string $baseKey, callable $requestValueResolver): ?CacheEntry
    {
        if (!isset($this->buckets[$baseKey])) {
            return null;
        }

        $this->purgeExpired(microtime(true), $baseKey);
        $bucket = $this->buckets[$baseKey] ?? null;

        if ($bucket === null) {
            return null;
        }

        foreach ($bucket as $node) {
            if ($node->entry->matches($requestValueResolver)) {
                $this->moveToFront($node);

                return $node->entry;
            }
        }

        return null;
    }

    public function put(CacheEntry $entry, int $maxEntries): bool
    {
        if ($maxEntries <= 0) {
            return false;
        }

        $this->purgeExpired(microtime(true), $entry->baseKey);
        $bucket = $this->buckets[$entry->baseKey] ?? [];

        foreach ($bucket as $node) {
            if ($node->entry->hasSameVary($entry->varyNames, $entry->varyValues)) {
                $node->entry = $entry;
                $this->moveToFront($node);

                return true;
            }
        }

        while ($this->count >= $maxEntries) {
            if (!$this->evictLeastRecentlyUsed()) {
                return false;
            }
        }

        $node = new LruNode($entry, $entry->baseKey);
        $id = \spl_object_id($node);
        $this->nodes[$id] = $node;
        $this->buckets[$entry->baseKey][$id] = $node;
        $this->linkToFront($node);
        $this->count++;

        return true;
    }

    public function clear(): void
    {
        $this->buckets = [];
        $this->nodes = [];
        $this->head = null;
        $this->tail = null;
        $this->count = 0;
    }

    /**
     * @param callable(CacheEntry): bool $predicate
     */
    public function removeWhere(callable $predicate): int
    {
        $removed = 0;

        foreach ($this->nodes as $node) {
            if (!$predicate($node->entry)) {
                continue;
            }

            $this->removeNode($node);
            $removed++;
        }

        return $removed;
    }

    public function count(): int
    {
        return $this->count;
    }

    public function getEvictionCount(): int
    {
        return $this->evictionCount;
    }

    public function getExpiredCount(): int
    {
        return $this->expiredCount;
    }

    private function purgeExpired(float $now, string $baseKey): void
    {
        $bucket = $this->buckets[$baseKey] ?? null;

        if ($bucket === null) {
            return;
        }

        foreach ($bucket as $node) {
            if ($now < $node->entry->expiresAt) {
                continue;
            }

            $this->expiredCount++;
            $this->removeNode($node);
        }
    }

    private function evictLeastRecentlyUsed(): bool
    {
        $node = $this->tail;

        if ($node === null) {
            return false;
        }

        $this->removeNode($node);
        $this->evictionCount++;

        return true;
    }

    private function removeNode(LruNode $node): void
    {
        $this->unlink($node);
        unset($this->nodes[\spl_object_id($node)]);

        $id = \spl_object_id($node);
        unset($this->buckets[$node->baseKey][$id]);

        if (($this->buckets[$node->baseKey] ?? null) === []) {
            unset($this->buckets[$node->baseKey]);
        }

        $this->count--;
    }

    private function moveToFront(LruNode $node): void
    {
        if ($this->head === $node) {
            return;
        }

        $this->unlink($node);
        $this->linkToFront($node);
    }

    private function linkToFront(LruNode $node): void
    {
        $node->prev = null;
        $node->next = $this->head;

        if ($this->head !== null) {
            $this->head->prev = $node;
        } else {
            $this->tail = $node;
        }

        $this->head = $node;
    }

    private function unlink(LruNode $node): void
    {
        if ($node->prev !== null) {
            $node->prev->next = $node->next;
        } else {
            $this->head = $node->next;
        }

        if ($node->next !== null) {
            $node->next->prev = $node->prev;
        } else {
            $this->tail = $node->prev;
        }

        $node->prev = null;
        $node->next = null;
    }
}
