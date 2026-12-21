<?php

declare(strict_types=1);

namespace Renesans\Http\Cache;

interface ResponseCacheStoreInterface
{
    /**
     * @param callable(string): string $requestValueResolver
     */
    public function get(string $baseKey, callable $requestValueResolver): ?CacheEntry;

    public function put(CacheEntry $entry, int $maxEntries): bool;

    public function clear(): void;

    /**
     * @param callable(CacheEntry): bool $predicate
     */
    public function removeWhere(callable $predicate): int;

    public function count(): int;

    public function getEvictionCount(): int;

    public function getExpiredCount(): int;
}
