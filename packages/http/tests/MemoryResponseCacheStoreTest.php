<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Cache\CacheEntry;
use Renesans\Http\Cache\MemoryResponseCacheStore;

require_once __DIR__ . '/HttpTestCase.php';

final class MemoryResponseCacheStoreTest extends HttpTestCase
{
    /**
     * @param list<string> $varyNames
     * @param array<string, string> $varyValues
     */
    private function entry(
        string $baseKey,
        string $body,
        ?float $expiresAt = null,
        array $varyNames = [],
        array $varyValues = [],
    ): CacheEntry {
        return new CacheEntry(
            $baseKey,
            'GET',
            'http',
            'localhost',
            '/resource',
            '/resource',
            $varyNames,
            $varyValues,
            200,
            'OK',
            '1.1',
            ['Content-Type' => ['text/plain']],
            $body,
            microtime(true),
            $expiresAt ?? microtime(true) + 60,
        );
    }

    #[Test]
    public function itEvictsLeastRecentlyUsedEntryInConstantTimeOrder(): void
    {
        $store = new MemoryResponseCacheStore();
        $resolver = static fn (string $name): string => '';

        self::assertTrue($store->put($this->entry('GET http://localhost/a', 'a'), 2));
        self::assertTrue($store->put($this->entry('GET http://localhost/b', 'b'), 2));
        self::assertSame('a', $store->get('GET http://localhost/a', $resolver)?->body);

        // "a" was touched, so "b" is now the least recently used entry.
        self::assertTrue($store->put($this->entry('GET http://localhost/c', 'c'), 2));
        self::assertSame(1, $store->getEvictionCount());
        self::assertSame(2, $store->count());
        self::assertNull($store->get('GET http://localhost/b', $resolver));
        self::assertSame('a', $store->get('GET http://localhost/a', $resolver)?->body);
        self::assertSame('c', $store->get('GET http://localhost/c', $resolver)?->body);

        self::assertFalse($store->put($this->entry('GET http://localhost/d', 'd'), 0));
        self::assertSame(2, $store->count());
    }

    #[Test]
    public function itKeepsVaryRepresentationsAndReplacesMatchingVariant(): void
    {
        $store = new MemoryResponseCacheStore();
        $baseKey = 'GET http://localhost/vary';
        $gzip = $this->entry($baseKey, 'gzip-v1', null, ['accept-encoding'], ['accept-encoding' => 'gzip']);
        $br = $this->entry($baseKey, 'br-v1', null, ['accept-encoding'], ['accept-encoding' => 'br']);

        self::assertTrue($store->put($gzip, 2));
        self::assertTrue($store->put($br, 2));
        self::assertSame('gzip-v1', $store->get($baseKey, static fn (string $name): string => 'gzip')?->body);
        self::assertSame('br-v1', $store->get($baseKey, static fn (string $name): string => 'br')?->body);

        $replacement = $this->entry($baseKey, 'gzip-v2', null, ['accept-encoding'], ['accept-encoding' => 'gzip']);
        self::assertTrue($store->put($replacement, 2));
        self::assertSame(2, $store->count());
        self::assertSame(0, $store->getEvictionCount());
        self::assertSame('gzip-v2', $store->get($baseKey, static fn (string $name): string => 'gzip')?->body);
        self::assertSame('br-v1', $store->get($baseKey, static fn (string $name): string => 'br')?->body);
    }

    #[Test]
    public function itPurgesExpiredEntriesRemovesByPredicateAndClears(): void
    {
        $store = new MemoryResponseCacheStore();
        $resolver = static fn (string $name): string => '';

        self::assertTrue($store->put($this->entry('GET http://localhost/expired', 'expired', microtime(true) - 1), 10));
        self::assertTrue($store->put($this->entry('GET http://localhost/keep', 'keep'), 10));
        self::assertTrue($store->put($this->entry('GET http://localhost/remove', 'remove-me'), 10));

        self::assertNull($store->get('GET http://localhost/expired', $resolver));
        self::assertSame(1, $store->getExpiredCount());
        self::assertSame(2, $store->count());

        self::assertSame(1, $store->removeWhere(static fn (CacheEntry $entry): bool => str_starts_with($entry->body, 'remove')));
        self::assertSame(1, $store->count());
        self::assertSame('keep', $store->get('GET http://localhost/keep', $resolver)?->body);

        $store->clear();
        self::assertSame(0, $store->count());
        self::assertNull($store->get('GET http://localhost/keep', $resolver));
    }

    #[Test]
    public function itHandlesLargeNumberOfInsertionsWithoutQuadraticEviction(): void
    {
        $store = new MemoryResponseCacheStore();
        $maxEntries = 1000;
        $total = 3000;
        $resolver = static fn (string $name): string => '';
        $startedAt = hrtime(true);

        for ($index = 0; $index < $total; $index++) {
            $key = 'GET http://localhost/item-' . $index;
            self::assertTrue($store->put($this->entry($key, 'body-' . $index), $maxEntries));
        }

        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;

        self::assertSame($maxEntries, $store->count());
        self::assertSame($total - $maxEntries, $store->getEvictionCount());
        self::assertNull($store->get('GET http://localhost/item-0', $resolver));
        self::assertNotNull($store->get('GET http://localhost/item-' . ($total - 1), $resolver));
        self::assertLessThan(2.0, $elapsedSeconds);
    }
}
