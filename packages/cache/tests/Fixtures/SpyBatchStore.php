<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests\Fixtures;

use Renesans\Cache\Store\BatchStoreInterface;
use Renesans\Cache\Store\CacheEntry;

final class SpyBatchStore implements BatchStoreInterface
{
    /** @var array<string, CacheEntry> */
    public array $entries = [];

    /** @var list<string> */
    public array $getCalls = [];

    /** @var list<list<string>> */
    public array $getManyCalls = [];

    /** @var list<array{key: string, value: mixed, expiresAt: ?float}> */
    public array $setCalls = [];

    /** @var list<array<string, CacheEntry>> */
    public array $setManyCalls = [];

    /** @var list<string> */
    public array $deleteCalls = [];

    /** @var list<list<string>> */
    public array $deleteManyCalls = [];

    public bool $deleteManyResult = true;

    public function get(string $key): ?CacheEntry
    {
        $this->getCalls[] = $key;

        return $this->entries[$key] ?? null;
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheEntry>
     */
    public function getMany(array $keys): array
    {
        $this->getManyCalls[] = $keys;
        $entries = [];

        foreach ($keys as $key) {
            if (isset($this->entries[$key])) {
                $entries[$key] = $this->entries[$key];
            }
        }

        return $entries;
    }

    public function set(string $key, mixed $value, ?float $expiresAt): void
    {
        $this->setCalls[] = ['key' => $key, 'value' => $value, 'expiresAt' => $expiresAt];
        $this->entries[$key] = new CacheEntry($value, $expiresAt);
    }

    /**
     * @param array<string, CacheEntry> $entries
     */
    public function setMany(array $entries): void
    {
        $this->setManyCalls[] = $entries;

        foreach ($entries as $key => $entry) {
            $this->entries[$key] = new CacheEntry($entry->value, $entry->expiresAt);
        }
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

    /**
     * @param list<string> $keys
     */
    public function deleteMany(array $keys): bool
    {
        $this->deleteManyCalls[] = $keys;

        if (!$this->deleteManyResult) {
            return false;
        }

        $allExisted = true;

        foreach ($keys as $key) {
            if (!isset($this->entries[$key])) {
                $allExisted = false;
                continue;
            }

            unset($this->entries[$key]);
        }

        return $allExisted;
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
