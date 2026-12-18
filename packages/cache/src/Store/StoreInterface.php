<?php

declare(strict_types=1);

namespace Renesans\Cache\Store;

interface StoreInterface
{
    public function get(string $key): ?CacheEntry;

    public function set(string $key, mixed $value, ?float $expiresAt): void;

    public function delete(string $key): bool;

    public function clear(): bool;

    public function has(string $key): bool;
}
