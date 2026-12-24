<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/YieldingCacheItemPool.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Cache\CacheItemPool;
use Renesans\Cache\Exception\InvalidArgumentException;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\TagAwareCacheItemPool;
use Renesans\Cache\Tests\Fixtures\YieldingCacheItemPool;
use Renesans\Coroutine\Future;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class TagAwareCacheItemPoolTest extends TestCase
{
    #[Test]
    public function itInvalidatesItemsByTagWithoutTouchingOtherEntries(): void
    {
        $pool = new TagAwareCacheItemPool(new CacheItemPool(new MemoryStore()));
        $a = $pool->getItem('a');
        $a->set('one');
        $b = $pool->getItem('b');
        $b->set('two');
        $c = $pool->getItem('c');
        $c->set('three');

        self::assertTrue($pool->saveWithTags($a, ['users', 'list']));
        self::assertTrue($pool->saveWithTags($b, ['users']));
        self::assertTrue($pool->saveWithTags($c, ['other']));

        self::assertTrue($pool->invalidateTag('users'));
        self::assertFalse($pool->hasItem('a'));
        self::assertFalse($pool->hasItem('b'));
        self::assertTrue($pool->hasItem('c'));
        self::assertSame('three', $pool->getItem('c')->get());
        self::assertFalse($pool->getItem('a')->isHit());

        // Saving a new item under an already invalidated tag still indexes it.
        $d = $pool->getItem('d');
        $d->set('four');
        self::assertTrue($pool->saveWithTags($d, ['users']));
        self::assertTrue($pool->hasItem('d'));
        self::assertTrue($pool->invalidateTags(['users']));
        self::assertFalse($pool->hasItem('d'));

        $multi = $pool->getItem('multi');
        $multi->set('v1');
        self::assertTrue($pool->saveWithTags($multi, ['first', 'second']));
        self::assertTrue($pool->invalidateTag('first'));
        $resaved = $pool->getItem('multi');
        $resaved->set('v2');
        self::assertTrue($pool->saveWithTags($resaved, []));
        self::assertTrue($pool->invalidateTag('second'));
        self::assertSame('v2', $pool->getItem('multi')->get());
    }

    #[Test]
    public function itUpdatesTagMembershipOnResaveAndDelete(): void
    {
        $pool = new TagAwareCacheItemPool(new CacheItemPool(new MemoryStore()));
        $item = $pool->getItem('key');
        $item->set('first');
        self::assertTrue($pool->saveWithTags($item, ['one']));

        $updated = $pool->getItem('key');
        $updated->set('second');
        self::assertTrue($pool->saveWithTags($updated, ['two']));

        self::assertTrue($pool->invalidateTag('one'));
        self::assertTrue($pool->hasItem('key'));
        self::assertSame('second', $pool->getItem('key')->get());

        // Plain save removes old tag links.
        $plain = $pool->getItem('key');
        $plain->set('third');
        self::assertTrue($pool->save($plain));
        self::assertTrue($pool->invalidateTag('two'));
        self::assertTrue($pool->hasItem('key'));

        $tagged = $pool->getItem('tagged');
        $tagged->set('value');
        self::assertTrue($pool->saveWithTags($tagged, ['remove-me']));
        self::assertTrue($pool->deleteItem('tagged'));
        self::assertFalse($pool->hasItem('tagged'));

        $batch = $pool->getItem('batch');
        $batch->set('value');
        self::assertTrue($pool->saveWithTags($batch, ['remove-me']));
        self::assertTrue($pool->deleteItems(['batch']));
        self::assertFalse($pool->hasItem('batch'));
        self::assertTrue($pool->invalidateTag('remove-me'));
    }

    #[Test]
    public function itValidatesTagsPrefixAndDelegatesPsrMethods(): void
    {
        $inner = new CacheItemPool(new MemoryStore());
        $pool = new TagAwareCacheItemPool($inner);

        $item = $pool->getItem('deferred');
        $item->set('value');
        self::assertTrue($pool->saveDeferred($item));
        self::assertTrue($pool->commit());
        $items = [...$pool->getItems(['deferred'])];
        self::assertSame('value', $items['deferred']->get());

        self::assertTrue($pool->invalidateTags([]));

        foreach ([[123], ['']] as $invalidTags) {
            try {
                $pool->invalidateTags($invalidTags);
                self::fail('Expected InvalidArgumentException for invalid tags');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            $pool->invalidateTag('');
            self::fail('Expected InvalidArgumentException for empty tag');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $validItem = $pool->getItem('valid');
        $validItem->set('value');

        foreach ([[''], [123]] as $invalidTags) {
            try {
                $pool->saveWithTags($validItem, $invalidTags);
                self::fail('Expected InvalidArgumentException for invalid tags');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $untagged = $pool->getItem('untagged');
        $untagged->set('value');
        self::assertTrue($pool->saveWithTags($untagged, []));
        self::assertSame('value', $pool->getItem('untagged')->get());

        try {
            new TagAwareCacheItemPool($inner, 'bad prefix');
            self::fail('Expected InvalidArgumentException for invalid index prefix');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        self::assertTrue($pool->clear());
        self::assertFalse($pool->hasItem('deferred'));
    }

    #[Test]
    public function itKeepsConcurrentTagIndexUpdatesWithoutLosingKeys(): void
    {
        $pool = new TagAwareCacheItemPool(new YieldingCacheItemPool(0.01));
        $first = $pool->getItem('first');
        $first->set('one');
        $second = $pool->getItem('second');
        $second->set('two');

        $this->runCoroutine(static function () use ($pool, $first, $second): void {
            $futures = [
                async(static fn (): bool => $pool->saveWithTags($first, ['shared'])),
                async(static fn (): bool => $pool->saveWithTags($second, ['shared', 'extra'])),
            ];

            $results = Future::all($futures)->await();

            self::assertSame([true, true], array_values($results));
            self::assertTrue($pool->invalidateTag('shared'));
            self::assertFalse($pool->hasItem('first'));
            self::assertFalse($pool->hasItem('second'));
            self::assertTrue($pool->invalidateTag('extra'));
        });
    }

    #[Test]
    public function itDoesNotLeaveLiveItemsWhenInvalidationRacesWithSave(): void
    {
        $pool = new TagAwareCacheItemPool(new YieldingCacheItemPool(0.02));
        $item = $pool->getItem('racing');
        $item->set('value');

        $this->runCoroutine(static function () use ($pool, $item): void {
            $save = async(static fn (): bool => $pool->saveWithTags($item, ['racing-tag']));
            delay(0.005);
            $invalidate = async(static fn (): bool => $pool->invalidateTag('racing-tag'));

            Future::all([$save, $invalidate])->await();

            self::assertFalse($pool->hasItem('racing'));
            self::assertFalse($pool->getItem('racing')->isHit());
        });
    }
}
