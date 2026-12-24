<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\Internal\CallbackQueue;
use Renesans\EventLoop\Internal\DurationUtil;
use Renesans\EventLoop\Internal\PollFailurePolicy;
use Renesans\EventLoop\Internal\TimerQueue;
use Time\Duration;

final class InternalsTest extends TestCase
{
    #[Test]
    public function timerQueueOrdersAndCancels(): void
    {
        $queue = new TimerQueue();
        $fired = [];

        $late = $queue->schedule(0, 50, static function () use (&$fired): void {
            $fired[] = 'late';
        });
        $early = $queue->schedule(0, 10, static function () use (&$fired): void {
            $fired[] = 'early';
        });
        $sameEarly = $queue->schedule(0, 10, static function () use (&$fired): void {
            $fired[] = 'same-early';
        });

        $this->assertTrue($queue->cancel($early));
        $this->assertFalse($queue->cancel($early));
        $this->assertFalse($queue->isActive($early));
        $this->assertTrue($queue->isActive($sameEarly));
        $this->assertSame(2, $queue->count());
        $this->assertSame(10, $queue->nextExpiration());

        $due = $queue->drainDue(10);
        $this->assertCount(1, $due);
        $this->assertSame($sameEarly, $due[0]->id);
        $this->assertFalse($queue->isActive($sameEarly));
        $this->assertSame(50, $queue->nextExpiration());

        $due = $queue->drainDue(50);
        $this->assertCount(1, $due);
        $this->assertSame($late, $due[0]->id);
        $this->assertTrue($queue->isEmpty());
        $this->assertNull($queue->nextExpiration());
    }

    #[Test]
    public function timerQueuePeriodicReschedulesWithoutCatchUpBurst(): void
    {
        $queue = new TimerQueue();
        $calls = 0;

        $id = $queue->schedule(0, 0, static function () use (&$calls): void {
            $calls++;
        }, [], 100);

        $due = $queue->drainDue(0);
        $this->assertCount(1, $due);
        $this->assertSame($id, $due[0]->id);
        $this->assertSame(100, $queue->nextExpiration());
        $this->assertTrue($queue->isActive($id));

        $due = $queue->drainDue(250);
        $this->assertCount(1, $due);
        $this->assertSame(350, $queue->nextExpiration());

        $due = $queue->drainDue(350);
        $this->assertCount(1, $due);
        $this->assertSame(450, $queue->nextExpiration());

        $this->assertTrue($queue->cancel($id));
        $this->assertTrue($queue->isEmpty());
    }

    #[Test]
    public function timerQueueCompactsAfterManyCancellations(): void
    {
        $queue = new TimerQueue();
        $calls = 0;

        for ($i = 0; $i < 500; $i++) {
            $id = $queue->schedule(0, 1000 + $i, static function () use (&$calls): void {
                $calls++;
            });

            if ($i < 400) {
                $queue->cancel($id);
            }
        }

        $this->assertSame(100, $queue->count());
        $this->assertSame(1400, $queue->nextExpiration());

        $due = $queue->drainDue(2000);
        $this->assertCount(100, $due);

        foreach ($due as $entry) {
            $entry->callback->__invoke();
        }

        $this->assertSame(100, $calls);
        $this->assertTrue($queue->isEmpty());
    }

    #[Test]
    public function callbackQueueIsFifoAndCompacts(): void
    {
        $queue = new CallbackQueue();
        $this->assertTrue($queue->isEmpty());
        $this->assertSame(0, $queue->count());
        $this->assertNull($queue->shift());

        $order = [];

        for ($i = 0; $i < 2000; $i++) {
            $queue->push(static function () use (&$order, $i): void {
                $order[] = $i;
            });
        }

        $this->assertSame(2000, $queue->count());

        for ($i = 0; $i < 1500; $i++) {
            $callback = $queue->shift();
            $this->assertNotNull($callback);
            $callback();
        }

        $this->assertSame(500, $queue->count());

        $queue->push(static function () use (&$order): void {
            $order[] = 2000;
        });
        $this->assertSame(501, $queue->count());

        while (!$queue->isEmpty()) {
            $callback = $queue->shift();
            $this->assertNotNull($callback);
            $callback();
        }

        $this->assertCount(2001, $order);
        $this->assertSame(range(0, 2000), $order);
        $this->assertNull($queue->shift());

        $queue->push(static function (): void {
        });
        $queue->clear();
        $this->assertTrue($queue->isEmpty());
        $this->assertSame(0, $queue->count());
    }

    #[Test]
    public function timerQueueBatchDrainOrdersDueAndReschedulesPeriodic(): void
    {
        $queue = new TimerQueue();
        $seen = [];
        $early = $queue->schedule(0, 10, static function (string $tag) use (&$seen): void {
            $seen[] = $tag;
        }, ['early']);
        $periodic = $queue->schedule(0, 0, static function () use (&$seen): void {
            $seen[] = 'periodic';
        }, [], 20);
        $cancelled = $queue->schedule(0, 5, static function () use (&$seen): void {
            $seen[] = 'cancelled';
        });
        $queue->cancel($cancelled);

        [$callbacks, $args] = $queue->drainDueBatches(0);
        $this->assertCount(1, $callbacks);
        $this->assertSame([], $args[0]);
        $callbacks[0]();
        $this->assertSame(10, $queue->nextExpiration());
        $this->assertTrue($queue->isActive($periodic));
        $this->assertTrue($queue->isActive($early));

        [$callbacks, $args] = $queue->drainDueBatches(10);
        $this->assertCount(1, $callbacks);
        $this->assertSame(['early'], $args[0]);
        $callbacks[0](...$args[0]);
        $this->assertSame(20, $queue->nextExpiration());
        $this->assertFalse($queue->isActive($early));

        [$callbacks, $args] = $queue->drainDueBatches(20);
        $this->assertCount(1, $callbacks);
        $callbacks[0]();
        $this->assertSame(40, $queue->nextExpiration());
        $this->assertSame(['periodic', 'early', 'periodic'], $seen);

        $queue->cancel($periodic);
        $this->assertTrue($queue->isEmpty());
        $this->assertNull($queue->nextExpiration());
    }

    #[Test]
    public function timerQueueCompactionPreservesActiveOrderAndTieBreakers(): void
    {
        $queue = new TimerQueue();
        $fired = [];

        for ($i = 0; $i < 700; $i++) {
            $id = $queue->schedule(0, 5000 + $i, static function (int $value) use (&$fired): void {
                $fired[] = $value;
            }, [$i]);

            if ($i % 2 === 1) {
                $queue->cancel($id);
            }
        }

        $tieA = $queue->schedule(0, 10, static function () use (&$fired): void {
            $fired[] = 'tie-a';
        });
        $tieB = $queue->schedule(0, 10, static function () use (&$fired): void {
            $fired[] = 'tie-b';
        });

        $this->assertSame(352, $queue->count());
        $this->assertSame(10, $queue->nextExpiration());

        [$callbacks, $args] = $queue->drainDueBatches(10);
        $this->assertCount(2, $callbacks);

        foreach ($callbacks as $i => $callback) {
            $callback(...$args[$i]);
        }

        $this->assertSame(['tie-a', 'tie-b'], $fired);
        $this->assertFalse($queue->isActive($tieA));
        $this->assertFalse($queue->isActive($tieB));

        $queue->cancel($tieA);
        $this->assertSame(5000, $queue->nextExpiration());
    }

    #[Test]
    public function pollFailurePolicyGrowsExponentiallyAndCaps(): void
    {
        $policy = new PollFailurePolicy();
        $delays = [];

        for ($i = 0; $i < 10; $i++) {
            $delays[] = $policy->recordFailure();
        }

        $this->assertSame([
            1_000_000,
            2_000_000,
            4_000_000,
            8_000_000,
            16_000_000,
            32_000_000,
            64_000_000,
            100_000_000,
            100_000_000,
            100_000_000,
        ], $delays);
        $this->assertSame(10, $policy->totalFailures());
        $this->assertSame(10, $policy->consecutiveFailures());

        $policy->recordSuccess();
        $this->assertSame(0, $policy->consecutiveFailures());
        $this->assertSame(1_000_000, $policy->recordFailure());
        $this->assertSame(11, $policy->totalFailures());
        $this->assertSame(1, $policy->consecutiveFailures());

        $policy->recordBackoffSleep();
        $policy->recordBackoffSleep();
        $this->assertSame(2, $policy->backoffSleeps());
    }

    #[Test]
    public function durationUtilConvertsValues(): void
    {
        $this->assertSame(0, DurationUtil::toNanoseconds(0));
        $this->assertSame(2_000_000_000, DurationUtil::toNanoseconds(2));
        $this->assertSame(500_000_000, DurationUtil::toNanoseconds(0.5));
        $this->assertSame(1_500_000, DurationUtil::toNanoseconds(Duration::fromMicroseconds(1500)));
        $this->assertSame(0, DurationUtil::toNanoseconds(Duration::fromNanoseconds(10)->sub(Duration::fromNanoseconds(10))));

        $duration = DurationUtil::fromNanoseconds(-5);
        $this->assertSame(0, $duration->seconds);
        $this->assertSame(0, $duration->nanoseconds);
        $this->assertFalse($duration->negative);

        $duration = DurationUtil::fromNanoseconds(1_500_000_000);
        $this->assertSame(1, $duration->seconds);
        $this->assertSame(500_000_000, $duration->nanoseconds);
    }

    #[Test]
    public function durationUtilRejectsInvalidValues(): void
    {
        $thrown = 0;

        foreach ([-1, -0.1, Duration::fromNanoseconds(1)->negate()] as $value) {
            try {
                DurationUtil::toNanoseconds($value);
            } catch (\InvalidArgumentException) {
                $thrown++;
            }
        }

        try {
            DurationUtil::toNanoseconds(\NAN);
        } catch (\InvalidArgumentException) {
            $thrown++;
        }

        try {
            DurationUtil::toNanoseconds(\INF);
        } catch (\InvalidArgumentException) {
            $thrown++;
        }

        $this->assertSame(5, $thrown);
    }
}
