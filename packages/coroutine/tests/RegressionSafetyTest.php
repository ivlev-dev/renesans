<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Exception\StreamClosedException;
use Renesans\Coroutine\Future;
use Renesans\Coroutine\Mutex;
use Renesans\Coroutine\TaskGroup;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\awaitReadable;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/CoroutineTestCase.php';

final class RegressionSafetyTest extends CoroutineTestCase
{
    /** @var list<resource> */
    private array $streams = [];

    protected function tearDown(): void
    {
        foreach ($this->streams as $stream) {
            if (\is_resource($stream)) {
                \fclose($stream);
            }
        }

        $this->streams = [];
        parent::tearDown();
    }

    /**
     * @return array{resource, resource}
     */
    private function pair(): array
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $this->streams[] = $pair[0];
        $this->streams[] = $pair[1];

        return [$pair[0], $pair[1]];
    }

    #[Test]
    public function caughtCancellationDuringYieldAllowsNextSuspend(): void
    {
        $completed = false;
        $coroutine = Coroutine::createOnImmediate($this->loop, static function () use (&$completed): void {
            try {
                Coroutine::yieldCurrent();
            } catch (OperationCancelledException) {
            }

            delay(0);
            $completed = true;
        });

        $coroutine->cancel();
        $this->runLoop();
        $this->assertTrue($coroutine->isTerminated());
        $this->assertTrue($completed);
        $this->assertLoopIdle();
    }

    #[Test]
    public function cancelingTaskGroupAwaiterCancelsChildren(): void
    {
        $group = new TaskGroup();
        $childCancelled = false;
        $group->spawn(static function () use (&$childCancelled): void {
            try {
                delay(5);
            } finally {
                $childCancelled = true;
            }
        });
        $waiter = Coroutine::create(static function () use ($group): array {
            return $group->await();
        });
        async(static function () use ($waiter): void {
            delay(0.005);
            $waiter->cancel();
        });
        $this->runLoop(0.5);

        $this->assertTrue($waiter->isTerminated());
        $this->assertTrue($childCancelled);
        $this->assertSame(0, $group->getPendingCount());
        $this->assertLoopIdle();

        $this->expectException(\LogicException::class);
        $group->spawn(static fn (): int => 1);
    }

    #[Test]
    public function cancelledMutexOwnerReleasesForNextWaiter(): void
    {
        $mutex = new Mutex();
        $owner = Coroutine::create(static function () use ($mutex): void {
            $mutex->lock();
            delay(5);
        });
        $next = async(static function () use ($mutex): string {
            $mutex->lock();
            $mutex->unlock();

            return 'acquired';
        });
        async(static function () use ($owner): void {
            delay(0.005);
            $owner->cancel();
        });
        $this->runLoop(0.5);

        $this->assertFalse($mutex->isLocked());
        $this->assertSame('acquired', await($next));
        $this->assertLoopIdle();
    }

    #[Test]
    public function tokenCancellationWithReasonIsNotReportedAsUnhandled(): void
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
            $source->cancel(new \DomainException('reason'));
        });
        $this->runLoop(0.5);

        $this->assertSame([], $handled);
        $this->assertLoopIdle();
    }

    #[Test]
    public function awaitReadableFailsWhenWatchedStreamIsClosed(): void
    {
        [, $server] = $this->pair();
        $future = async(static function () use ($server): void {
            awaitReadable($server);
        });
        async(static function () use ($server): void {
            delay(0.005);
            \fclose($server);
        });
        $this->runLoop(0.5);

        $this->assertTrue($future->isRejected());

        try {
            await($future);
            $this->fail('Expected StreamClosedException');
        } catch (StreamClosedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLoopIdle();
    }

    #[Test]
    public function immediateListenerFailureDoesNotBlockWaiters(): void
    {
        $handled = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$handled): void {
            $handled[] = $error->getMessage();
        });
        $deferred = new Deferred();
        $deferred->onSettleImmediate(static function (): void {
            throw new \RuntimeException('listener failed');
        });
        $future = async(static function () use ($deferred): string {
            return await($deferred->getFuture());
        });
        $this->runLoop();
        $deferred->resolve('ok');
        $this->runLoop();

        $this->assertSame('ok', await($future));
        $this->assertSame(['listener failed'], $handled);
        $this->assertLoopIdle();
    }

    #[Test]
    public function raceAndAllUnsubscribeLosingOrFailedHandlers(): void
    {
        $first = new Deferred();
        $second = new Deferred();
        $race = Future::race([$first->getFuture(), $second->getFuture()]);
        $first->resolve('winner');
        $this->runLoop(0.2);
        $this->assertSame('winner', await($race));

        $handlers = new \ReflectionProperty(Deferred::class, 'handlers');
        $this->assertSame([], $handlers->getValue($second));

        $first = new Deferred();
        $second = new Deferred();
        $all = Future::all([$first->getFuture(), $second->getFuture()]);
        $first->reject(new \RuntimeException('fail'));
        $this->runLoop(0.2);

        try {
            await($all);
            $this->fail('Expected failure');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([], $handlers->getValue($second));
        $this->assertLoopIdle();
    }

    #[Test]
    public function abandonedTaskGroupChildErrorIsReported(): void
    {
        $handled = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$handled): void {
            $handled[] = $error->getMessage();
        });
        $group = new TaskGroup();
        $group->spawn(static function (): never {
            throw new \RuntimeException('child failed');
        });
        $this->runLoop(0.2);
        unset($group);
        \gc_collect_cycles();
        $this->runLoop(0.2);

        $this->assertSame(['child failed'], $handled);
        $this->assertLoopIdle();
    }

    #[Test]
    public function combinatorRejectsNonFutureInputs(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $method = new \ReflectionMethod(Future::class, 'all');
        $method->invoke(null, ['not-a-future']);
    }
}
