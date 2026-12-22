<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Channel;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Mutex;
use Renesans\Coroutine\Semaphore;
use Renesans\Coroutine\TaskGroup;
use Renesans\Coroutine\WaitGroup;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/CoroutineTestCase.php';

final class CancellationTest extends CoroutineTestCase
{
    #[Test]
    public function tokenStateAndThrowIfCancelled(): void
    {
        $source = new CancellationSource();
        $token = $source->getToken();

        $this->assertFalse($source->isCancelled());
        $this->assertFalse($token->isCancelled());
        $this->assertNull($token->getReason());
        $token->throwIfCancelled();

        $source->cancel();

        $this->assertTrue($source->isCancelled());
        $this->assertTrue($token->isCancelled());
        $this->assertNull($token->getReason());

        $this->expectException(OperationCancelledException::class);
        $token->throwIfCancelled();
    }

    #[Test]
    public function tokenThrowsCustomReason(): void
    {
        $source = new CancellationSource();
        $token = $source->getToken();
        $reason = new \DomainException('reason');
        $source->cancel($reason);

        $this->assertSame($reason, $token->getReason());

        try {
            $token->throwIfCancelled();
            $this->fail('Expected reason');
        } catch (\DomainException $caught) {
            $this->assertSame($reason, $caught);
        }
    }

    #[Test]
    public function cancelTwiceIsNoOp(): void
    {
        $source = new CancellationSource();
        $calls = 0;
        $source->getToken()->onCancel(static function () use (&$calls): void {
            $calls++;
        });

        $source->cancel();
        $source->cancel();

        $this->assertSame(1, $calls);
    }

    #[Test]
    public function onCancelInvokesCallbacksInOrderAndImmediatelyWhenCancelled(): void
    {
        $source = new CancellationSource();
        $token = $source->getToken();
        $order = [];
        $token->onCancel(static function () use (&$order): void {
            $order[] = 'first';
        });
        $token->onCancel(static function () use (&$order): void {
            $order[] = 'second';
        });

        $source->cancel();
        $this->assertSame(['first', 'second'], $order);

        $token->onCancel(static function () use (&$order): void {
            $order[] = 'immediate';
        });
        $this->assertSame(['first', 'second', 'immediate'], $order);
    }

    #[Test]
    public function onCancelExceptionsDoNotStopRemainingCallbacks(): void
    {
        $source = new CancellationSource();
        $token = $source->getToken();
        $called = false;
        $token->onCancel(static function (): void {
            throw new \RuntimeException('callback failed');
        });
        $token->onCancel(static function () use (&$called): void {
            $called = true;
        });

        try {
            $source->cancel();
            $this->fail('Expected callback exception');
        } catch (\RuntimeException $error) {
            $this->assertSame('callback failed', $error->getMessage());
        }

        $this->assertTrue($called);
        $this->assertTrue($source->isCancelled());
    }

    #[Test]
    public function delayCancelledByTokenRemovesTimer(): void
    {
        $source = new CancellationSource();
        $future = async(static function () use ($source): void {
            delay(5, $source->getToken());
        });

        async(static function () use ($source): void {
            delay(0.005);
            $source->cancel();
        });

        $this->runLoop(0.5);

        $this->assertTrue($future->isRejected());

        try {
            await($future);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLoopIdle();
    }

    #[Test]
    public function awaitCancelledByToken(): void
    {
        $source = new CancellationSource();
        $deferred = new Deferred();
        $future = async(static function () use ($deferred, $source): void {
            await($deferred->getFuture(), $source->getToken());
        });

        async(static function () use ($source): void {
            delay(0);
            $source->cancel();
        });

        $this->runLoop(0.5);

        try {
            await($future);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }

        $deferred->resolve('late');
        $this->runLoop();
        $this->assertLoopIdle();
    }

    #[Test]
    public function channelReceiveCancelledByTokenLeavesChannelUsable(): void
    {
        $channel = new Channel();
        $source = new CancellationSource();
        $received = null;

        $cancelled = async(static function () use ($channel, $source): void {
            $channel->receive($source->getToken());
        });
        async(static function () use ($source): void {
            delay(0.001);
            $source->cancel();
        });
        async(static function () use ($channel, &$received): void {
            delay(0.003);
            $received = $channel->receive();
        });
        async(static function () use ($channel): void {
            delay(0.005);
            $channel->send('ok');
        });

        $this->runLoop(0.5);

        $this->assertTrue($cancelled->isRejected());
        $this->assertSame('ok', $received);
        $this->assertLoopIdle();
    }

    #[Test]
    public function channelSendCancelledByTokenDoesNotDeliverValue(): void
    {
        $channel = new Channel(0);
        $source = new CancellationSource();
        $values = [];

        $senderA = async(static function () use ($channel, $source): void {
            $channel->send('a', $source->getToken());
        });
        $senderB = async(static function () use ($channel): void {
            $channel->send('b');
        });

        async(static function () use ($channel, $source, &$values): void {
            delay(0);
            $source->cancel();
            $values[] = $channel->receive();
        });

        $this->runLoop();

        $this->assertTrue($senderA->isRejected());
        $this->assertSame(['b'], $values);
        $this->assertTrue($senderB->isFulfilled());
    }

    #[Test]
    public function mutexLockCancelledByToken(): void
    {
        $mutex = new Mutex();
        $source = new CancellationSource();
        $this->assertTrue($mutex->tryLock());

        $waiter = async(static function () use ($mutex, $source): string {
            $mutex->lock($source->getToken());
            return 'acquired';
        });

        $this->runLoop();
        $source->cancel();
        $this->runLoop();

        $this->assertTrue($waiter->isRejected());
        $this->assertTrue($mutex->isLocked());
        $mutex->unlock();
        $this->assertFalse($mutex->isLocked());
        $this->assertLoopIdle();
    }

    #[Test]
    public function semaphoreAcquireCancelledByToken(): void
    {
        $semaphore = new Semaphore(1);
        $source = new CancellationSource();
        $this->assertTrue($semaphore->tryAcquire());

        $waiter = async(static function () use ($semaphore, $source): string {
            $semaphore->acquire(1, $source->getToken());
            return 'acquired';
        });
        $next = async(static function () use ($semaphore): string {
            $semaphore->acquire();
            return 'next';
        });

        $this->runLoop();
        $source->cancel();
        $this->runLoop();

        $this->assertTrue($waiter->isRejected());
        $semaphore->release();
        $this->runLoop();

        $this->assertSame('next', await($next));
        $this->assertSame(0, $semaphore->getAvailable());
        $semaphore->release();
        $this->assertSame(1, $semaphore->getAvailable());
    }

    #[Test]
    public function waitGroupWaitCancelledByToken(): void
    {
        $waitGroup = new WaitGroup();
        $waitGroup->add(1);
        $source = new CancellationSource();
        $cancelled = async(static function () use ($waitGroup, $source): void {
            $waitGroup->wait($source->getToken());
        });
        $waiting = async(static function () use ($waitGroup): void {
            $waitGroup->wait();
        });

        $this->runLoop();
        $source->cancel();
        $this->runLoop();
        $waitGroup->done();
        $this->runLoop();

        $this->assertTrue($cancelled->isRejected());
        $this->assertTrue($waiting->isFulfilled());
        $this->assertLoopIdle();
    }

    #[Test]
    public function taskGroupAwaitCancelledByTokenCancelsChildren(): void
    {
        $group = new TaskGroup();
        $source = new CancellationSource();
        $deferred = new Deferred();
        $child = $group->spawn(static function () use ($deferred): void {
            await($deferred->getFuture());
        });
        $waiter = async(static function () use ($group, $source): array {
            return $group->await($source->getToken());
        });

        $this->runLoop();
        $source->cancel();
        $this->runLoop();

        $this->assertTrue($waiter->isRejected());
        $this->assertTrue($child->isRejected());
        $this->assertSame(0, $group->getPendingCount());

        try {
            await($waiter);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLoopIdle();
    }
}
