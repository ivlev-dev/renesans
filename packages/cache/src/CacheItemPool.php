<?php

declare(strict_types=1);

namespace Renesans\Cache;

use DateInterval;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Renesans\Cache\Exception\InvalidArgumentException;
use Renesans\Cache\Internal\StoreBatchOperations;
use Renesans\Cache\Internal\Synchronizer;
use Renesans\Cache\Store\CacheEntry;
use Renesans\Cache\Store\LockingStoreInterface;
use Renesans\Cache\Store\StoreInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;

final class CacheItemPool implements CacheItemPoolInterface, LockingCacheItemPoolInterface
{
    /** @var array<array-key, CacheItem> */
    private array $deferred = [];

    /** @var array<string, Deferred<mixed>> */
    private array $inFlight = [];

    /** @var array<string, ?int> */
    private array $inFlightOwners = [];

    private readonly StoreBatchOperations $batch;

    public function __construct(
        private readonly StoreInterface $store,
        private readonly string $namespace = '',
    ) {
        $this->batch = new StoreBatchOperations($store);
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
        $storeKeys = [];

        foreach ($keys as $key) {
            $validatedKey = $this->validateKey($key);
            $validated[] = $validatedKey;
            $storeKeys[$this->storeKey($validatedKey)] = true;
        }

        $entries = $this->batch->getMany(array_keys($storeKeys));
        $now = microtime(true);
        $items = [];
        $expired = [];

        foreach ($validated as $key) {
            $storeKey = $this->storeKey($key);
            $entry = $entries[$storeKey] ?? null;

            if ($entry === null) {
                $items[$key] = new CacheItem($key);
                continue;
            }

            if ($entry->expiresAt !== null && $entry->expiresAt <= $now) {
                $expired[$storeKey] = true;
                $items[$key] = new CacheItem($key);
                continue;
            }

            $items[$key] = CacheItem::hit($key, $entry->value, $entry->expiresAt);
        }

        if ($expired !== []) {
            $this->batch->deleteMany(array_keys($expired));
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
        $this->store->delete($this->storeKey($validated));

        return true;
    }

    public function deleteItems(array $keys): bool
    {
        $storeKeys = [];

        foreach ($keys as $key) {
            $storeKeys[] = $this->storeKey($this->validateKey($key));
        }

        $unique = [];

        foreach ($storeKeys as $storeKey) {
            $unique[$storeKey] = true;
        }

        return $this->batch->deleteMany(array_keys($unique));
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
        $entries = [];
        $deletes = [];

        foreach ($deferred as $item) {
            $key = $this->validateKey($item->getKey());
            $storeKey = $this->storeKey($key);

            if ($item->isExpired()) {
                unset($entries[$storeKey]);
                $deletes[$storeKey] = true;
                continue;
            }

            unset($deletes[$storeKey]);
            $entries[$storeKey] = new CacheEntry($item->getRawValue(), $item->getExpiresAt());
        }

        if ($deletes !== []) {
            $this->batch->deleteMany(array_keys($deletes));
        }

        if ($entries !== []) {
            $this->batch->setMany($entries);
        }

        return true;
    }

    /**
     * Returns a cached value or computes and stores it with in-process
     * single-flight protection: concurrent coroutines requesting the same key
     * wait for the first computation instead of running the factory again.
     *
     * @template T
     * @param callable(): T $factory
     * @return T
     */
    public function getOrSet(string $key, callable $factory, int|DateInterval|null $ttl = null): mixed
    {
        $item = $this->getItem($key);

        if ($item->isHit()) {
            return $item->get();
        }

        $storeKey = $this->storeKey($this->validateKey($key));
        $currentCoroutineId = Coroutine::getCurrentId();
        $deferred = $this->inFlight[$storeKey] ?? null;

        if ($deferred !== null) {
            if (($this->inFlightOwners[$storeKey] ?? null) === $currentCoroutineId) {
                throw new \LogicException(sprintf('Recursive single-flight cache resolution for key "%s"', $key));
            }

            return $deferred->getFuture()->await();
        }

        $deferred = new Deferred();
        $this->inFlight[$storeKey] = $deferred;
        $this->inFlightOwners[$storeKey] = $currentCoroutineId;

        try {
            $value = $factory();
            $item->set($value);

            if ($ttl !== null) {
                $item->expiresAfter($ttl);
            }

            $this->save($item);
            $deferred->resolve($value);

            return $value;
        } catch (\Throwable $error) {
            $deferred->reject($error);

            throw $error;
        } finally {
            unset($this->inFlight[$storeKey], $this->inFlightOwners[$storeKey]);
        }
    }

    public function withLock(string $key, callable $callback): mixed
    {
        $storeKey = $this->storeKey($key);

        if ($this->store instanceof LockingStoreInterface) {
            return $this->store->withLock($storeKey, $callback);
        }

        return Synchronizer::synchronized($this->store, $storeKey, $callback);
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
