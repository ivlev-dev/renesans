<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Mutex;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/CoroutineTestCase.php';

final class MutexTest extends CoroutineTestCase
{
    #[Test]
    public function mutualExclusionProtectsCriticalSection(): void
    {
        $mutex = new Mutex();
        $counter = 0;
        $maxConcurrent = 0;
        $concurrent = 0;
        $futures = [];

        for ($i = 0; $i < 8; $i++) {
            $futures[] = async(static function () use ($mutex, &$counter, &$maxConcurrent, &$concurrent): void {
                for ($j = 0; $j < 25; $j++) {
                    $mutex->synchronized(static function () use (&$counter, &$maxConcurrent, &$concurrent): void {
                        $concurrent++;
                        $maxConcurrent = \max($maxConcurrent, $concurrent);
                        $value = $counter;
                        delay(0);
                        $counter = $value + 1;
                        $concurrent--;
                    });
                }
            });
        }

        $this->runLoop(1.0);

        $this->assertSame(200, $counter);
        $this->assertSame(1, $maxConcurrent);
        $this->assertFalse($mutex->isLocked());

        foreach ($futures as $future) {
            $this->assertTrue($future->isFulfilled());
        }
    }

    #[Test]
    public function waitersAcquireInFifoOrder(): void
    {
        $mutex = new Mutex();
        $order = [];
        $this->assertTrue($mutex->tryLock());

        $futures = [];
        for ($i = 1; $i <= 3; $i++) {
            $futures[] = async(static function () use ($mutex, &$order, $i): void {
                $mutex->lock();
                $order[] = $i;
                $mutex->unlock();
            });
        }

        $this->runLoop();
        $mutex->unlock();
        $this->runLoop();

        $this->assertSame([1, 2, 3], $order);
        $this->assertFalse($mutex->isLocked());

        foreach ($futures as $future) {
            $this->assertTrue($future->isFulfilled());
        }
    }

    #[Test]
    public function tryLockAndUnlockState(): void
    {
        $mutex = new Mutex();

        $this->assertFalse($mutex->isLocked());
        $this->assertTrue($mutex->tryLock());
        $this->assertTrue($mutex->isLocked());
        $this->assertFalse($mutex->tryLock());
        $mutex->unlock();
        $this->assertFalse($mutex->isLocked());

        $this->expectException(\LogicException::class);
        $mutex->unlock();
    }

    #[Test]
    public function reentrantLockThrowsLogicException(): void
    {
        $mutex = new Mutex();
        $future = async(static function () use ($mutex): string {
            $mutex->lock();

            try {
                $mutex->lock();
                return 'never';
            } catch (\LogicException) {
                return 'reentrant';
            } finally {
                $mutex->unlock();
            }
        });

        $this->runLoop();

        $this->assertSame('reentrant', await($future));
        $this->assertFalse($mutex->isLocked());
    }

    #[Test]
    public function unlockByNonOwnerThrows(): void
    {
        $mutex = new Mutex();
        $owner = async(static function () use ($mutex): void {
            $mutex->lock();
            delay(0.005);
            $mutex->unlock();
        });
        $intruder = async(static function () use ($mutex): string {
            delay(0);
            try {
                $mutex->unlock();
                return 'unlocked';
            } catch (\LogicException) {
                return 'denied';
            }
        });

        $this->runLoop();

        $this->assertSame('denied', await($intruder));
        $this->assertTrue($owner->isFulfilled());
        $this->assertFalse($mutex->isLocked());
    }

    #[Test]
    public function synchronizedReleasesOnException(): void
    {
        $mutex = new Mutex();
        $future = async(static function () use ($mutex): string {
            try {
                $mutex->synchronized(static function (): never {
                    delay(0);
                    throw new \RuntimeException('fail');
                });
            } catch (\RuntimeException $error) {
                return $error->getMessage() . ':' . ($mutex->isLocked() ? 'locked' : 'free');
            }

            return 'never';
        });

        $this->runLoop();

        $this->assertSame('fail:free', await($future));
        $this->assertTrue($mutex->tryLock());
        $mutex->unlock();
    }

    #[Test]
    public function synchronizedReturnsCallbackResult(): void
    {
        $mutex = new Mutex();
        $result = $mutex->synchronized(static fn (): string => 'result');
        $this->assertSame('result', $result);
        $this->assertFalse($mutex->isLocked());
    }

    #[Test]
    public function lockOutsideCoroutineWhenHeldThrowsLogicException(): void
    {
        $mutex = new Mutex();
        $this->assertTrue($mutex->tryLock());

        try {
            $mutex->lock();
            $this->fail('Expected LogicException');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        } finally {
            $mutex->unlock();
        }
    }

    #[Test]
    public function cancelWaitingForLockRemovesWaiter(): void
    {
        $mutex = new Mutex();
        $source = new CancellationSource();
        $this->assertTrue($mutex->tryLock());

        $waiter = async(static function () use ($mutex, $source): string {
            $mutex->lock($source->getToken());
            $mutex->unlock();
            return 'acquired';
        });
        $next = async(static function () use ($mutex): string {
            $mutex->lock();
            $mutex->unlock();
            return 'next';
        });

        $this->runLoop();
        $source->cancel();
        $this->runLoop();
        $mutex->unlock();
        $this->runLoop();

        $this->assertTrue($waiter->isRejected());
        $this->assertSame('next', await($next));
        $this->assertFalse($mutex->isLocked());

        try {
            await($waiter);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function cancelledCoroutineHoldingLockIsNotLeaked(): void
    {
        $mutex = new Mutex();
        $coroutine = Coroutine::create(static function () use ($mutex): void {
            $mutex->lock();
            delay(5);
            $mutex->unlock();
        });

        async(static function () use ($coroutine): void {
            delay(0.005);
            $coroutine->cancel();
        });

        $this->runLoop(0.5);

        $this->assertTrue($coroutine->isTerminated());
        $this->assertFalse($mutex->isLocked());
        $this->assertLoopIdle();
    }
}
