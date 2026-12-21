<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests\Fixtures;

use Renesans\Cache\Store\CacheEntry;
use Renesans\Cache\Store\StoreInterface;

final class LegacySpyStore implements StoreInterface
{
    /** @var array<string, CacheEntry> */
    public array $entries = [];

    /** @var list<string> */
    public array $getCalls = [];

    /** @var list<string> */
    public array $setCalls = [];

    /** @var list<string> */
    public array $deleteCalls = [];

    public function get(string $key): ?CacheEntry
    {
        $this->getCalls[] = $key;

        return $this->entries[$key] ?? null;
    }

    public function set(string $key, mixed $value, ?float $expiresAt): void
    {
        $this->setCalls[] = $key;
        $this->entries[$key] = new CacheEntry($value, $expiresAt);
    }

    public function delete(string $key): bool
    {
        $this->deleteCalls[] = $key;

        if (!isset($this->entries[$key])) {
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
        return isset($this->entries[$key]);
    }
}
