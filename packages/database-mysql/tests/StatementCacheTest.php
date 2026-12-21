<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Mysql\Internal\StatementCache;

final class StatementCacheTest extends TestCase
{
    #[Test]
    public function storesAndTouchesEntriesInLruOrder(): void
    {
        $cache = new StatementCache(2);

        self::assertNull($cache->put('a', 1));
        self::assertNull($cache->put('b', 2));
        self::assertSame(1, $cache->get('a'));
        self::assertNull($cache->get('missing'));
        self::assertSame(2, $cache->put('c', 3));
        self::assertNull($cache->get('b'));
        self::assertSame(1, $cache->get('a'));
        self::assertSame(3, $cache->get('c'));
        self::assertSame(2, $cache->count());
        self::assertSame([1, 3], $cache->values());
    }

    #[Test]
    public function removesEntriesConditionally(): void
    {
        $cache = new StatementCache(3);
        $cache->put('a', 1);
        $cache->put('b', 2);

        self::assertFalse($cache->removeIf('a', 999));
        self::assertTrue($cache->removeIf('a', 1));
        self::assertSame(2, $cache->remove('b'));
        self::assertNull($cache->remove('b'));
        self::assertSame(0, $cache->count());
    }

    #[Test]
    public function clearsEntriesAndReportsCapacity(): void
    {
        $cache = new StatementCache(4);

        self::assertSame(4, $cache->capacity());
        $cache->put('a', 10);
        $cache->clear();
        self::assertSame([], $cache->values());
    }

    #[Test]
    public function capacityZeroDisablesStorage(): void
    {
        $cache = new StatementCache(0);

        self::assertNull($cache->put('a', 1));
        self::assertNull($cache->get('a'));
        self::assertSame(0, $cache->count());
    }

    #[Test]
    public function rejectsNegativeCapacity(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new StatementCache(-1);
    }
}
