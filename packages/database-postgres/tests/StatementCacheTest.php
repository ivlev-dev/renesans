<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Postgres\Internal\StatementCache;

final class StatementCacheTest extends TestCase
{
    #[Test]
    public function storesAndTouchesEntriesInLruOrder(): void
    {
        $cache = new StatementCache(2);

        self::assertNull($cache->put('a', 'stmt_a'));
        self::assertNull($cache->put('b', 'stmt_b'));
        self::assertSame('stmt_a', $cache->get('a'));
        self::assertNull($cache->get('missing'));
        self::assertSame('stmt_b', $cache->put('c', 'stmt_c'));
        self::assertNull($cache->get('b'));
        self::assertSame('stmt_a', $cache->get('a'));
        self::assertSame('stmt_c', $cache->get('c'));
        self::assertSame(2, $cache->count());
        self::assertSame(['stmt_a', 'stmt_c'], $cache->values());
    }

    #[Test]
    public function removesAndClearsEntries(): void
    {
        $cache = new StatementCache(3);
        $cache->put('a', 'stmt_a');
        $cache->put('b', 'stmt_b');

        self::assertSame('stmt_a', $cache->remove('a'));
        self::assertNull($cache->remove('a'));
        self::assertSame(['stmt_b'], $cache->values());

        $cache->clear();
        self::assertSame(0, $cache->count());
        self::assertSame([], $cache->values());
    }

    #[Test]
    public function capacityZeroDisablesStorage(): void
    {
        $cache = new StatementCache(0);

        self::assertSame(0, $cache->capacity());
        self::assertNull($cache->put('a', 'stmt_a'));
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
