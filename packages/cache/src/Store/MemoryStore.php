<?php

declare(strict_types=1);

namespace Renesans\Cache\Store;

use Renesans\Cache\Internal\Synchronizer;

final class MemoryStore implements BatchStoreInterface, LockingStoreInterface
{
    /** @var array<string, CacheEntry> */
    private array $entries = [];

    public function get(string $key): ?CacheEntry
    {
        $entry = $this->entries[$key] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry->expiresAt !== null && $entry->expiresAt <= microtime(true)) {
            unset($this->entries[$key]);

            return null;
        }

        return $entry;
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheEntry>
     */
    public function getMany(array $keys): array
    {
        $now = microtime(true);
        $entries = [];

        foreach ($keys as $key) {
            $entry = $this->entries[$key] ?? null;

            if ($entry === null) {
                continue;
            }

            if ($entry->expiresAt !== null && $entry->expiresAt <= $now) {
                unset($this->entries[$key]);
                continue;
            }

            $entries[$key] = $entry;
        }

        return $entries;
    }

    public function set(string $key, mixed $value, ?float $expiresAt): void
    {
        if ($expiresAt !== null && $expiresAt <= microtime(true)) {
            unset($this->entries[$key]);

            return;
        }

        $this->entries[$key] = new CacheEntry($value, $expiresAt);
    }

    /**
     * @param array<string, CacheEntry> $entries
     */
    public function setMany(array $entries): void
    {
        $now = microtime(true);

        foreach ($entries as $key => $entry) {
            if ($entry->expiresAt !== null && $entry->expiresAt <= $now) {
                unset($this->entries[$key]);
                continue;
            }

            $this->entries[$key] = new CacheEntry($entry->value, $entry->expiresAt);
        }
    }

    public function delete(string $key): bool
    {
        if (($this->entries[$key] ?? null) === null) {
            return false;
        }

        unset($this->entries[$key]);

        return true;
    }

    /**
     * @param list<string> $keys
     */
    public function deleteMany(array $keys): bool
    {
        $unique = [];

        foreach ($keys as $key) {
            $unique[$key] = true;
        }

        foreach (array_keys($unique) as $key) {
            unset($this->entries[$key]);
        }

        return true;
    }

    public function clear(): bool
    {
        $this->entries = [];

        return true;
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    public function withLock(string $key, callable $callback): mixed
    {
        return Synchronizer::synchronized($this, $key, $callback);
    }
}
