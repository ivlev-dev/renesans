<?php

declare(strict_types=1);

namespace Renesans\Cache;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Renesans\Cache\Exception\InvalidArgumentException;
use Renesans\Cache\Store\StoreInterface;

final class CacheItemPool implements CacheItemPoolInterface
{
    /** @var array<array-key, CacheItem> */
    private array $deferred = [];

    public function __construct(
        private readonly StoreInterface $store,
        private readonly string $namespace = '',
    ) {
    }

    public function getItem(mixed $key): CacheItemInterface
    {
        $validated = $this->validateKey($key);
        $storeKey = $this->storeKey($validated);
        $entry = $this->store->get($storeKey);

        if ($entry === null) {
            return new CacheItem($validated);
        }

        if ($entry->expiresAt !== null && $entry->expiresAt <= microtime(true)) {
            $this->store->delete($storeKey);

            return new CacheItem($validated);
        }

        return CacheItem::hit($validated, $entry->value, $entry->expiresAt);
    }

    /**
     * @return iterable<string, CacheItemInterface>
     */
    public function getItems(array $keys = []): iterable
    {
        $validated = [];

        foreach ($keys as $key) {
            $validated[] = $this->validateKey($key);
        }

        $items = [];

        foreach ($validated as $key) {
            $items[$key] = $this->getItem($key);
        }

        return $items;
    }

    public function hasItem(mixed $key): bool
    {
        $validated = $this->validateKey($key);
        $storeKey = $this->storeKey($validated);
        $entry = $this->store->get($storeKey);

        if ($entry === null) {
            return false;
        }

        if ($entry->expiresAt !== null && $entry->expiresAt <= microtime(true)) {
            $this->store->delete($storeKey);

            return false;
        }

        return true;
    }

    public function clear(): bool
    {
        $this->deferred = [];

        return $this->store->clear();
    }

    public function deleteItem(mixed $key): bool
    {
        $validated = $this->validateKey($key);

        return $this->store->delete($this->storeKey($validated));
    }

    public function deleteItems(array $keys): bool
    {
        $validated = [];

        foreach ($keys as $key) {
            $validated[] = $this->validateKey($key);
        }

        $success = true;

        foreach ($validated as $key) {
            if (!$this->store->delete($this->storeKey($key))) {
                $success = false;
            }
        }

        return $success;
    }

    public function save(mixed $item): bool
    {
        if (!$item instanceof CacheItem) {
            throw new InvalidArgumentException('Cache item must be an instance of ' . CacheItem::class);
        }

        $key = $this->validateKey($item->getKey());
        $storeKey = $this->storeKey($key);

        if ($item->isExpired()) {
            $this->store->delete($storeKey);

            return true;
        }

        $this->store->set($storeKey, $item->getRawValue(), $item->getExpiresAt());

        return true;
    }

    public function saveDeferred(mixed $item): bool
    {
        if (!$item instanceof CacheItem) {
            throw new InvalidArgumentException('Cache item must be an instance of ' . CacheItem::class);
        }

        $this->validateKey($item->getKey());
        $this->deferred[$item->getKey()] = $item;

        return true;
    }

    public function commit(): bool
    {
        $deferred = $this->deferred;
        $this->deferred = [];
        $success = true;

        foreach ($deferred as $item) {
            if (!$this->save($item)) {
                $success = false;
            }
        }

        return $success;
    }

    private function validateKey(mixed $key): string
    {
        if (!is_string($key) || $key === '') {
            throw new InvalidArgumentException('Cache key must be a non-empty string');
        }

        if (strspn($key, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.') !== strlen($key)) {
            throw new InvalidArgumentException(sprintf('Cache key "%s" contains reserved characters', $key));
        }

        return $key;
    }

    private function storeKey(string $key): string
    {
        return $this->namespace === '' ? $key : $this->namespace . ':' . $key;
    }
}
