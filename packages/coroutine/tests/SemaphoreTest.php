<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Semaphore;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/CoroutineTestCase.php';

final class SemaphoreTest extends CoroutineTestCase
{
    #[Test]
    public function constructorAndValidation(): void
    {
        $semaphore = new Semaphore(3);
        $this->assertSame(3, $semaphore->getMaxPermits());
        $this->assertSame(3, $semaphore->getAvailable());

        try {
            new Semaphore(-1);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $semaphore->acquire(0);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $semaphore->acquire(4);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $semaphore->release(0);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function releaseAboveMaximumThrowsLogicException(): void
    {
        $semaphore = new Semaphore(2);

        try {
            $semaphore->release(3);
            $this->fail('Expected LogicException');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->assertTrue($semaphore->tryAcquire());
        $semaphore->release();
        $this->assertSame(2, $semaphore->getAvailable());

        $this->expectException(\LogicException::class);
        $semaphore->release();
    }

    #[Test]
    public function limitsConcurrency(): void
    {
        $semaphore = new Semaphore(2);
        $active = 0;
        $maxActive = 0;
        $completed = 0;
        $futures = [];

        for ($i = 0; $i < 6; $i++) {
            $futures[] = async(static function () use ($semaphore, &$active, &$maxActive, &$completed): void {
                $semaphore->acquire();
                $active++;
                $maxActive = \max($maxActive, $active);
                delay(0.003);
                $active--;
                $completed++;
                $semaphore->release();
            });
        }

        $this->runLoop(0.5);

        $this->assertSame(6, $completed);
        $this->assertSame(2, $maxActive);
        $this->assertSame(2, $semaphore->getAvailable());

        foreach ($futures as $future) {
            $this->assertTrue($future->isFulfilled());
        }
    }

    #[Test]
    public function waitersWakeInFifoOrder(): void
    {
        $semaphore = new Semaphore(1);
        $order = [];
        $this->assertTrue($semaphore->tryAcquire());

        $futures = [];
        for ($i = 1; $i <= 3; $i++) {
            $futures[] = async(static function () use ($semaphore, &$order, $i): void {
                $semaphore->acquire();
                $order[] = $i;
                $semaphore->release();
            });
        }

        $this->runLoop();
        $semaphore->release();
        $this->runLoop();

        $this->assertSame([1, 2, 3], $order);
        $this->assertSame(1, $semaphore->getAvailable());

        foreach ($futures as $future) {
            $this->assertTrue($future->isFulfilled());
        }
    }

    #[Test]
    public function firstWaiterRequiringMoreBlocksSmallerWaiters(): void
    {
        $semaphore = new Semaphore(3);
        $order = [];
        $this->assertTrue($semaphore->tryAcquire(3));

        $big = async(static function () use ($semaphore, &$order): void {
            $semaphore->acquire(2);
            $order[] = 'big';
            $semaphore->release(2);
        });
        $small = async(static function () use ($semaphore, &$order): void {
            $semaphore->acquire(1);
            $order[] = 'small';
            $semaphore->release(1);
        });

        $this->runLoop();
        $semaphore->release(1);
        $this->runLoop();
        $this->assertSame([], $order);

        $semaphore->release(1);
        $this->runLoop();
        $this->assertSame(['big', 'small'], $order);

        $this->assertTrue($big->isFulfilled());
        $this->assertTrue($small->isFulfilled());
        $this->assertSame(2, $semaphore->getAvailable());
        $semaphore->release();
        $this->assertSame(3, $semaphore->getAvailable());
    }

    #[Test]
    public function tryAcquireRespectsAvailabilityAndFifo(): void
    {
        $semaphore = new Semaphore(2);
        $this->assertTrue($semaphore->tryAcquire(1));
        $this->assertFalse($semaphore->tryAcquire(2));

        $blocked = async(static function () use ($semaphore): void {
            $semaphore->acquire(2);
            $semaphore->release(2);
        });
        $this->runLoop();

        $this->assertSame(1, $semaphore->getAvailable());
        $this->assertFalse($semaphore->tryAcquire(1));
        $this->assertSame(1, $semaphore->getAvailable());

        $semaphore->release();
        $this->runLoop();

        $this->assertTrue($blocked->isFulfilled());
        $this->assertSame(2, $semaphore->getAvailable());
        $this->assertTrue($semaphore->tryAcquire(2));
    }

    #[Test]
    public function acquireImmediateOutsideCoroutine(): void
    {
        $semaphore = new Semaphore(2);
        $semaphore->acquire();
        $this->assertSame(1, $semaphore->getAvailable());
        $semaphore->release();
        $this->assertSame(2, $semaphore->getAvailable());
    }

    #[Test]
    public function waitOutsideCoroutineWhenUnavailableThrows(): void
    {
        $semaphore = new Semaphore(1);
        $semaphore->acquire();

        try {
            $semaphore->acquire();
            $this->fail('Expected LogicException');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        } finally {
            $semaphore->release();
        }

        $this->assertSame(1, $semaphore->getAvailable());
    }

    #[Test]
    public function cancelWaiterRechecksFollowingWaiters(): void
    {
        $semaphore = new Semaphore(1);
        $source = new CancellationSource();
        $order = [];
        $this->assertTrue($semaphore->tryAcquire());

        $cancelled = async(static function () use ($semaphore, $source, &$order): void {
            $semaphore->acquire(1, $source->getToken());
            $order[] = 'cancelled';
            $semaphore->release();
        });
        $next = async(static function () use ($semaphore, &$order): void {
            $semaphore->acquire();
            $order[] = 'next';
            $semaphore->release();
        });

        $this->runLoop();
        $source->cancel();
        $this->runLoop();
        $semaphore->release();
        $this->runLoop();

        $this->assertTrue($cancelled->isRejected());
        $this->assertSame(['next'], $order);
        $this->assertTrue($next->isFulfilled());
        $this->assertSame(1, $semaphore->getAvailable());

        try {
            await($cancelled);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }
    }
}
