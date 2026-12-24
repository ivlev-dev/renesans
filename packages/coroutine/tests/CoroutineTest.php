<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\EventLoop\Loop;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;
use function Renesans\Coroutine\go;
use function Renesans\Coroutine\sleep;

require_once __DIR__ . '/CoroutineTestCase.php';

final class CoroutineTest extends CoroutineTestCase
{
    #[Test]
    public function asyncReturnsResultAndAwaitReturnsIt(): void
    {
        $future = async(static fn (): int => 42);
        $this->runLoop();

        $this->assertSame(42, await($future));
        $this->assertTrue($future->isFulfilled());
        $this->assertLoopIdle();
    }

    #[Test]
    public function asyncExceptionIsPropagatedToAwait(): void
    {
        $future = async(static function (): never {
            delay(0);
            throw new \RuntimeException('boom');
        });
        $this->runLoop();

        $this->assertTrue($future->isRejected());

        try {
            await($future);
        } catch (\RuntimeException $error) {
            $this->assertSame('boom', $error->getMessage());
        }
    }

    #[Test]
    public function goForwardsUnhandledExceptionToLoopErrorHandler(): void
    {
        $handled = [];
        $executed = false;
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$handled): void {
            $handled[] = $error->getMessage();
        });

        go(static function () use (&$executed): void {
            $executed = true;
        });
        go(static function (): never {
            throw new \RuntimeException('go boom');
        });

        $this->runLoop();

        $this->assertTrue($executed);
        $this->assertSame(['go boom'], $handled);
        $this->assertLoopIdle();
    }

    #[Test]
    public function goWithoutErrorHandlerPropagatesThroughLoop(): void
    {
        go(static function (): never {
            throw new \RuntimeException('unhandled');
        });

        try {
            Loop::run();
            $this->fail('Expected exception');
        } catch (\RuntimeException $error) {
            $this->assertSame('unhandled', $error->getMessage());
        }
    }

    #[Test]
    public function abandonedAsyncRejectionIsForwardedToLoopErrorHandler(): void
    {
        $handled = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$handled): void {
            $handled[] = $error->getMessage();
        });

        async(static function (): never {
            delay(0);
            throw new \RuntimeException('async boom');
        });

        $this->runLoop();

        $this->assertSame(['async boom'], $handled);
        $this->assertLoopIdle();
    }

    #[Test]
    public function abandonedAsyncRejectionWithoutErrorHandlerPropagatesThroughLoop(): void
    {
        async(static function (): never {
            throw new \RuntimeException('async unhandled');
        });

        try {
            Loop::run();
            $this->fail('Expected exception');
        } catch (\RuntimeException $error) {
            $this->assertSame('async unhandled', $error->getMessage());
        }
    }

    #[Test]
    public function awaitedOrCaughtAsyncRejectionIsNotReportedToLoop(): void
    {
        $handled = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$handled): void {
            $handled[] = $error->getMessage();
        });

        $awaited = async(static function (): void {
            throw new \RuntimeException('awaited boom');
        });
        $caught = async(static function (): never {
            throw new \RuntimeException('caught boom');
        })->catch(static fn (\Throwable $error): string => $error->getMessage());

        $this->runLoop();

        try {
            await($awaited);
        } catch (\RuntimeException $error) {
            $this->assertSame('awaited boom', $error->getMessage());
        }

        $this->assertSame('caught boom', await($caught));
        unset($awaited, $caught);
        $this->runLoop();

        $this->assertSame([], $handled);
        $this->assertLoopIdle();
    }

    #[Test]
    public function abandonedCancelledAsyncRejectionIsNotForwardedToLoop(): void
    {
        $handled = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$handled): void {
            $handled[] = $error->getMessage();
        });

        $source = new CancellationSource();
        async(static function () use ($source): void {
            delay(5, $source->getToken());
        });
        async(static function () use ($source): void {
            delay(0.001);
            $source->cancel();
        });

        $this->runLoop(0.5);

        $this->assertSame([], $handled);
        $this->assertLoopIdle();
    }

    #[Test]
    public function nestedAsyncAwaitWorks(): void
    {
        $first = async(static function (): int {
            delay(0.005);
            return 10;
        });
        $second = async(static function () use ($first): int {
            return await($first) + 5;
        });
        $third = async(static function () use ($second): int {
            return await($second) * 2;
        });

        $this->runLoop();

        $this->assertSame(30, await($third));
        $this->assertLoopIdle();
    }

    #[Test]
    public function delayAndSleepPreserveTimerOrdering(): void
    {
        $events = [];

        async(static function () use (&$events): void {
            $events[] = 'long-start';
            delay(0.01);
            $events[] = 'long-after-delay';
            sleep(0.005);
            $events[] = 'long-after-sleep';
        });

        async(static function () use (&$events): void {
            $events[] = 'short-start';
            delay(0.001);
            $events[] = 'short-done';
        });

        $this->runLoop();

        $this->assertSame(
            ['long-start', 'short-start', 'short-done', 'long-after-delay', 'long-after-sleep'],
            $events,
        );
        $this->assertLoopIdle();
    }

    #[Test]
    public function delayZeroYieldsThroughMicrotasks(): void
    {
        $events = [];

        async(static function () use (&$events): void {
            $events[] = 'a1';
            delay(0);
            $events[] = 'a2';
        });

        async(static function () use (&$events): void {
            $events[] = 'b1';
            delay(0);
            $events[] = 'b2';
        });

        $this->runLoop();

        $this->assertSame(['a1', 'b1', 'a2', 'b2'], $events);
        $this->assertLoopIdle();
    }

    #[Test]
    public function delayOutsideCoroutineThrowsLogicException(): void
    {
        $this->expectException(\LogicException::class);
        delay(0);
    }

    #[Test]
    public function cancelledYieldZeroDelayRejectsWithCancellation(): void
    {
        $coroutine = Coroutine::createOnImmediate($this->loop, static function (): void {
            delay(0);
        });

        $this->assertTrue($coroutine->isSuspended());
        $coroutine->cancel();
        $this->runLoop();
        $this->assertTrue($coroutine->isTerminated());

        try {
            await($coroutine->getFuture());
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLoopIdle();
    }

    #[Test]
    public function delayNegativeInsideCoroutineThrowsInvalidArgumentException(): void
    {
        $future = async(static function (): void {
            delay(-1);
        });

        $this->runLoop();

        try {
            await($future);
            $this->fail('Expected exception');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function sleepNegativeThrowsInvalidArgumentException(): void
    {
        $future = async(static function (): void {
            sleep(-0.5);
        });

        $this->runLoop();

        try {
            await($future);
            $this->fail('Expected exception');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function coroutineLifecycleAndIdentity(): void
    {
        $this->assertNull(Coroutine::getCurrent());
        $this->assertNull(Coroutine::getCurrentId());

        $seenId = null;
        $seenLoop = null;
        $seenCurrent = null;
        $coroutine = Coroutine::create(static function () use (&$seenId, &$seenLoop, &$seenCurrent): string {
            $seenId = Coroutine::getCurrentId();
            $seenLoop = Coroutine::getCurrent()?->getLoop();
            $seenCurrent = Coroutine::getCurrent();
            delay(0);

            return 'done';
        });

        $this->assertFalse($coroutine->isStarted());
        $this->assertFalse($coroutine->isRunning());
        $this->assertFalse($coroutine->isSuspended());
        $this->assertFalse($coroutine->isTerminated());
        $this->assertSame($this->loop, $coroutine->getLoop());
        $this->assertGreaterThan(0, $coroutine->getId());

        $this->runLoop();

        $this->assertTrue($coroutine->isStarted());
        $this->assertFalse($coroutine->isRunning());
        $this->assertFalse($coroutine->isSuspended());
        $this->assertTrue($coroutine->isTerminated());
        $this->assertSame($coroutine->getId(), $seenId);
        $this->assertSame($this->loop, $seenLoop);
        $this->assertSame($coroutine, $seenCurrent);
        $this->assertSame('done', await($coroutine->getFuture()));
    }

    #[Test]
    public function coroutineIsLazyUntilLoopRuns(): void
    {
        $state = new class () {
            public bool $ran = false;
        };
        $coroutine = Coroutine::create(static function () use ($state): void {
            $state->ran = true;
        });

        $this->assertFalse($state->ran);
        $this->assertFalse($coroutine->isStarted());

        $this->runLoop();

        $this->assertTrue($state->ran);
        $this->assertTrue($coroutine->isTerminated());
    }

    #[Test]
    public function cancelBeforeStartRejectsFutureWithoutRunning(): void
    {
        $ran = false;
        $coroutine = Coroutine::create(static function () use (&$ran): void {
            $ran = true;
        });

        $coroutine->cancel();
        $this->runLoop();

        $this->assertFalse($ran);
        $this->assertFalse($coroutine->isStarted());
        $this->assertTrue($coroutine->isTerminated());
        $this->assertTrue($coroutine->getFuture()->isRejected());
        $this->assertLoopIdle();

        try {
            await($coroutine->getFuture());
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function cancelDuringDelayCancelsTimerAndRejectsFuture(): void
    {
        $coroutine = Coroutine::create(static function (): string {
            delay(5);
            return 'never';
        });

        async(static function () use ($coroutine): void {
            delay(0.005);
            $coroutine->cancel();
        });

        $this->runLoop(0.5);

        $this->assertTrue($coroutine->isTerminated());
        $this->assertTrue($coroutine->getFuture()->isRejected());
        $this->assertLoopIdle();

        try {
            await($coroutine->getFuture());
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function cancelDuringAwaitDetachesWaiter(): void
    {
        $deferred = new Deferred();
        $coroutine = Coroutine::create(static function () use ($deferred): string {
            return await($deferred->getFuture());
        });

        async(static function () use ($coroutine): void {
            delay(0);
            $coroutine->cancel();
        });

        $this->runLoop(0.5);

        $this->assertTrue($coroutine->getFuture()->isRejected());

        try {
            await($coroutine->getFuture());
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }

        $deferred->resolve('late');
        $this->runLoop();
        $this->assertLoopIdle();
    }

    #[Test]
    public function cancelAfterTerminationIsNoOp(): void
    {
        $future = async(static fn (): string => 'value');
        $this->runLoop();

        $coroutine = Coroutine::create(static fn (): string => 'other');
        $this->runLoop();
        $coroutine->cancel();
        $this->runLoop();

        $this->assertSame('value', await($future));
        $this->assertTrue($coroutine->getFuture()->isFulfilled());
    }

    #[Test]
    public function selfCancelThrowsImmediately(): void
    {
        $coroutine = Coroutine::create(static function (): string {
            Coroutine::getCurrent()?->cancel();
            return 'never';
        });

        $this->runLoop();

        $this->assertTrue($coroutine->getFuture()->isRejected());

        try {
            await($coroutine->getFuture());
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function selfCancelCanBeCaught(): void
    {
        $future = async(static function (): string {
            try {
                Coroutine::getCurrent()?->cancel();
            } catch (OperationCancelledException) {
                return 'caught';
            }

            return 'never';
        });

        $this->runLoop();

        $this->assertSame('caught', await($future));
    }
}
