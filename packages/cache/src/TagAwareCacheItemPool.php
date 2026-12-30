<?php

declare(strict_types=1);

namespace Renesans\Cache;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Renesans\Cache\Exception\InvalidArgumentException;
use Renesans\Cache\Internal\Synchronizer;

final class TagAwareCacheItemPool implements CacheItemPoolInterface
{
    private readonly string $indexPrefix;

    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        string $indexPrefix = 'renesans_tag_',
        private readonly ?int $indexTtlSeconds = null,
    ) {
        if ($indexPrefix === '' || strspn($indexPrefix, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.') !== strlen($indexPrefix)) {
            throw new InvalidArgumentException('Tag index prefix must contain only A-Za-z0-9_. characters');
        }

        if ($indexTtlSeconds !== null && $indexTtlSeconds < 1) {
            throw new InvalidArgumentException('Tag index TTL must be a positive number of seconds');
        }

        $this->indexPrefix = $indexPrefix;
    }

    public function getItem(mixed $key): CacheItemInterface
    {
        return $this->pool->getItem($key);
    }

    /**
     * @return iterable<string, CacheItemInterface>
     */
    public function getItems(array $keys = []): iterable
    {
        return $this->pool->getItems($keys);
    }

    public function hasItem(mixed $key): bool
    {
        return $this->pool->hasItem($key);
    }

    public function clear(): bool
    {
        return $this->synchronize(fn (): bool => $this->pool->clear());
    }

    public function deleteItem(mixed $key): bool
    {
        return $this->synchronize(function () use ($key): bool {
            $removed = $this->pool->deleteItem($key);

            if ($this->isValidKey($key)) {
                $this->removeItemsFromTags([$key]);
            }

            return $removed;
        });
    }

    public function deleteItems(array $keys): bool
    {
        return $this->synchronize(function () use ($keys): bool {
            $removed = $this->pool->deleteItems($keys);
            $validKeys = [];

            foreach ($keys as $key) {
                if ($this->isValidKey($key)) {
                    $validKeys[] = $key;
                }
            }

            if ($validKeys !== []) {
                $this->removeItemsFromTags($validKeys);
            }

            return $removed;
        });
    }

    public function save(mixed $item): bool
    {
        return $this->synchronize(function () use ($item): bool {
            $cacheItem = $this->requireItem($item);
            $key = $this->keyString($cacheItem->getKey());
            $saved = $this->pool->save($cacheItem);

            if ($saved) {
                $this->removeItemsFromTags([$key]);
            }

            return $saved;
        });
    }

    public function saveDeferred(mixed $item): bool
    {
        return $this->pool->saveDeferred($item);
    }

    public function commit(): bool
    {
        return $this->pool->commit();
    }

    /**
     * Saves an item and associates it with the given tags. Re-saving removes
     * associations that are no longer present.
     *
     * @param array<array-key, mixed> $tags
     */
    public function saveWithTags(CacheItemInterface $item, array $tags): bool
    {
        $normalizedTags = $this->normalizeTags($tags);
        $key = $this->keyString($item->getKey());

        if (!$this->isValidKey($key)) {
            throw new InvalidArgumentException(sprintf('Cache key "%s" contains reserved characters', $key));
        }

        return $this->synchronize(function () use ($item, $key, $normalizedTags): bool {
            if (!$this->pool->save($item)) {
                return false;
            }

            $itemTagsKey = $this->itemTagsKey($key);
            $oldTags = $this->loadList($itemTagsKey);
            $oldMap = [];
            foreach ($oldTags as $tag) {
                $oldMap[$tag] = true;
            }
            $newMap = [];
            foreach ($normalizedTags as $tag) {
                $newMap[$tag] = true;
            }

            $removedTags = [];
            foreach ($oldMap as $tag => $_) {
                if (!isset($newMap[$tag])) {
                    $removedTags[] = $tag;
                }
            }

            $addedTags = [];
            foreach ($newMap as $tag => $_) {
                if (!isset($oldMap[$tag])) {
                    $addedTags[] = $tag;
                }
            }

            $success = true;
            $itemExpiresAt = $item instanceof CacheItem ? $item->getExpiresAt() : null;

            if ($removedTags !== [] || $addedTags !== []) {
                $tagKeys = [];
                foreach (array_merge($removedTags, $addedTags) as $tag) {
                    $tagKeys[$this->tagIndexKey($tag)] = $tag;
                }

                $loaded = $this->loadLists(array_keys($tagKeys));
                $changes = [];

                foreach ($removedTags as $tag) {
                    $tagKey = $this->tagIndexKey($tag);
                    $current = $loaded[$tagKey] ?? [];
                    $changes[$tagKey] = array_values(array_filter(
                        $current,
                        static fn (string $existing): bool => $existing !== $key,
                    ));
                }

                foreach ($addedTags as $tag) {
                    $tagKey = $this->tagIndexKey($tag);
                    $current = $loaded[$tagKey] ?? [];
                    if (!in_array($key, $current, true)) {
                        $current[] = $key;
                    }
                    $changes[$tagKey] = $current;
                }

                $success = $this->saveIndexValues($changes, $itemExpiresAt);
            }

            if ($normalizedTags === []) {
                $this->pool->deleteItem($itemTagsKey);
            } else {
                $success = $this->saveIndexValues([$itemTagsKey => $normalizedTags], $itemExpiresAt) && $success;
            }

            return $success;
        });
    }

    public function invalidateTag(string $tag): bool
    {
        return $this->invalidateTags([$tag]);
    }

    /**
     * @param array<array-key, mixed> $tags
     */
    public function invalidateTags(array $tags): bool
    {
        $normalizedTags = $this->normalizeTags($tags);

        if ($normalizedTags === []) {
            return true;
        }

        return $this->synchronize(function () use ($normalizedTags): bool {
            $tagIndexKeys = [];
            foreach ($normalizedTags as $tag) {
                $tagIndexKeys[$this->tagIndexKey($tag)] = true;
            }

            $loaded = $this->loadLists(array_keys($tagIndexKeys));
            $keysToDelete = [];

            foreach ($loaded as $keys) {
                foreach ($keys as $key) {
                    $keysToDelete[$key] = true;
                }
            }

            if ($keysToDelete !== []) {
                $keys = array_keys($keysToDelete);
                $this->pool->deleteItems($keys);

                $itemTagsKeys = [];
                foreach ($keys as $key) {
                    $itemTagsKeys[$this->itemTagsKey($key)] = true;
                }

                $itemTagsMap = $this->loadLists(array_keys($itemTagsKeys));
                $tagKeys = [];
                foreach ($itemTagsMap as $tags) {
                    foreach ($tags as $tag) {
                        if (!in_array($tag, $normalizedTags, true)) {
                            $tagKeys[$this->tagIndexKey($tag)] = true;
                        }
                    }
                }

                $this->pool->deleteItems(array_keys($itemTagsKeys));

                if ($tagKeys !== []) {
                    $affected = $this->loadLists(array_keys($tagKeys));
                    $changes = [];
                    foreach ($affected as $tagKey => $existingKeys) {
                        $filtered = [];
                        foreach ($existingKeys as $existingKey) {
                            if (!isset($keysToDelete[$existingKey])) {
                                $filtered[] = $existingKey;
                            }
                        }
                        $changes[$tagKey] = $filtered;
                    }
                    $this->saveIndexValues($changes);
                }
            }

            $this->pool->deleteItems(array_keys($tagIndexKeys));

            return true;
        });
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function synchronize(callable $callback): mixed
    {
        $lockKey = $this->indexPrefix . 'lock';

        if ($this->pool instanceof LockingCacheItemPoolInterface) {
            return $this->pool->withLock($lockKey, $callback);
        }

        return Synchronizer::synchronized($this->pool, $lockKey, $callback);
    }

    /**
     * @param array<array-key, mixed> $tags
     * @return list<string>
     */
    private function normalizeTags(array $tags): array
    {
        $normalized = [];

        foreach ($tags as $tag) {
            if (!is_string($tag) || $tag === '') {
                throw new InvalidArgumentException('Cache tag must be a non-empty string');
            }

            $normalized[$tag] = true;
        }

        return array_keys($normalized);
    }

    /**
     * @param list<string> $keys
     */
    private function removeItemsFromTags(array $keys): void
    {
        if ($keys === []) {
            return;
        }

        $itemTagsKeys = [];
        foreach ($keys as $key) {
            $itemTagsKeys[$this->itemTagsKey($key)] = true;
        }

        $itemTagsMap = $this->loadLists(array_keys($itemTagsKeys));
        $tagKeys = [];

        foreach ($itemTagsMap as $tags) {
            foreach ($tags as $tag) {
                $tagKeys[$this->tagIndexKey($tag)] = true;
            }
        }

        $this->pool->deleteItems(array_keys($itemTagsKeys));

        if ($tagKeys === []) {
            return;
        }

        $loaded = $this->loadLists(array_keys($tagKeys));
        $keyMap = [];
        foreach ($keys as $key) {
            $keyMap[$key] = true;
        }
        $changes = [];

        foreach ($loaded as $tagKey => $existingKeys) {
            $filtered = [];
            foreach ($existingKeys as $existingKey) {
                if (!isset($keyMap[$existingKey])) {
                    $filtered[] = $existingKey;
                }
            }
            $changes[$tagKey] = $filtered;
        }

        $this->saveIndexValues($changes);
    }

    /**
     * @param array<string, list<string>> $values key => list
     */
    private function saveIndexValues(array $values, ?float $expiresAt = null): bool
    {
        if ($values === []) {
            return true;
        }

        $deletes = [];
        $saves = [];

        foreach ($values as $indexKey => $list) {
            if ($list === []) {
                $deletes[] = $indexKey;
                continue;
            }

            $indexItem = $this->pool->getItem($indexKey);
            $indexItem->set($list);
            $targetExpiresAt = $expiresAt;

            if ($this->indexTtlSeconds !== null) {
                $configured = microtime(true) + $this->indexTtlSeconds;
                $targetExpiresAt = $targetExpiresAt === null ? $configured : max($targetExpiresAt, $configured);
            }

            if ($targetExpiresAt !== null) {
                if ($indexItem instanceof CacheItem && $indexItem->getExpiresAt() !== null) {
                    $targetExpiresAt = max($targetExpiresAt, (float) $indexItem->getExpiresAt());
                }
                $indexItem->expiresAt(new \DateTimeImmutable('@' . (string) $targetExpiresAt));
            }

            $saves[] = $indexItem;
        }

        $success = true;

        if ($deletes !== []) {
            $success = $this->pool->deleteItems($deletes);
        }

        if (count($saves) === 1) {
            return $this->pool->save($saves[0]) && $success;
        }

        foreach ($saves as $indexItem) {
            $success = $this->pool->saveDeferred($indexItem) && $success;
        }

        if (count($saves) > 1) {
            $success = $this->pool->commit() && $success;
        }

        return $success;
    }

    /**
     * @param list<string> $keys
     * @return array<string, list<string>>
     */
    private function loadLists(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $result = [];
        $items = $this->pool->getItems($keys);

        foreach ($items as $indexKey => $item) {
            if (!$item->isHit()) {
                continue;
            }

            $value = $item->get();
            if (!is_array($value)) {
                continue;
            }

            $list = [];
            foreach ($value as $entry) {
                if (is_string($entry)) {
                    $list[] = $entry;
                }
            }
            $result[(string) $indexKey] = $list;
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function loadList(string $key): array
    {
        return $this->loadLists([$key])[$key] ?? [];
    }

    private function tagIndexKey(string $tag): string
    {
        return $this->indexPrefix . 'tag.' . hash('sha256', $tag);
    }

    private function itemTagsKey(string $key): string
    {
        return $this->indexPrefix . 'item.' . hash('sha256', $key);
    }

    private function keyString(mixed $key): string
    {
        if (!is_string($key)) {
            throw new InvalidArgumentException('Cache key must be a non-empty string');
        }

        return $key;
    }

    private function requireItem(mixed $item): CacheItemInterface
    {
        if (!$item instanceof CacheItemInterface) {
            throw new InvalidArgumentException('Cache item must implement ' . CacheItemInterface::class);
        }

        return $item;
    }

    private function isValidKey(mixed $key): bool
    {
        return is_string($key)
            && $key !== ''
            && strspn($key, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.') === strlen($key);
    }
}
