<?php

declare(strict_types=1);

namespace Renesans\Session\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Session\InMemorySessionStore;

final class InMemorySessionStoreTest extends TestCase
{
    #[Test]
    public function itStoresReadsOverwritesAndDestroysSessions(): void
    {
        $store = new InMemorySessionStore($this->clock($now));
        $now = 1000;

        self::assertNull($store->read('first'));
        self::assertSame(0, $store->count());

        $store->write('first', ['user' => 1], 60);
        $store->write('second', ['user' => 2], 60);

        self::assertSame(['user' => 1], $store->read('first'));
        self::assertSame(['user' => 2], $store->read('second'));
        self::assertSame(2, $store->count());

        $store->write('first', ['user' => 3], 120);

        self::assertSame(['user' => 3], $store->read('first'));

        $store->destroy('first');

        self::assertNull($store->read('first'));
        self::assertSame(['user' => 2], $store->read('second'));
    }

    #[Test]
    public function itExpiresSessionsByTtl(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $store->write('id', ['value' => 'data'], 60);

        $now = 1059;

        self::assertSame(['value' => 'data'], $store->read('id'));

        $now = 1060;

        self::assertNull($store->read('id'));
        self::assertSame(0, $store->count());
    }

    #[Test]
    public function itTouchesSessionsWithoutRewritingData(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $store->write('id', ['user' => 1, 'lastActivityAt' => 1000], 60);

        $now = 1059;
        self::assertTrue($store->touch('id', 60, 1100));
        $firstRead = $store->read('id');
        self::assertSame(['user' => 1, 'lastActivityAt' => 1100], $firstRead);

        $now = 1118;
        $secondRead = $store->read('id');
        self::assertSame($firstRead, $secondRead);

        $now = 1119;
        self::assertNull($store->read('id'));
        self::assertFalse($store->touch('id', 60, 1200));
        self::assertFalse($store->touch('missing', 60, 1200));
    }

    #[Test]
    public function itCollectsExpiredAndOldSessions(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $store->write('short', ['a' => 1], 10);
        $store->write('long', ['a' => 2], 1000);

        $now = 1010;

        self::assertSame(1, $store->gc(500));
        self::assertNull($store->read('short'));
        self::assertSame(['a' => 2], $store->read('long'));
        self::assertSame(1, $store->gc(0));
        self::assertNull($store->read('long'));
    }

    #[Test]
    public function itWritesAndTouchesAtExplicitTimestampWithoutUsingClock(): void
    {
        $now = 1000;
        $clockCalls = 0;
        $clock = static function () use (&$now, &$clockCalls): int {
            $clockCalls++;

            return (int) $now;
        };
        $store = new InMemorySessionStore($clock);

        $store->writeAt('id', ['user' => 1, 'lastActivityAt' => 1000], 100, 1000);
        self::assertSame(0, $clockCalls);

        self::assertTrue($store->touchAt('id', 60, null, 1050));
        self::assertSame(0, $clockCalls);
        self::assertFalse($store->touchAt('missing', 60, null, 1050));
        self::assertSame(0, $clockCalls);

        $now = 1070;
        self::assertSame(['user' => 1, 'lastActivityAt' => 1050], $store->read('id'));
        self::assertSame(1, $clockCalls);

        $now = 1110;
        self::assertNull($store->read('id'));
    }

    #[Test]
    public function itDestroysAllSessionsForUser(): void
    {
        $now = 1000;
        $store = new InMemorySessionStore($this->clock($now));
        $store->write('s1', ['data' => ['auth.user_id' => 'u-1']], 60);
        $store->write('s2', ['data' => ['auth.user_id' => 'u-1']], 60);
        $store->write('s3', ['data' => ['auth.user_id' => 'u-2']], 60);
        $store->write('s4', ['data' => ['user' => 'u-1']], 60);
        $store->write('expired', ['data' => ['auth.user_id' => 'u-1']], 10);

        $now = 1010;
        self::assertSame(2, $store->destroyForUser('u-1'));
        self::assertNull($store->read('s1'));
        self::assertNull($store->read('s2'));
        self::assertSame(['data' => ['auth.user_id' => 'u-2']], $store->read('s3'));
        self::assertSame(['data' => ['user' => 'u-1']], $store->read('s4'));
        self::assertSame(1, $store->destroyForUser('u-1', 'user'));
        self::assertNull($store->read('s4'));
        self::assertSame(0, $store->destroyForUser('u-1'));
        self::assertSame(0, $store->destroyForUser(''));
    }

    #[Test]
    public function itClearsAllSessions(): void
    {
        $store = new InMemorySessionStore($this->clock($now));
        $now = 1000;
        $store->write('one', ['a' => 1], 60);
        $store->write('two', ['a' => 2], 60);

        $store->clear();

        self::assertSame(0, $store->count());
        self::assertNull($store->read('one'));
    }

    #[Test]
    public function itValidatesArguments(): void
    {
        $store = new InMemorySessionStore($this->clock($now));
        $now = 1000;

        try {
            $store->write('', [], 60);
            self::fail('Expected empty id exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $store->write('id', [], 0);
            self::fail('Expected ttl exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $store->gc(-1);
            self::fail('Expected gc exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    private function clock(mixed &$now): \Closure
    {
        return static function () use (&$now): int {
            return (int) $now;
        };
    }
}
