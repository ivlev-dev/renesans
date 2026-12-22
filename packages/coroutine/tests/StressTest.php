<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Channel;
use Renesans\Coroutine\Future;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/CoroutineTestCase.php';

final class StressTest extends CoroutineTestCase
{
    #[Test]
    public function tenThousandCoroutinesWithDelayZeroComplete(): void
    {
        /** @var list<Future<int>> $futures */
        $futures = [];
        $sum = 0;

        for ($i = 0; $i < 10_000; $i++) {
            $futures[] = async(static function () use ($i): int {
                delay(0);
                return self::intValue($i);
            });
        }

        $this->runLoop(5.0);

        foreach ($futures as $future) {
            $this->assertTrue($future->isFulfilled());
            $sum += await($future);
        }

        $this->assertSame(10_000 * 9_999 / 2, $sum);
        $this->assertLoopIdle();
    }

    #[Test]
    public function channelPingPongTenThousandMessages(): void
    {
        $requests = new Channel(1);
        $responses = new Channel(1);
        $count = 10_000;

        $echo = async(static function () use ($requests, $responses, $count): int {
            $handled = 0;

            for ($i = 0; $i < $count; $i++) {
                $value = $requests->receive();
                $responses->send($value);
                $handled++;
            }

            return $handled;
        });

        $client = async(static function () use ($requests, $responses, $count): int {
            $matched = 0;

            for ($i = 0; $i < $count; $i++) {
                $requests->send($i);
                if ($responses->receive() === $i) {
                    $matched++;
                }
            }

            return $matched;
        });

        $this->runLoop(5.0);

        $this->assertSame($count, await($echo));
        $this->assertSame($count, await($client));
        $this->assertLoopIdle();
    }

    #[Test]
    public function mixedTimersAndCoroutinesComplete(): void
    {
        $futures = [];
        $completed = 0;

        for ($i = 0; $i < 500; $i++) {
            $futures[] = async(static function () use ($i, &$completed): int {
                if ($i % 3 === 0) {
                    delay(0);
                } elseif ($i % 3 === 1) {
                    delay(0.001);
                } else {
                    delay(0.002);
                }

                $completed++;

                return $i;
            });
        }

        $coordinator = async(static function () use ($futures): array {
            return await(Future::all($futures));
        });

        $this->runLoop(2.0);

        $results = await($coordinator);
        $this->assertSame(500, $completed);
        $this->assertCount(500, $results);
        $this->assertSame(499, $results[499]);
        $this->assertLoopIdle();
    }

    #[Test]
    public function cancellingManyTimersLeavesLoopIdle(): void
    {
        $sources = [];
        $futures = [];

        for ($i = 0; $i < 1_000; $i++) {
            $source = new CancellationSource();
            $sources[] = $source;
            $futures[] = async(static function () use ($source): void {
                delay(10, $source->getToken());
            });
        }

        $this->loop->runOnce(\Time\Duration::fromNanoseconds(0));
        $this->assertFalse($this->loop->isIdle());

        foreach ($sources as $source) {
            $source->cancel();
        }

        $this->runLoop(1.0);

        foreach ($futures as $future) {
            $this->assertTrue($future->isRejected());
        }

        $this->assertLoopIdle();
    }

    private static function intValue(int $value): int
    {
        return $value;
    }
}
