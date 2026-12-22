<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/SpyBatchStore.php';
require_once __DIR__ . '/Fixtures/LegacySpyStore.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Cache\CacheItemPool;
use Renesans\Cache\SimpleCache;
use Renesans\Cache\Store\CacheEntry;
use Renesans\Cache\Store\FileStore;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\Tests\Fixtures\LegacySpyStore;
use Renesans\Cache\Tests\Fixtures\SpyBatchStore;

final class BatchStoreTest extends TestCase
{
    #[Test]
    public function itGetsItemsAndDeletesExpiredInSingleBatchCalls(): void
    {
        $store = new SpyBatchStore();
        $store->entries['one'] = new CacheEntry('value', null);
        $store->entries['expired'] = new CacheEntry('old', microtime(true) - 1);
        $pool = new CacheItemPool($store);

        $items = [...$pool->getItems(['one', 'missing', 'expired'])];

        self::assertSame(['one', 'missing', 'expired'], array_keys($items));
        self::assertTrue($items['one']->isHit());
        self::assertSame('value', $items['one']->get());
        self::assertFalse($items['missing']->isHit());
        self::assertFalse($items['expired']->isHit());
        self::assertSame([['one', 'missing', 'expired']], $store->getManyCalls);
        self::assertSame([], $store->getCalls);
        self::assertSame([['expired']], $store->deleteManyCalls);
        self::assertSame([], $store->deleteCalls);
        self::assertArrayNotHasKey('expired', $store->entries);
    }

    #[Test]
    public function itDeletesItemsInSingleBatchCallAndReportsSuccess(): void
    {
        $store = new SpyBatchStore();
        $store->entries['a'] = new CacheEntry('a', null);
        $store->entries['b'] = new CacheEntry('b', null);
        $pool = new CacheItemPool($store);

        self::assertFalse($pool->deleteItems(['a', 'missing', 'b']));
        self::assertSame([['a', 'missing', 'b']], $store->deleteManyCalls);
        self::assertSame([], $store->deleteCalls);
        self::assertArrayNotHasKey('a', $store->entries);
        self::assertArrayNotHasKey('b', $store->entries);

        self::assertTrue($pool->deleteItems([]));
        self::assertCount(1, $store->deleteManyCalls);

        $store->deleteManyResult = false;
        self::assertFalse($pool->deleteItems(['a']));
        self::assertCount(2, $store->deleteManyCalls);
    }

    #[Test]
    public function itCommitsDeferredItemsInBatchesWithTtlAndDeletions(): void
    {
        $store = new SpyBatchStore();
        $pool = new CacheItemPool($store, 'ns');
        $expiresAt = microtime(true) + 60;

        $first = $pool->getItem('first');
        $first->set('one')->expiresAt(new \DateTimeImmutable('@' . (int) $expiresAt));
        $second = $pool->getItem('second');
        $second->set('two');
        $expired = $pool->getItem('expired');
        $expired->set('old')->expiresAfter(-1);
        $store->entries['ns:expired'] = new CacheEntry('old', null);

        self::assertTrue($pool->saveDeferred($first));
        self::assertTrue($pool->saveDeferred($second));
        self::assertTrue($pool->saveDeferred($expired));
        self::assertSame([], $store->setCalls);
        self::assertSame([], $store->deleteCalls);
        self::assertSame([], $store->deleteManyCalls);

        self::assertTrue($pool->commit());

        self::assertSame([], $store->setCalls);
        self::assertSame([], $store->deleteCalls);
        self::assertCount(1, $store->setManyCalls);
        self::assertSame([['ns:expired']], $store->deleteManyCalls);
        self::assertSame(['ns:first', 'ns:second'], array_keys($store->setManyCalls[0]));
        self::assertSame('one', $store->setManyCalls[0]['ns:first']->value);
        self::assertNotNull($store->setManyCalls[0]['ns:first']->expiresAt);
        self::assertSame('two', $store->setManyCalls[0]['ns:second']->value);
        self::assertNull($store->setManyCalls[0]['ns:second']->expiresAt);
        self::assertArrayNotHasKey('ns:expired', $store->entries);

        self::assertTrue($pool->commit());
        self::assertCount(1, $store->setManyCalls);
    }

    #[Test]
    public function itFallsBackToLegacyStoreMethodsForStoresWithoutBatchInterface(): void
    {
        $store = new LegacySpyStore();
        $store->entries['one'] = new CacheEntry('1', null);
        $pool = new CacheItemPool($store);

        $items = [...$pool->getItems(['one', 'two'])];
        self::assertTrue($items['one']->isHit());
        self::assertSame('1', $items['one']->get());
        self::assertFalse($items['two']->isHit());
        self::assertSame(['one', 'two'], $store->getCalls);

        $item = $pool->getItem('three');
        $item->set('3');
        self::assertTrue($pool->saveDeferred($item));
        self::assertTrue($pool->commit());
        self::assertContains('three', $store->setCalls);

        self::assertTrue($pool->deleteItems(['one', 'three']));
        self::assertSame(['one', 'three'], $store->deleteCalls);
    }

    #[Test]
    public function itUsesBatchOperationsInSimpleCache(): void
    {
        $store = new SpyBatchStore();
        $store->entries['a'] = new CacheEntry(1, null);
        $store->entries['null'] = new CacheEntry(null, null);
        $store->entries['expired'] = new CacheEntry(2, microtime(true) - 1);
        $cache = new SimpleCache($store, 'ns');

        $store->entries['ns:a'] = $store->entries['a'];
        $store->entries['ns:null'] = $store->entries['null'];
        $store->entries['ns:expired'] = $store->entries['expired'];
        unset($store->entries['a'], $store->entries['null'], $store->entries['expired']);

        $values = $cache->getMultiple(['a', 'missing', 'expired', 'null'], 'default');

        self::assertSame(['a' => 1, 'missing' => 'default', 'expired' => 'default', 'null' => null], $values);
        self::assertSame([['ns:a', 'ns:missing', 'ns:expired', 'ns:null']], $store->getManyCalls);
        $deleteCallsAfterExpiry = $store->deleteManyCalls;
        self::assertSame([['ns:expired']], $deleteCallsAfterExpiry);
        self::assertSame([], $store->getCalls);
        self::assertSame([], $store->deleteCalls);

        self::assertTrue($cache->setMultiple(['x' => 10, 'y' => 20], 10));
        self::assertSame([], $store->setCalls);
        self::assertCount(1, $store->setManyCalls);
        self::assertSame(['ns:x', 'ns:y'], array_keys($store->setManyCalls[0]));
        self::assertNotNull($store->setManyCalls[0]['ns:x']->expiresAt);
        self::assertSame(10, $store->setManyCalls[0]['ns:x']->value);

        self::assertFalse($cache->deleteMultiple(['x', 'missing', 'y']));
        $lastCall = $store->deleteManyCalls[count($store->deleteManyCalls) - 1] ?? null;
        self::assertIsArray($lastCall);
        self::assertSame(['ns:x', 'ns:missing', 'ns:y'], $lastCall);
        self::assertSame([], $store->deleteCalls);

        self::assertTrue($cache->setMultiple(['z' => 1], -1));
        $lastCall = $store->deleteManyCalls[count($store->deleteManyCalls) - 1];
        self::assertSame(['ns:z'], $lastCall);
    }

    #[Test]
    public function itSupportsBatchOperationsInMemoryAndFileStores(): void
    {
        $directory = $this->makeTempDirectory();
        $stores = [new MemoryStore(), new FileStore($directory)];

        foreach ($stores as $store) {
            $expiresAt = microtime(true) + 60;
            $store->setMany([
                'a' => new CacheEntry('one', $expiresAt),
                'b' => new CacheEntry('two', null),
                'past' => new CacheEntry('old', microtime(true) - 1),
            ]);

            self::assertSame('one', $store->getMany(['a', 'missing'])[ 'a']->value ?? null);
            self::assertArrayNotHasKey('missing', $store->getMany(['a', 'missing']));
            self::assertArrayNotHasKey('past', $store->getMany(['past']));
            self::assertNull($store->get('past'));
            self::assertTrue($store->deleteMany(['a', 'b']));
            self::assertFalse($store->deleteMany(['a', 'b']));
            self::assertSame([], $store->getMany(['a', 'b']));
        }
    }
}
