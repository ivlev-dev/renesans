<?php

declare(strict_types=1);

namespace Renesans\Cache\Store;

/**
 * Optional batch extension for stores. Kept separate from StoreInterface so
 * existing third-party stores remain compatible and automatically use the
 * sequential fallback adapter.
 */
interface BatchStoreInterface extends StoreInterface
{
    /**
     * @param list<string> $keys
     * @return array<string, CacheEntry> entries keyed by requested key; misses omitted
     */
    public function getMany(array $keys): array;

    /**
     * @param array<string, CacheEntry> $entries entries keyed by store key
     */
    public function setMany(array $entries): void;

    /**
     * @param list<string> $keys
     * @return bool true if every requested key existed and was deleted
     */
    public function deleteMany(array $keys): bool;
}
