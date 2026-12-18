<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;

final class StressTest extends TestCase
{
    #[Test]
    public function tenThousandTimersFire(): void
    {
        $loop = new EventLoop();
        $count = 0;
        $started = \hrtime(true);

        for ($i = 0; $i < 10_000; $i++) {
            $loop->delay(0, static function () use (&$count): void {
                $count++;
            });
        }

        $loop->run();
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        $this->assertSame(10_000, $count);
        $this->assertTrue($loop->isIdle());
        $this->assertLessThan(5.0, $elapsedSeconds);
    }

    #[Test]
    public function tenThousandDeferredCallbacksRunInOrder(): void
    {
        $loop = new EventLoop();
        $sum = 0;
        $first = null;
        $last = null;
        $started = \hrtime(true);

        for ($i = 0; $i < 10_000; $i++) {
            $loop->defer(static function () use (&$sum, &$first, &$last, $i): void {
                $sum += $i;

                if ($first === null) {
                    $first = $i;
                }

                $last = $i;
            });
        }

        $loop->run();
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        $this->assertSame(49_995_000, $sum);
        $this->assertSame(0, $first);
        $this->assertSame(9_999, $last);
        $this->assertTrue($loop->isIdle());
        $this->assertLessThan(5.0, $elapsedSeconds);
    }

    #[Test]
    public function tenThousandMicrotasksRunInOrder(): void
    {
        $loop = new EventLoop();
        $order = [];
        $started = \hrtime(true);

        for ($i = 0; $i < 10_000; $i++) {
            $loop->queue(static function () use (&$order, $i): void {
                $order[] = $i;
            });
        }

        $loop->run();
        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        $this->assertCount(10_000, $order);
        $this->assertSame(0, $order[0]);
        $this->assertSame(9_999, $order[9_999]);
        $this->assertTrue($loop->isIdle());
        $this->assertLessThan(5.0, $elapsedSeconds);
    }
}
