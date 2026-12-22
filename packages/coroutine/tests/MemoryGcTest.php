<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

require_once __DIR__ . '/CoroutineTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Channel;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Mutex;
use Renesans\Coroutine\TaskGroup;

final class MemoryGcTest extends CoroutineTestCase
{
    #[Test]
    public function deferredAndFutureDoNotFormReferenceCycle(): void
    {
        $deferred = new Deferred($this->loop);
        $future = $deferred->getFuture();
        $this->assertSame($future, $deferred->getFuture());
        $deferredWeak = \WeakReference::create($deferred);
        $futureWeak = \WeakReference::create($future);
        unset($deferred, $future);
        $this->assertNull($deferredWeak->get());
        $this->assertNull($futureWeak->get());
    }

    #[Test]
    public function completedCoroutinesLeaveNoCollectableCycles(): void
    {
        \gc_collect_cycles();
        $futures = [];

        for ($i = 0; $i < 2_000; $i++) {
            $futures[] = Coroutine::createOn($this->loop, static fn (): int => $i)->getFuture();
        }

        $this->runLoop(5.0);
        unset($futures);
        $this->assertSame(0, \gc_collect_cycles());
    }

    #[Test]
    public function yieldingCoroutinesLeaveNoCollectableCycles(): void
    {
        \gc_collect_cycles();
        $futures = [];

        for ($i = 0; $i < 200; $i++) {
            $futures[] = Coroutine::createOn($this->loop, static function (): int {
                for ($j = 0; $j < 5; $j++) {
                    Coroutine::yieldCurrent();
                }

                return 5;
            })->getFuture();
        }

        $this->runLoop(5.0);
        unset($futures);
        $this->assertSame(0, \gc_collect_cycles());
    }

    #[Test]
    public function completedCoroutineReleasesCallbackArguments(): void
    {
        $payload = new \stdClass();
        $payload->value = 42;
        $weak = \WeakReference::create($payload);
        $future = Coroutine::createOn($this->loop, static fn (\stdClass $value): int => $value->value, $payload)->getFuture();
        unset($payload);
        $this->runLoop(1.0);
        $this->assertSame(42, $future->await());
        unset($future);
        $this->assertNull($weak->get());
    }

    #[Test]
    public function manyFutureChainsLeaveNoCollectableCycles(): void
    {
        \gc_collect_cycles();
        $future = Coroutine::createOn($this->loop, function (): int {
            for ($i = 0; $i < 500; $i++) {
                $deferred = new Deferred($this->loop);
                $mapped = $deferred->getFuture()->map(static fn (int $value): int => $value + 1);
                $deferred->resolve($i);
                $this->assertSame($i + 1, $mapped->await());
            }

            return 500;
        })->getFuture();

        $this->runLoop(5.0);
        $this->assertSame(500, $future->await());
        unset($future);
        $this->assertSame(0, \gc_collect_cycles());
    }

    #[Test]
    public function suspendedWaitersAreReleasedAfterCompletion(): void
    {
        \gc_collect_cycles();
        $channel = new Channel(1);
        $mutex = new Mutex();
        $payload = new \stdClass();
        $weak = \WeakReference::create($payload);

        $producer = Coroutine::createOn($this->loop, static function () use ($channel, $payload): void {
            $channel->send($payload);
        });
        $consumer = Coroutine::createOn($this->loop, static function () use ($channel, $mutex): mixed {
            return $mutex->synchronized(static fn (): mixed => $channel->receive());
        });
        $this->runLoop(2.0);
        $this->assertSame($payload, $consumer->getFuture()->await());
        $producer->getFuture()->await();
        unset($payload, $producer, $consumer);
        $this->assertNull($weak->get());
        $this->assertSame(0, \gc_collect_cycles());
    }

    #[Test]
    public function taskGroupReleasesCompletedChildren(): void
    {
        \gc_collect_cycles();
        $group = new TaskGroup($this->loop);
        $payload = new \stdClass();
        $weak = \WeakReference::create($payload);

        for ($i = 0; $i < 100; $i++) {
            $group->spawn(static fn (object $value): int => $value instanceof \stdClass ? 1 : 0, $payload);
        }

        unset($payload);
        $result = Coroutine::createOn($this->loop, static fn (): array => $group->await())->getFuture();
        $this->runLoop(5.0);
        $this->assertCount(100, $result->await());
        unset($group, $result);
        $this->assertNull($weak->get());
        $this->assertSame(0, \gc_collect_cycles());
    }
}
