<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;

final class QueuesTest extends TestCase
{
    #[Test]
    public function queueIsFifoAndReceivesArguments(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->queue(static function () use (&$order): void {
            $order[] = 'first';
        });
        $loop->queue(static function (string $a, int $b) use (&$order): void {
            $order[] = $a . $b;
        }, 'second', 2);
        $loop->queue(static function () use (&$order): void {
            $order[] = 'third';
        });

        $this->assertTrue($loop->runOnce());

        $this->assertSame(['first', 'second2', 'third'], $order);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function deferRunsAtEndOfTick(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->queue(static function () use (&$order): void {
            $order[] = 'microtask';
        });
        $loop->delay(0, static function () use (&$order): void {
            $order[] = 'timer';
        });
        $loop->defer(static function () use (&$order): void {
            $order[] = 'deferred';
        });

        $this->assertTrue($loop->runOnce());

        $this->assertSame(['microtask', 'timer', 'deferred'], $order);
    }

    #[Test]
    public function deferredAddedFromDeferredRunsNextTick(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->defer(static function () use (&$order, $loop): void {
            $order[] = 'first';
            $loop->defer(static function () use (&$order): void {
                $order[] = 'nested';
            });
        });
        $loop->defer(static function () use (&$order): void {
            $order[] = 'second';
        });

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['first', 'second'], $order);
        $this->assertFalse($loop->isIdle());

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['first', 'second', 'nested'], $order);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function deferRunsInRunLoop(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->defer(static function () use (&$order, $loop): void {
            $order[] = 'defer-1';
            $loop->defer(static function () use (&$order): void {
                $order[] = 'defer-2';
            });
        });

        $loop->run();

        $this->assertSame(['defer-1', 'defer-2'], $order);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function microtaskLimitAllowsTimersToRun(): void
    {
        $loop = new EventLoop();
        $microtasks = 0;
        $timerFired = false;

        $enqueue = null;
        $enqueue = static function () use (&$enqueue, &$microtasks, $loop): void {
            $microtasks++;

            if ($microtasks < 5000) {
                $loop->queue($enqueue);
            }
        };

        $loop->queue($enqueue);
        $loop->delay(0, static function () use (&$timerFired, $loop): void {
            $timerFired = true;
            $loop->stop();
        });

        $loop->run();

        $this->assertTrue($timerFired);
        $this->assertGreaterThan(0, $microtasks);
        $this->assertLessThan(5000, $microtasks);
    }

    #[Test]
    public function queuedCallbackAddsQueueWork(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->queue(static function () use (&$order, $loop): void {
            $order[] = 'a';
            $loop->queue(static function () use (&$order): void {
                $order[] = 'b';
            });
        });

        $this->assertTrue($loop->runOnce());
        $this->assertSame(['a', 'b'], $order);
        $this->assertTrue($loop->isIdle());
    }

    private bool $arrayCallableInvoked = false;

    public function markArrayCallable(): void
    {
        $this->arrayCallableInvoked = true;
    }

    #[Test]
    public function queueAndDeferAcceptNonClosureCallables(): void
    {
        $loop = new EventLoop();
        $loop->queue([$this, 'markArrayCallable']);
        $loop->defer([$this, 'markArrayCallable']);

        $loop->run();

        $this->assertTrue($this->arrayCallableInvoked);
        $this->assertTrue($loop->isIdle());
    }
}
