<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Session\InMemorySessionStore;
use Renesans\Testing\TestClock;

final class TestClockTest extends TestCase
{
    #[Test]
    public function itStartsAtCurrentTimeByDefaultAndSupportsFixedTimestamp(): void
    {
        $before = time();
        $clock = new TestClock();
        $after = time();

        self::assertGreaterThanOrEqual($before, $clock->now());
        self::assertLessThanOrEqual($after, $clock->now());
        self::assertSame($clock->now(), $clock());

        $fixed = new TestClock(1000);
        self::assertSame(1000, $fixed->now());
        self::assertSame(1000, $fixed());
    }

    #[Test]
    public function itSetsAdvancesAndRewindsTime(): void
    {
        $clock = new TestClock(1000);

        self::assertSame($clock, $clock->advance(50));
        self::assertSame(1050, $clock->now());
        self::assertSame($clock, $clock->rewind(50));
        self::assertSame(1000, $clock->now());
        self::assertSame($clock, $clock->set(2000));
        self::assertSame(2000, $clock->now());
    }

    #[Test]
    public function itRejectsInvalidTimeChanges(): void
    {
        $clock = new TestClock(100);

        foreach ([
            static fn () => new TestClock(-1),
            static fn () => $clock->set(-1),
            static fn () => $clock->advance(-1),
            static fn () => $clock->rewind(-1),
            static fn () => $clock->rewind(101),
        ] as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function closureUsesMutableClockState(): void
    {
        $clock = new TestClock(1000);
        $closure = $clock->toClosure();
        $store = new InMemorySessionStore($closure);

        $store->write('session', ['value' => 1], 10);
        self::assertSame(['value' => 1], $store->read('session'));

        $clock->advance(10);
        self::assertNull($store->read('session'));
    }
}
