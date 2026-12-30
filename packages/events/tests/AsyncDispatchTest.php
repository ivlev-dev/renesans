<?php

declare(strict_types=1);

namespace Renesans\Events\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Events\EventDispatcher;
use Renesans\Events\NamedEvent;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class AsyncDispatchTest extends TestCase
{
    private EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        $this->drainLoop();
        Loop::reset();
    }

    #[Test]
    public function dispatchAsyncAwaitsAsyncListenerFuturesInPriorityOrder(): void
    {
        $dispatcher = new EventDispatcher();
        $order = [];

        $dispatcher->listen('async.evt', static function () use (&$order): Future {
            return async(static function () use (&$order): void {
                $order[] = 'first-start';
                delay(0.01);
                $order[] = 'first-end';
            });
        }, 10);
        $dispatcher->listen('async.evt', static function () use (&$order): void {
            $order[] = 'second';
        }, 0);

        $event = new NamedEvent('async.evt');
        $result = $this->runInCoroutine(static function () use ($dispatcher, $event): object {
            return await($dispatcher->dispatchAsync($event));
        });

        self::assertSame($event, $result);
        self::assertSame(['first-start', 'first-end', 'second'], $order);
    }

    #[Test]
    public function listenerCanAwaitDirectlyInsideDispatchAsync(): void
    {
        $dispatcher = new EventDispatcher();
        $order = [];

        $dispatcher->listen('direct.evt', static function (NamedEvent $event) use (&$order): void {
            $order[] = $event->name() . ':start';
            delay(0.01);
            $order[] = $event->name() . ':end';
        }, 10);
        $dispatcher->listen('direct.evt', static function () use (&$order): void {
            $order[] = 'sync';
        });

        $result = $this->runInCoroutine(static function () use ($dispatcher): object {
            return await($dispatcher->dispatchAsync(new NamedEvent('direct.evt')));
        });

        self::assertInstanceOf(NamedEvent::class, $result);
        self::assertSame(['direct.evt:start', 'direct.evt:end', 'sync'], $order);
    }

    #[Test]
    public function dispatchAsyncRespectsPropagationStopBetweenAsyncListeners(): void
    {
        $dispatcher = new EventDispatcher();
        $order = [];

        $dispatcher->listen('stop.evt', static function (NamedEvent $event) use (&$order): Future {
            return async(static function () use ($event, &$order): void {
                $order[] = 'high-start';
                delay(0.005);
                $order[] = 'high-end';
                $event->stopPropagation();
            });
        }, 10);
        $dispatcher->listen('stop.evt', static function () use (&$order): void {
            $order[] = 'low';
        });

        $event = new NamedEvent('stop.evt');
        $this->runInCoroutine(static function () use ($dispatcher, $event): void {
            await($dispatcher->dispatchAsync($event));
        });

        self::assertTrue($event->isPropagationStopped());
        self::assertSame(['high-start', 'high-end'], $order);
    }

    #[Test]
    public function dispatchAsyncRejectsOnListenerExceptionAndRemovesOnceListener(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $dispatcher->listenOnce('fail.evt', static function () use (&$calls): Future {
            return async(static function () use (&$calls): void {
                $calls[] = 'once';
                delay(0.005);
                throw new \RuntimeException('async failure');
            });
        }, 10);
        $dispatcher->listen('fail.evt', static function () use (&$calls): void {
            $calls[] = 'after';
        });

        try {
            $this->runInCoroutine(static function () use ($dispatcher): void {
                await($dispatcher->dispatchAsync(new NamedEvent('fail.evt')));
            });
            self::fail('Expected async listener exception');
        } catch (\RuntimeException $error) {
            self::assertSame('async failure', $error->getMessage());
        }

        self::assertSame(['once'], $calls);
        self::assertCount(1, $dispatcher->getListeners('fail.evt'));

        $this->runInCoroutine(static function () use ($dispatcher): void {
            await($dispatcher->dispatchAsync(new NamedEvent('fail.evt')));
        });

        self::assertSame(['once', 'after'], $calls);
    }

    #[Test]
    public function concurrentDispatchAsyncRunsOnceListenerOnlyOnce(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = 0;
        $dispatcher->listenOnce('once.evt', static function () use (&$calls): Future {
            return async(static function () use (&$calls): void {
                delay(0.005);
                $calls++;
            });
        });

        $this->runInCoroutine(static function () use ($dispatcher): void {
            $first = $dispatcher->dispatchAsync(new NamedEvent('once.evt'));
            $second = $dispatcher->dispatchAsync(new NamedEvent('once.evt'));
            await(Future::all([$first, $second]));
        });

        self::assertSame(1, $calls);
        self::assertFalse($dispatcher->hasListeners('once.evt'));
    }

    #[Test]
    public function syncDispatchDoesNotAwaitListenerFutures(): void
    {
        $dispatcher = new EventDispatcher();
        $future = null;
        $calls = [];
        $dispatcher->listen('sync.evt', static function () use (&$future, &$calls): Future {
            $calls[] = 'called';
            $future = async(static function () use (&$calls): void {
                delay(0.01);
                $calls[] = 'finished';
            });

            return $future;
        });

        $event = new NamedEvent('sync.evt');
        $returned = $dispatcher->dispatch($event);

        self::assertSame($event, $returned);
        self::assertSame(['called'], $calls);
        self::assertInstanceOf(Future::class, $future);
        self::assertTrue($future->isPending());

        $this->drainLoop();

        self::assertSame(['called', 'finished'], $calls);
        self::assertTrue($future->isSettled());
    }

    #[Test]
    public function syncDispatchForwardsRejectedFutureFromListenerToLoopErrorHandler(): void
    {
        $dispatcher = new EventDispatcher();
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });

        $dispatcher->listen('sync.fail', static function (): Future {
            return async(static function (): never {
                throw new \RuntimeException('listener failure');
            });
        });

        $dispatcher->dispatch(new NamedEvent('sync.fail'));
        $this->drainLoop();

        self::assertSame(['listener failure'], $errors);
    }

    #[Test]
    public function syncDispatchTracksManuallyRejectedFutureFromListener(): void
    {
        $dispatcher = new EventDispatcher();
        $errors = [];
        $deferred = new Deferred($this->loop);
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });

        $dispatcher->listen('sync.deferred', static fn (): Future => $deferred->getFuture());

        $dispatcher->dispatch(new NamedEvent('sync.deferred'));
        $deferred->reject(new \RuntimeException('deferred failure'));
        $this->drainLoop();

        self::assertSame(['deferred failure'], $errors);
    }

    #[Test]
    public function abandonedDispatchAsyncRejectionIsForwardedToLoopErrorHandler(): void
    {
        $dispatcher = new EventDispatcher();
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error->getMessage();
        });
        $dispatcher->listen('ignored.fail', static function (): Future {
            return async(static function (): never {
                delay(0.005);
                throw new \RuntimeException('dispatch failure');
            });
        });

        $this->runInCoroutine(static function () use ($dispatcher): void {
            $dispatcher->dispatchAsync(new NamedEvent('ignored.fail'));
            delay(0.01);
        });

        $this->drainLoop();

        self::assertSame(['dispatch failure'], $errors);
    }

    #[Test]
    public function dispatchAsyncSyncListenersResolvesFutureImmediatelyInCoroutine(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];

        $dispatcher->listen('sync.async', static function () use (&$calls): void {
            $calls[] = 'first';
        }, 10);
        $dispatcher->listen('sync.async', static function () use (&$calls): void {
            $calls[] = 'second';
        });

        $event = new NamedEvent('sync.async');
        $result = $this->runInCoroutine(static function () use ($dispatcher, $event, &$calls): object {
            $future = $dispatcher->dispatchAsync($event);
            self::assertTrue($future->isSettled());
            self::assertTrue($future->isFulfilled());
            self::assertSame(['first', 'second'], $calls);

            return await($future);
        });

        self::assertSame($event, $result);
        self::assertSame(['first', 'second'], $calls);
    }

    #[Test]
    public function dispatchAsyncSyncListenersOutsideCoroutineAwaitAsyncListener(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];

        $dispatcher->listen('outside.async', static function () use (&$calls): Future {
            return async(static function () use (&$calls): void {
                delay(0.005);
                $calls[] = 'async';
            });
        }, 10);
        $dispatcher->listen('outside.async', static function () use (&$calls): void {
            $calls[] = 'after';
        });

        $event = new NamedEvent('outside.async');
        $future = $dispatcher->dispatchAsync($event);
        $result = $this->awaitFuture($future);

        self::assertSame($event, $result);
        self::assertSame(['async', 'after'], $calls);
    }

    #[Test]
    public function dispatchAsyncDoesNotInvokeListenersForAlreadyStoppedEvent(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $dispatcher->listen('stopped.async', static function () use (&$calls): void {
            $calls[] = 'listener';
        });
        $event = new NamedEvent('stopped.async');
        $event->stopPropagation();

        $result = $this->runInCoroutine(static fn () => $dispatcher->dispatchAsync($event)->await());

        self::assertSame($event, $result);
        self::assertSame([], $calls);
    }

    /**
     * @param callable(): mixed $callback
     */
    private function runInCoroutine(callable $callback, float $timeout = 2.0): mixed
    {
        return $this->awaitFuture(async($callback), $timeout);
    }

    /**
     * @param Future<mixed> $future
     */
    private function awaitFuture(Future $future, float $timeout = 2.0): mixed
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                self::fail('Future was not settled in time');
            }

            $remaining = \min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }

        return $future->await();
    }

    private function drainLoop(float $timeout = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$this->loop->isIdle()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                break;
            }

            $remaining = \min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }
    }
}
