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
    ) {
        if ($indexPrefix === '' || strspn($indexPrefix, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.') !== strlen($indexPrefix)) {
            throw new InvalidArgumentException('Tag index prefix must contain only A-Za-z0-9_. characters');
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
                $this->removeItemFromTags($key);
            }

            return $removed;
        });
    }

    public function deleteItems(array $keys): bool
    {
        return $this->synchronize(function () use ($keys): bool {
            $removed = $this->pool->deleteItems($keys);

            foreach ($keys as $key) {
                if ($this->isValidKey($key)) {
                    $this->removeItemFromTags($key);
                }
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
                $this->removeItemFromTags($key);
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

            $oldTags = $this->loadList($this->itemTagsKey($key));
            $success = true;

            foreach ($oldTags as $tag) {
                if (!in_array($tag, $normalizedTags, true)) {
                    $success = $this->updateTagIndex($tag, $key, false) && $success;
                }
            }

            foreach ($normalizedTags as $tag) {
                if (!in_array($tag, $oldTags, true)) {
                    $success = $this->updateTagIndex($tag, $key, true) && $success;
                }
            }

            $itemTagsKey = $this->itemTagsKey($key);

            if ($normalizedTags === []) {
                $this->pool->deleteItem($itemTagsKey);
            } else {
                $indexItem = $this->pool->getItem($itemTagsKey);
                $indexItem->set($normalizedTags);

                if (!$this->pool->save($indexItem)) {
                    $success = false;
                }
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
            foreach ($normalizedTags as $tag) {
                $tagIndexKey = $this->tagIndexKey($tag);
                $keys = $this->loadList($tagIndexKey);

                if ($keys !== []) {
                    $this->pool->deleteItems($keys);

                    foreach ($keys as $key) {
                        $this->removeItemFromTags($key);
                    }
                }

                $this->pool->deleteItem($tagIndexKey);
            }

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

    private function removeItemFromTags(string $key): void
    {
        $itemTagsKey = $this->itemTagsKey($key);
        $tags = $this->loadList($itemTagsKey);

        foreach ($tags as $tag) {
            $this->updateTagIndex($tag, $key, false);
        }

        if ($tags !== []) {
            $this->pool->deleteItem($itemTagsKey);
        }
    }

    private function updateTagIndex(string $tag, string $key, bool $add): bool
    {
        $tagIndexKey = $this->tagIndexKey($tag);
        $keys = $this->loadList($tagIndexKey);

        if ($add) {
            if (!in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        } else {
            $keys = array_values(array_filter($keys, static fn (string $existing): bool => $existing !== $key));
        }

        if ($keys === []) {
            return $this->pool->deleteItem($tagIndexKey);
        }

        $indexItem = $this->pool->getItem($tagIndexKey);
        $indexItem->set($keys);

        return $this->pool->save($indexItem);
    }

    /**
     * @return list<string>
     */
    private function loadList(string $key): array
    {
        $item = $this->pool->getItem($key);

        if (!$item->isHit()) {
            return [];
        }

        $value = $item->get();

        if (!is_array($value)) {
            return [];
        }

        $list = [];

        foreach ($value as $entry) {
            if (is_string($entry)) {
                $list[] = $entry;
            }
        }

        return $list;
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
