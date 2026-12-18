<?php

declare(strict_types=1);

namespace Renesans\Cache\Store;

final class MemoryStore implements StoreInterface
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

    public function set(string $key, mixed $value, ?float $expiresAt): void
    {
        if ($expiresAt !== null && $expiresAt <= microtime(true)) {
            unset($this->entries[$key]);

            return;
        }

        $this->entries[$key] = new CacheEntry($value, $expiresAt);
    }

    public function delete(string $key): bool
    {
        if (($this->entries[$key] ?? null) === null) {
            return false;
        }

        unset($this->entries[$key]);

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
}
