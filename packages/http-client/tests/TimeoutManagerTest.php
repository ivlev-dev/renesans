<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\Internal\TimeoutManager;
use Time\Duration;

final class TimeoutManagerTest extends TestCase
{
    private EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    #[Test]
    public function firesCallbacksInDeadlineOrder(): void
    {
        $manager = new TimeoutManager($this->loop);
        $events = [];
        $now = hrtime(true);
        $manager->add($now + 40_000_000, static function () use (&$events): void {
            $events[] = 'late';
        });
        $manager->add($now + 10_000_000, static function () use (&$events): void {
            $events[] = 'early';
        });
        $manager->add($now + 25_000_000, static function () use (&$events): void {
            $events[] = 'middle';
        });

        $deadline = hrtime(true) + 1_000_000_000;

        while (count($events) < 3 && hrtime(true) < $deadline) {
            $this->loop->runOnce(Duration::fromMilliseconds(20));
        }

        self::assertSame(['early', 'middle', 'late'], $events);
    }

    #[Test]
    public function removingLastTimeoutMakesLoopIdle(): void
    {
        $manager = new TimeoutManager($this->loop);
        $called = false;
        $id = $manager->add(hrtime(true) + 100_000_000, static function () use (&$called): void {
            $called = true;
        });
        self::assertFalse($this->loop->isIdle());

        $manager->remove($id);

        self::assertTrue($this->loop->isIdle());
        self::assertFalse($called);
    }

    #[Test]
    public function closeCancelsPendingTimeouts(): void
    {
        $manager = new TimeoutManager($this->loop);
        $called = false;
        $manager->add(hrtime(true) + 20_000_000, static function () use (&$called): void {
            $called = true;
        });
        $manager->close();

        self::assertTrue($this->loop->isIdle());
        $this->loop->runOnce(Duration::fromMilliseconds(30));
        self::assertFalse($called);
    }
}
