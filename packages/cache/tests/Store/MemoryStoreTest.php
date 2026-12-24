<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests\Store;

require_once __DIR__ . '/../TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Cache\Store\CacheEntry;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\Tests\TestCase;
use Renesans\Coroutine\Future;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class MemoryStoreTest extends TestCase
{
    #[Test]
    public function itStoresGetsDeletesAndClearsEntries(): void
    {
        $store = new MemoryStore();

        self::assertNull($store->get('missing'));
        self::assertFalse($store->has('missing'));
        self::assertFalse($store->delete('missing'));

        $store->set('key', ['a' => 1], null);
        $entry = $store->get('key');

        self::assertInstanceOf(CacheEntry::class, $entry);
        self::assertSame(['a' => 1], $entry->value);
        self::assertNull($entry->expiresAt);
        self::assertTrue($store->has('key'));
        self::assertTrue($store->delete('key'));
        self::assertFalse($store->has('key'));

        $store->set('first', 'one', null);
        $store->set('second', 'two', null);
        self::assertTrue($store->clear());
        self::assertNull($store->get('first'));
        self::assertNull($store->get('second'));
    }

    #[Test]
    public function itStoresNullValues(): void
    {
        $store = new MemoryStore();
        $store->set('null', null, null);

        $entry = $store->get('null');

        self::assertInstanceOf(CacheEntry::class, $entry);
        self::assertNull($entry->value);
        self::assertTrue($store->has('null'));
    }

    #[Test]
    public function itExpiresEntriesLazilyAndRemovesThem(): void
    {
        $store = new MemoryStore();
        $expiresAt = microtime(true) + 0.01;
        $store->set('expiring', 'value', $expiresAt);

        self::assertInstanceOf(CacheEntry::class, $store->get('expiring'));
        usleep(20_000);

        self::assertNull($store->get('expiring'));
        self::assertFalse($store->has('expiring'));
        self::assertFalse($store->delete('expiring'));

        $store->set('past', 'value', microtime(true) - 1);
        self::assertNull($store->get('past'));
        self::assertFalse($store->has('past'));
    }

    #[Test]
    public function itKeepsEntriesWithoutTtl(): void
    {
        $store = new MemoryStore();
        $store->set('forever', 'value', null);

        $entry = $store->get('forever');

        self::assertInstanceOf(CacheEntry::class, $entry);
        self::assertSame('value', $entry->value);
        self::assertNull($entry->expiresAt);
    }

    #[Test]
    public function itSupportsArbitraryKeys(): void
    {
        $store = new MemoryStore();
        $key = "../../etc/passwd\0 key with spaces:{}()/\\@";
        $store->set($key, 'value', null);

        $entry = $store->get($key);

        self::assertInstanceOf(CacheEntry::class, $entry);
        self::assertSame('value', $entry->value);
        self::assertTrue($store->delete($key));
    }

    #[Test]
    public function itSynchronizesLockedSectionsAcrossCoroutines(): void
    {
        $store = new MemoryStore();
        $counter = 0;

        $this->runCoroutine(static function () use ($store, &$counter): void {
            $futures = [];

            for ($index = 0; $index < 4; $index++) {
                $futures[] = async(static function () use ($store, &$counter): void {
                    $store->withLock('counter', static function () use (&$counter): void {
                        $current = $counter;
                        delay(0.01);
                        $counter = $current + 1;
                    });
                });
            }

            Future::all($futures)->await();
        });

        self::assertSame(4, $counter);
    }
}
