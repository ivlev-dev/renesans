<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Timer;
use Time\Duration;

final class TimersTest extends TestCase
{
    #[Test]
    public function delayOrder(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->delay(0.03, static function () use (&$order): void {
            $order[] = 'third';
        });
        $loop->delay(0.01, static function () use (&$order): void {
            $order[] = 'first';
        });
        $loop->delay(0.02, static function () use (&$order): void {
            $order[] = 'second';
        });

        $loop->run();

        $this->assertSame(['first', 'second', 'third'], $order);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function delayCancel(): void
    {
        $loop = new EventLoop();
        $called = false;
        $timer = $loop->delay(0.01, static function () use (&$called): void {
            $called = true;
        });

        $this->assertTrue($timer->isActive());
        $timer->cancel();
        $this->assertFalse($timer->isActive());
        $this->assertTrue($loop->isIdle());

        $loop->run();

        $this->assertFalse($called);
    }

    #[Test]
    public function delayZeroFiresWithoutWaiting(): void
    {
        $loop = new EventLoop();
        $called = false;

        $timer = $loop->delay(0, static function () use (&$called): void {
            $called = true;
        });

        $this->assertTrue($loop->runOnce());
        $this->assertTrue($called);
        $this->assertFalse($timer->isActive());
    }

    #[Test]
    public function delayReceivesArguments(): void
    {
        $loop = new EventLoop();
        $received = [];

        $loop->delay(0, static function (string $a, int $b) use (&$received): void {
            $received = [$a, $b];
        }, 'value', 42);

        $loop->run();

        $this->assertSame(['value', 42], $received);
    }

    #[Test]
    public function delayAcceptsDurationAndFloat(): void
    {
        $loop = new EventLoop();
        $order = [];

        $loop->delay(Duration::fromMilliseconds(40), static function () use (&$order): void {
            $order[] = 'duration';
        });
        $loop->delay(0.0, static function () use (&$order): void {
            $order[] = 'float';
        });

        $loop->run();

        $this->assertSame(['float', 'duration'], $order);
    }

    #[Test]
    public function delayAcceptsIntegerSeconds(): void
    {
        $loop = new EventLoop();
        $called = false;

        $timer = $loop->delay(1, static function () use (&$called): void {
            $called = true;
        });

        $this->assertTrue($timer->isActive());
        $timer->cancel();
        $this->assertFalse($called);
    }

    #[Test]
    public function repeatFiresAndCancelsFromCallback(): void
    {
        $loop = new EventLoop();
        $count = 0;
        $tags = [];
        $timer = null;

        $timer = $loop->repeat(0.005, static function (string $tag) use (&$count, &$timer, &$tags): void {
            $count++;
            $tags[] = $tag;

            if ($count === 3) {
                $timer?->cancel();
            }
        }, 'tag');

        $loop->run();

        $this->assertSame(3, $count);
        $this->assertSame(['tag', 'tag', 'tag'], $tags);
        $this->assertFalse($timer->isActive());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function repeatReceivesArguments(): void
    {
        $loop = new EventLoop();
        $received = [];
        $timer = null;

        $timer = $loop->repeat(0.002, static function (int $a, string $b) use (&$received, &$timer): void {
            $received[] = [$a, $b];
            $timer?->cancel();
        }, 7, 'x');

        $loop->run();

        $this->assertSame([[7, 'x']], $received);
    }

    #[Test]
    public function cancelFromEarlierDueCallbackPreventsOneShotTimer(): void
    {
        $now = 0;
        $loop = new EventLoop(
            clock: static function () use (&$now): int {
                return $now;
            },
        );
        $order = [];
        $state = new class () {
            public ?Timer $victim = null;
        };

        $loop->delay(Duration::fromNanoseconds(1), static function () use (&$order, $state): void {
            $order[] = 'first';
            $state->victim?->cancel();
        });
        $state->victim = $loop->delay(Duration::fromNanoseconds(1), static function () use (&$order): void {
            $order[] = 'victim';
        });
        $loop->delay(Duration::fromNanoseconds(1), static function () use (&$order): void {
            $order[] = 'last';
        });

        $now = 10;
        $this->assertTrue($loop->runOnce());
        $this->assertSame(['first', 'last'], $order);
        $this->assertFalse($state->victim->isActive());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function cancelFromEarlierDueCallbackPreventsRepeatTimer(): void
    {
        $now = 0;
        $loop = new EventLoop(
            clock: static function () use (&$now): int {
                return $now;
            },
        );
        $order = [];
        $state = new class () {
            public ?Timer $repeat = null;
        };

        $loop->delay(Duration::fromNanoseconds(1), static function () use (&$order, $state): void {
            $order[] = 'cancel';
            $state->repeat?->cancel();
        });
        $state->repeat = $loop->repeat(Duration::fromNanoseconds(1), static function () use (&$order): void {
            $order[] = 'repeat';
        });

        $now = 10;
        $this->assertTrue($loop->runOnce());
        $this->assertSame(['cancel'], $order);
        $this->assertFalse($state->repeat->isActive());
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function repeatDueCallbackCancelsLaterDueOneShotTimer(): void
    {
        $now = 0;
        $loop = new EventLoop(
            clock: static function () use (&$now): int {
                return $now;
            },
        );
        $order = [];
        $state = new class () {
            public ?Timer $once = null;
        };
        $repeat = $loop->repeat(Duration::fromNanoseconds(1), static function () use (&$order, $state): void {
            $order[] = 'repeat';
            $state->once?->cancel();
        });
        $state->once = $loop->delay(Duration::fromNanoseconds(1), static function () use (&$order): void {
            $order[] = 'once';
        });

        $now = 10;
        $this->assertTrue($loop->runOnce());
        $this->assertSame(['repeat'], $order);
        $this->assertFalse($state->once->isActive());
        $this->assertTrue($repeat->isActive());

        $repeat->cancel();
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function delayRespectsInjectedClock(): void
    {
        $now = 0;
        $loop = new EventLoop(
            clock: static function () use (&$now): int {
                return $now;
            },
        );
        $called = false;
        $timer = $loop->delay(Duration::fromNanoseconds(10), static function () use (&$called): void {
            $called = true;
        });

        $this->assertFalse($loop->runOnce(Duration::fromNanoseconds(0)));
        $this->assertTrue($timer->isActive());
        $now = 10;
        $this->assertTrue($loop->runOnce());
        $this->assertTrue($called);
        $this->assertTrue($loop->isIdle());
    }

    #[Test]
    public function negativeIntDelayThrows(): void
    {
        $loop = new EventLoop();

        $this->expectException(\InvalidArgumentException::class);
        $loop->delay(-1, static function (): void {
        });
    }

    #[Test]
    public function negativeFloatDelayThrows(): void
    {
        $loop = new EventLoop();

        $this->expectException(\InvalidArgumentException::class);
        $loop->delay(-0.001, static function (): void {
        });
    }

    #[Test]
    public function negativeDurationDelayThrows(): void
    {
        $loop = new EventLoop();

        $this->expectException(\InvalidArgumentException::class);
        $loop->delay(Duration::fromNanoseconds(1)->negate(), static function (): void {
        });
    }

    #[Test]
    public function repeatRequiresPositiveInterval(): void
    {
        $loop = new EventLoop();
        $thrown = 0;

        foreach ([0, 0.0, Duration::fromNanoseconds(0)] as $interval) {
            try {
                $loop->repeat($interval, static function (): void {
                });
            } catch (\InvalidArgumentException) {
                $thrown++;
            }
        }

        $this->assertSame(3, $thrown);
    }

    #[Test]
    public function repeatRejectsNegativeInterval(): void
    {
        $loop = new EventLoop();
        $thrown = 0;

        foreach ([-1, -0.5, Duration::fromMilliseconds(1)->negate()] as $interval) {
            try {
                $loop->repeat($interval, static function (): void {
                });
            } catch (\InvalidArgumentException) {
                $thrown++;
            }
        }

        $this->assertSame(3, $thrown);
    }
}
