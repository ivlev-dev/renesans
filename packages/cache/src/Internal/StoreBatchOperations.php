<?php

declare(strict_types=1);

namespace Renesans\Cache\Internal;

use Renesans\Cache\Store\BatchStoreInterface;
use Renesans\Cache\Store\CacheEntry;
use Renesans\Cache\Store\StoreInterface;

final class StoreBatchOperations
{
    public function __construct(
        private readonly StoreInterface $store,
    ) {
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

        if ($this->store instanceof BatchStoreInterface) {
            return $this->store->getMany($keys);
        }

        $entries = [];

        foreach ($keys as $key) {
            $entry = $this->store->get($key);

            if ($entry !== null) {
                $entries[$key] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param array<string, CacheEntry> $entries
     */
    public function setMany(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        if ($this->store instanceof BatchStoreInterface) {
            $this->store->setMany($entries);

            return;
        }

        foreach ($entries as $key => $entry) {
            $this->store->set($key, $entry->value, $entry->expiresAt);
        }
    }

    /**
     * @param list<string> $keys
     */
    public function deleteMany(array $keys): bool
    {
        if ($keys === []) {
            return true;
        }

        if ($this->store instanceof BatchStoreInterface) {
            return $this->store->deleteMany($keys);
        }

        $unique = [];

        foreach ($keys as $key) {
            $unique[$key] = true;
        }

        foreach (array_keys($unique) as $key) {
            $this->store->delete($key);
        }

        return true;
    }
}
