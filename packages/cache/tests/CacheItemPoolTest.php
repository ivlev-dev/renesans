<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/ForeignCacheItem.php';

use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use Psr\Cache\CacheItemInterface;
use Renesans\Cache\CacheItem;
use Renesans\Cache\CacheItemPool;
use Renesans\Cache\Exception\InvalidArgumentException;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\Tests\Fixtures\ForeignCacheItem;

final class CacheItemPoolTest extends TestCase
{
    #[Test]
    public function itValidatesKeys(): void
    {
        $pool = new CacheItemPool(new MemoryStore());
        $invalidKeys = ['', 'has space', 'a:b', 'a/b', 'a\\b', 'a@b', 'a{b}', 'a(b)', 'a}b', 'a)b', "a\nb", [], 123, null];

        foreach ($invalidKeys as $key) {
            foreach (['getItem', 'hasItem', 'deleteItem'] as $method) {
                try {
                    (new \ReflectionMethod($pool, $method))->invoke($pool, $key);
                    self::fail(sprintf('Expected InvalidArgumentException for %s with invalid key', $method));
                } catch (InvalidArgumentException) {
                    self::addToAssertionCount(1);
                }
            }
        }

        try {
            $pool->getItems(['valid', 'invalid:key']);
            self::fail('Expected InvalidArgumentException for invalid key in getItems');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $pool->deleteItems(['valid', 'invalid key']);
            self::fail('Expected InvalidArgumentException for invalid key in deleteItems');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itGetsMissesAndHits(): void
    {
        $store = new MemoryStore();
        $pool = new CacheItemPool($store);
        $miss = $pool->getItem('missing');

        self::assertInstanceOf(CacheItem::class, $miss);
        self::assertSame('missing', $miss->getKey());
        self::assertFalse($miss->isHit());
        self::assertNull($miss->get());
        self::assertFalse($pool->hasItem('missing'));

        $item = $pool->getItem('key');
        $item->set('value');
        self::assertTrue($pool->save($item));
        self::assertTrue($pool->hasItem('key'));

        $hit = $pool->getItem('key');
        self::assertInstanceOf(CacheItem::class, $hit);
        self::assertTrue($hit->isHit());
        self::assertSame('value', $hit->get());
        self::assertSame('value', $hit->getRawValue());
        self::assertSame('key', $hit->getKey());
    }

    #[Test]
    public function itSavesVariousValues(): void
    {
        $pool = new CacheItemPool(new MemoryStore());
        $object = new \stdClass();
        $object->name = 'cache';
        $date = new DateTimeImmutable('2026-12-16 10:00:00');

        $values = [
            'null' => null,
            'array' => ['a' => [1, 2]],
            'object' => $object,
            'date' => $date,
            'bool' => false,
            'int' => 0,
        ];

        foreach ($values as $key => $value) {
            $item = $pool->getItem($key);
            $item->set($value);
            self::assertTrue($pool->save($item));
            self::assertTrue($pool->hasItem($key));

            $hit = $pool->getItem($key);
            self::assertTrue($hit->isHit());
            self::assertEquals($value, $hit->get());
        }
    }

    #[Test]
    public function itReturnsItemsForGetItems(): void
    {
        $pool = new CacheItemPool(new MemoryStore());
        $item = $pool->getItem('one');
        $item->set('value');
        $pool->save($item);
        $items = $pool->getItems(['one', 'two']);

        self::assertIsArray($items);
        self::assertSame(['one', 'two'], array_keys($items));
        self::assertInstanceOf(CacheItemInterface::class, $items['one']);
        self::assertTrue($items['one']->isHit());
        self::assertSame('value', $items['one']->get());
        self::assertFalse($items['two']->isHit());
        self::assertNull($items['two']->get());
    }

    #[Test]
    public function itDeletesItemsAndClearsStore(): void
    {
        $pool = new CacheItemPool(new MemoryStore());

        foreach (['one', 'two', 'three'] as $key) {
            $item = $pool->getItem($key);
            $item->set($key);
            $pool->save($item);
        }

        self::assertTrue($pool->deleteItem('one'));
        self::assertFalse($pool->deleteItem('missing'));
        self::assertFalse($pool->hasItem('one'));
        self::assertFalse($pool->deleteItems(['two', 'missing']));
        self::assertFalse($pool->hasItem('two'));
        self::assertTrue($pool->hasItem('three'));
        self::assertTrue($pool->deleteItems(['three']));
        self::assertFalse($pool->hasItem('three'));

        $item = $pool->getItem('key');
        $item->set('value');
        $pool->save($item);
        self::assertTrue($pool->clear());
        self::assertFalse($pool->hasItem('key'));
    }

    #[Test]
    public function itHandlesExpirationOnSaveAndRead(): void
    {
        $store = new MemoryStore();
        $pool = new CacheItemPool($store);
        $item = $pool->getItem('key');
        $item->set('value');
        $pool->save($item);

        $expired = $pool->getItem('key');
        $expired->set('new')->expiresAfter(-1);
        self::assertTrue($pool->save($expired));
        self::assertFalse($pool->hasItem('key'));
        self::assertFalse($pool->getItem('key')->isHit());

        $expiredAt = $pool->getItem('key');
        $expiredAt->set('new')->expiresAt(new DateTimeImmutable('-1 second'));
        self::assertTrue($pool->save($expiredAt));
        self::assertFalse($pool->hasItem('key'));

        $zero = $pool->getItem('key');
        $zero->set('new')->expiresAfter(0);
        self::assertTrue($pool->save($zero));
        self::assertFalse($pool->hasItem('key'));

        $future = $pool->getItem('future');
        $future->set('value')->expiresAfter(60);
        self::assertTrue($pool->save($future));
        $hit = $pool->getItem('future');
        self::assertInstanceOf(CacheItem::class, $hit);
        self::assertTrue($hit->isHit());
        self::assertNotNull($hit->getExpiresAt());
        self::assertGreaterThan(microtime(true), $hit->getExpiresAt());

        $interval = $pool->getItem('interval');
        $interval->set('value')->expiresAfter(new DateInterval('PT60S'));
        self::assertTrue($pool->save($interval));
        self::assertTrue($pool->getItem('interval')->isHit());

        $cleared = $pool->getItem('interval');
        self::assertInstanceOf(CacheItem::class, $cleared);
        $cleared->expiresAt(null);
        self::assertTrue($pool->save($cleared));
        self::assertNull($cleared->getExpiresAt());
    }

    #[Test]
    public function itDeletesExpiredEntryOnReadWhenStoreReturnsIt(): void
    {
        $store = new class () implements \Renesans\Cache\Store\StoreInterface {
            private ?\Renesans\Cache\Store\CacheEntry $entry = null;

            public function get(string $key): ?\Renesans\Cache\Store\CacheEntry
            {
                return $this->entry;
            }

            public function set(string $key, mixed $value, ?float $expiresAt): void
            {
                $this->entry = new \Renesans\Cache\Store\CacheEntry($value, $expiresAt);
            }

            public function delete(string $key): bool
            {
                $this->entry = null;

                return true;
            }

            public function clear(): bool
            {
                $this->entry = null;

                return true;
            }

            public function has(string $key): bool
            {
                return $this->entry !== null;
            }
        };
        $store->set('key', 'value', microtime(true) - 1);
        $pool = new CacheItemPool($store);

        self::assertFalse($pool->hasItem('key'));
        self::assertFalse($pool->getItem('key')->isHit());
    }

    #[Test]
    public function itSavesDeferredItemsOnlyOnCommit(): void
    {
        $pool = new CacheItemPool(new MemoryStore());
        $first = $pool->getItem('first');
        $first->set('one');
        $second = $pool->getItem('second');
        $second->set('two');

        self::assertTrue($pool->saveDeferred($first));
        self::assertTrue($pool->saveDeferred($second));
        self::assertFalse($pool->hasItem('first'));
        self::assertFalse($pool->hasItem('second'));

        $first->set('one-updated');
        self::assertTrue($pool->commit());
        self::assertSame('one-updated', $pool->getItem('first')->get());
        self::assertSame('two', $pool->getItem('second')->get());

        self::assertTrue($pool->commit());

        $later = $pool->getItem('later');
        $later->set('value');
        self::assertTrue($pool->saveDeferred($later));
        self::assertTrue($pool->commit());
        self::assertSame('value', $pool->getItem('later')->get());
        self::assertSame('one-updated', $pool->getItem('first')->get());
    }

    #[Test]
    public function itOverridesDeferredItemWithSameKey(): void
    {
        $pool = new CacheItemPool(new MemoryStore());
        $old = $pool->getItem('key');
        $old->set('old');
        $new = $pool->getItem('key');
        $new->set('new');

        $pool->saveDeferred($old);
        $pool->saveDeferred($new);
        $pool->commit();

        self::assertSame('new', $pool->getItem('key')->get());
    }

    #[Test]
    public function itCommitsDeferredExpiredItemAsDeletion(): void
    {
        $pool = new CacheItemPool(new MemoryStore());
        $item = $pool->getItem('key');
        $item->set('value');
        $pool->save($item);

        $expired = $pool->getItem('key');
        $expired->set('new')->expiresAfter(-1);
        self::assertTrue($pool->saveDeferred($expired));
        self::assertTrue($pool->hasItem('key'));
        self::assertTrue($pool->commit());
        self::assertFalse($pool->hasItem('key'));
    }

    #[Test]
    public function itRejectsForeignItemsAndInvalidItemKeys(): void
    {
        $pool = new CacheItemPool(new MemoryStore());
        $foreign = new ForeignCacheItem();

        foreach (['save', 'saveDeferred'] as $method) {
            try {
                (new \ReflectionMethod($pool, $method))->invoke($pool, $foreign);
                self::fail(sprintf('Expected InvalidArgumentException for foreign item in %s', $method));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            try {
                (new \ReflectionMethod($pool, $method))->invoke($pool, new \stdClass());
                self::fail(sprintf('Expected InvalidArgumentException for non-item in %s', $method));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            try {
                (new \ReflectionMethod($pool, $method))->invoke($pool, new CacheItem('invalid key'));
                self::fail(sprintf('Expected InvalidArgumentException for invalid item key in %s', $method));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itIsolatesNamespaces(): void
    {
        $store = new MemoryStore();
        $poolA = new CacheItemPool($store, 'a');
        $poolB = new CacheItemPool($store, 'b');

        $itemA = $poolA->getItem('key');
        $itemA->set('a');
        $poolA->save($itemA);

        $itemB = $poolB->getItem('key');
        $itemB->set('b');
        $poolB->save($itemB);

        self::assertSame('a', $poolA->getItem('key')->get());
        self::assertSame('b', $poolB->getItem('key')->get());
        self::assertTrue($poolA->deleteItem('key'));
        self::assertFalse($poolA->hasItem('key'));
        self::assertTrue($poolB->hasItem('key'));
    }

    #[Test]
    public function itClearsDeferredQueueOnClear(): void
    {
        $pool = new CacheItemPool(new MemoryStore());
        $item = $pool->getItem('key');
        $item->set('value');
        $pool->saveDeferred($item);

        self::assertTrue($pool->clear());
        self::assertTrue($pool->commit());
        self::assertFalse($pool->hasItem('key'));
    }
}
