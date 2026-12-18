<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Exception\AggregateException;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Exception\TimeoutException;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\Loop;
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;
use function Renesans\Coroutine\timeout;

require_once __DIR__ . '/CoroutineTestCase.php';

final class FutureTest extends CoroutineTestCase
{
    #[Test]
    public function deferredResolveAndStateTransitions(): void
    {
        $deferred = new Deferred();
        $future = $deferred->getFuture();

        $this->assertTrue($future->isPending());
        $this->assertFalse($future->isSettled());
        $this->assertFalse($future->isFulfilled());
        $this->assertFalse($future->isRejected());
        $this->assertFalse($deferred->isSettled());

        $deferred->resolve(7);

        $this->assertTrue($deferred->isSettled());
        $this->assertTrue($future->isSettled());
        $this->assertTrue($future->isFulfilled());
        $this->assertFalse($future->isPending());
        $this->assertSame(7, await($future));

        $this->expectException(\LogicException::class);
        $deferred->resolve(8);
    }

    #[Test]
    public function settleImmediateListenersRunSynchronouslyBeforeQueuedHandlers(): void
    {
        $deferred = new Deferred();
        $future = $deferred->getFuture();
        $events = [];

        $future->getDeferred()->onSettleImmediate(
            static function (bool $fulfilled, mixed $payload) use (&$events): void {
                $events[] = 'immediate:' . ($fulfilled ? 'ok' : 'error') . ':' . (string) $payload;
            },
        );
        $future->getDeferred()->whenSettled(
            static function (bool $fulfilled, mixed $payload) use (&$events): void {
                $events[] = 'queued:' . (string) $payload;
            },
        );

        $deferred->resolve(5);

        $this->assertSame(['immediate:ok:5'], $events);

        $this->runLoop();

        $this->assertSame(['immediate:ok:5', 'queued:5'], $events);
    }

    #[Test]
    public function settleImmediateListenerOnSettledRejectedFutureRunsImmediately(): void
    {
        $deferred = new Deferred();
        $error = new \RuntimeException('failure');
        $deferred->reject($error);
        $received = null;

        $deferred->getFuture()->getDeferred()->onSettleImmediate(
            static function (bool $fulfilled, mixed $payload) use (&$received): void {
                $received = [$fulfilled, $payload];
            },
        );

        $this->assertSame([false, $error], $received);
    }

    #[Test]
    public function deferredRejectAndDoubleSettleThrows(): void
    {
        $deferred = new Deferred();
        $future = $deferred->getFuture();
        $error = new \RuntimeException('failure');
        $deferred->reject($error);

        $this->assertTrue($future->isRejected());
        $this->assertSame($error, $future->getDeferred()->getError());

        try {
            await($future);
            $this->fail('Expected rejection');
        } catch (\RuntimeException $caught) {
            $this->assertSame($error, $caught);
        }

        $this->expectException(\LogicException::class);
        $deferred->reject(new \RuntimeException('again'));
    }

    #[Test]
    public function thenRunsAsynchronouslyAndMapsResult(): void
    {
        $deferred = new Deferred();
        $called = false;
        $mapped = $deferred->getFuture()->then(static function (int $value) use (&$called): int {
            $called = true;
            return $value * 2;
        });

        $deferred->resolve(5);
        $this->assertFalse($called);

        $this->runLoop();

        $this->assertTrue($called);
        $this->assertSame(10, await($mapped));
    }

    #[Test]
    public function thenPropagatesRejectionWhenNoOnRejectedGiven(): void
    {
        $deferred = new Deferred();
        $error = new \RuntimeException('boom');
        $child = $deferred->getFuture()->then(static fn(int $value): int => $value + 1);
        $deferred->reject($error);
        $this->runLoop();

        $this->assertTrue($child->isRejected());
        $this->assertSame($error, $child->getDeferred()->getError());
    }

    #[Test]
    public function thenOnRejectedRecoversAndCatchMaps(): void
    {
        $deferred = new Deferred();
        $recovered = $deferred->getFuture()->then(
            static fn(int $value): int => $value,
            static fn(\Throwable $error): string => 'recovered:' . $error->getMessage(),
        );
        $deferred->reject(new \RuntimeException('bad'));
        $this->runLoop();
        $this->assertSame('recovered:bad', await($recovered));

        $other = new Deferred();
        $caught = $other->getFuture()->catch(static fn(\Throwable $error): string => $error->getMessage());
        $other->reject(new \RuntimeException('caught'));
        $this->runLoop();
        $this->assertSame('caught', await($caught));
    }

    #[Test]
    public function thenCallbackExceptionRejectsChildFuture(): void
    {
        $future = Future::all([]);
        $child = $future->then(static function (): never {
            throw new \RuntimeException('callback failed');
        });
        $this->runLoop();

        $this->assertTrue($child->isRejected());

        try {
            await($child);
            $this->fail('Expected rejection');
        } catch (\RuntimeException $error) {
            $this->assertSame('callback failed', $error->getMessage());
        }
    }

    #[Test]
    public function mapTransformsValueAndErrors(): void
    {
        $future = async(static fn(): int => 3);
        $mapped = $future->map(static fn(int $value): string => 'v' . $value);
        $this->runLoop();
        $this->assertSame('v3', await($mapped));

        $failing = async(static fn(): int => 1);
        $mappedError = $failing->map(static function (int $value): int {
            throw new \RuntimeException('map failed');
        });
        $this->runLoop();

        try {
            await($mappedError);
            $this->fail('Expected rejection');
        } catch (\RuntimeException $error) {
            $this->assertSame('map failed', $error->getMessage());
        }
    }

    #[Test]
    public function finallyPreservesFulfilledAndRejectedResults(): void
    {
        $calls = [];
        $fulfilled = new Deferred();
        $afterFulfilled = $fulfilled->getFuture()->finally(static function () use (&$calls): void {
            $calls[] = 'fulfilled';
        });
        $fulfilled->resolve(9);
        $this->runLoop();
        $this->assertSame(9, await($afterFulfilled));
        $this->assertSame(['fulfilled'], $calls);

        $rejected = new Deferred();
        $error = new \RuntimeException('keep');
        $afterRejected = $rejected->getFuture()->finally(static function () use (&$calls): void {
            $calls[] = 'rejected';
        });
        $rejected->reject($error);
        $this->runLoop();
        $this->assertTrue($afterRejected->isRejected());
        $this->assertSame($error, $afterRejected->getDeferred()->getError());
        $this->assertSame(['fulfilled', 'rejected'], $calls);
    }

    #[Test]
    public function finallyExceptionReplacesResult(): void
    {
        $deferred = new Deferred();
        $future = $deferred->getFuture()->finally(static function (): void {
            throw new \RuntimeException('finally failed');
        });
        $deferred->resolve(1);
        $this->runLoop();

        try {
            await($future);
            $this->fail('Expected rejection');
        } catch (\RuntimeException $error) {
            $this->assertSame('finally failed', $error->getMessage());
        }
    }

    #[Test]
    public function multipleAwaitersReceiveSameValue(): void
    {
        $deferred = new Deferred();
        $future = $deferred->getFuture();
        $results = [];

        async(static function () use ($future, &$results): void {
            $results[] = await($future);
        });
        async(static function () use ($future, &$results): void {
            $results[] = await($future);
        });

        $this->runLoop();
        $deferred->resolve(21);
        $this->runLoop();

        $this->assertSame([21, 21], $results);
        $this->assertLoopIdle();
    }

    #[Test]
    public function cancellingOneWaiterDoesNotBreakOthers(): void
    {
        $deferred = new Deferred();
        $future = $deferred->getFuture();
        $source = new CancellationSource();
        $otherResult = null;
        $cancelled = false;

        $first = async(static function () use ($future, $source): void {
            await($future, $source->getToken());
        });
        async(static function () use ($future, &$otherResult): void {
            $otherResult = await($future);
        });

        $this->runLoop();
        $source->cancel();
        $this->runLoop();

        $this->assertTrue($first->isRejected());

        try {
            await($first);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $cancelled = true;
        }

        $this->assertTrue($cancelled);
        $deferred->resolve('value');
        $this->runLoop();

        $this->assertSame('value', $otherResult);
        $this->assertLoopIdle();
    }

    #[Test]
    public function awaitSettledFutureDoesNotSuspend(): void
    {
        $deferred = new Deferred();
        $deferred->resolve(11);
        $marker = 0;
        $seen = 0;

        $stillRunning = false;
        $markerAtAwait = null;
        $future = async(static function () use ($deferred, &$marker, &$seen, &$markerAtAwait, &$stillRunning): int {
            Loop::queue(static function () use (&$marker): void {
                $marker = 1;
            });
            $seen = await($deferred->getFuture());
            $markerAtAwait = $marker;
            $stillRunning = Coroutine::getCurrent()?->isRunning() === true;

            return $seen;
        });

        $this->runLoop();

        $this->assertSame(11, await($future));
        $this->assertSame(11, $seen);
        $this->assertSame(0, $markerAtAwait);
        $this->assertTrue($stillRunning);
        $this->assertSame(1, $marker);
    }

    #[Test]
    public function awaitPendingFutureOutsideCoroutineThrowsLogicException(): void
    {
        $deferred = new Deferred();

        $this->expectException(\LogicException::class);
        await($deferred->getFuture());
    }

    #[Test]
    public function allPreservesOrderAndKeys(): void
    {
        $first = async(static function (): string {
            delay(0.01);
            return 'slow';
        });
        $second = async(static function (): string {
            delay(0);
            return 'fast';
        });
        $third = async(static function (): string {
            delay(0.005);
            return 'middle';
        });

        $all = Future::all(['a' => $first, 5 => $second, 'c' => $third]);
        $result = async(static fn(): array => await($all));
        $this->runLoop();

        $this->assertSame(['a' => 'slow', 5 => 'fast', 'c' => 'middle'], await($result));
        $this->assertLoopIdle();
    }

    #[Test]
    public function allEmptyResolvesImmediatelyWithEmptyArray(): void
    {
        $future = Future::all([]);

        $this->assertTrue($future->isFulfilled());
        $this->assertSame([], await($future));
    }

    #[Test]
    public function allRejectsWithFirstFailure(): void
    {
        $first = new Deferred();
        $second = new Deferred();
        $all = Future::all([$first->getFuture(), $second->getFuture()]);
        $error = new \RuntimeException('first failed');
        $second->resolve('ok');
        $first->reject($error);
        $this->runLoop();

        $this->assertTrue($all->isRejected());
        $this->assertSame($error, $all->getDeferred()->getError());
    }

    #[Test]
    public function raceReturnsFirstSettledFulfilledOrRejected(): void
    {
        $slow = async(static function (): string {
            delay(0.02);
            return 'slow';
        });
        $fast = async(static function (): string {
            delay(0.001);
            return 'fast';
        });
        $race = Future::race([$slow, $fast]);
        $winner = async(static fn(): mixed => await($race));
        $this->runLoop();
        $this->assertSame('fast', await($winner));

        $failing = new Deferred();
        $pending = new Deferred();
        $race2 = Future::race([$pending->getFuture(), $failing->getFuture()]);
        $error = new \RuntimeException('first reject');
        $failing->reject($error);
        $this->runLoop();
        $this->assertTrue($race2->isRejected());
        $this->assertSame($error, $race2->getDeferred()->getError());
    }

    #[Test]
    public function raceWithEmptyInputThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Future::race([]);
    }

    #[Test]
    public function anyReturnsFirstFulfilledEvenAfterRejections(): void
    {
        $rejected = new Deferred();
        $fulfilled = new Deferred();
        $any = Future::any(['r' => $rejected->getFuture(), 'f' => $fulfilled->getFuture()]);
        $rejected->reject(new \RuntimeException('skip'));
        $fulfilled->resolve('winner');
        $this->runLoop();

        $this->assertSame('winner', await($any));
    }

    #[Test]
    public function anyAllRejectedThrowsAggregateException(): void
    {
        $first = new Deferred();
        $second = new Deferred();
        $any = Future::any(['a' => $first->getFuture(), 'b' => $second->getFuture()]);
        $e1 = new \RuntimeException('one');
        $e2 = new \RuntimeException('two');
        $first->reject($e1);
        $second->reject($e2);
        $this->runLoop();

        try {
            await($any);
            $this->fail('Expected aggregate exception');
        } catch (AggregateException $aggregate) {
            $this->assertSame(['a' => $e1, 'b' => $e2], $aggregate->getExceptions());
        }
    }

    #[Test]
    public function anyWithEmptyInputThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Future::any([]);
    }

    #[Test]
    public function timeoutReturnsResultAndCancelsTimer(): void
    {
        $source = async(static function (): string {
            delay(0.005);
            return 'ok';
        });
        $future = timeout($source, 5);
        $result = async(static fn(): string => await($future));
        $this->runLoop(0.5);

        $this->assertSame('ok', await($result));
        $this->assertLoopIdle();
    }

    #[Test]
    public function timeoutPropagatesOriginalRejection(): void
    {
        $source = async(static function (): never {
            delay(0.005);
            throw new \RuntimeException('original');
        });
        $future = timeout($source, 5);
        $this->runLoop(0.5);

        try {
            await($future);
            $this->fail('Expected rejection');
        } catch (\RuntimeException $error) {
            $this->assertSame('original', $error->getMessage());
        }

        $this->assertLoopIdle();
    }

    #[Test]
    public function timeoutExpiresWithTimeoutException(): void
    {
        $deferred = new Deferred();
        $future = timeout($deferred->getFuture(), 0.01, 'too slow');
        $this->runLoop(0.5);

        try {
            await($future);
            $this->fail('Expected timeout');
        } catch (TimeoutException $error) {
            $this->assertSame('too slow', $error->getMessage());
        }

        $this->assertLoopIdle();
    }

    #[Test]
    public function timeoutNegativeThrowsInvalidArgumentException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        timeout(new Deferred()->getFuture(), -1);
    }

    #[Test]
    public function timeoutOnSettledFutureResolvesWithoutWaiting(): void
    {
        $deferred = new Deferred();
        $deferred->resolve('ready');
        $future = timeout($deferred->getFuture(), 5);
        $this->runLoop(0.5);

        $this->assertSame('ready', await($future));
        $this->assertLoopIdle();
    }
}
