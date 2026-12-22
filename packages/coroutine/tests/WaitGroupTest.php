<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\WaitGroup;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/CoroutineTestCase.php';

final class WaitGroupTest extends CoroutineTestCase
{
    #[Test]
    public function addAndDoneUpdateCountAndValidate(): void
    {
        $group = new WaitGroup();
        $this->assertSame(0, $group->getCount());
        $group->add();
        $group->add(2);
        $this->assertSame(3, $group->getCount());
        $group->done();
        $group->done();
        $group->done();
        $this->assertSame(0, $group->getCount());

        try {
            $group->add(0);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $group->add(-1);
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(\LogicException::class);
        $group->done();
    }

    #[Test]
    public function waitReturnsImmediatelyAtZeroIncludingOutsideCoroutine(): void
    {
        $group = new WaitGroup();
        $group->wait();
        $group->wait();
        $this->assertSame(0, $group->getCount());
    }

    #[Test]
    public function waitOutsideCoroutineWithNonZeroCountThrows(): void
    {
        $group = new WaitGroup();
        $group->add();

        try {
            $group->wait();
            $this->fail('Expected LogicException');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        } finally {
            $group->done();
        }
    }

    #[Test]
    public function waitsForAllCoroutinesBeforeContinuing(): void
    {
        $group = new WaitGroup();
        $events = [];
        $group->add(2);

        async(static function () use ($group, &$events): void {
            delay(0.005);
            $events[] = 'worker-1';
            $group->done();
        });
        async(static function () use ($group, &$events): void {
            delay(0.001);
            $events[] = 'worker-2';
            $group->done();
        });

        $waiter = async(static function () use ($group, &$events): string {
            $group->wait();
            $events[] = 'waiter';
            return 'done';
        });

        $this->runLoop();

        $this->assertSame(['worker-2', 'worker-1', 'waiter'], $events);
        $this->assertSame('done', await($waiter));
        $this->assertSame(0, $group->getCount());
        $this->assertLoopIdle();
    }

    #[Test]
    public function multipleWaitersAllWakeWhenCounterReachesZero(): void
    {
        $group = new WaitGroup();
        $group->add();
        $woken = [];

        $first = async(static function () use ($group, &$woken): void {
            $group->wait();
            $woken[] = 1;
        });
        $second = async(static function () use ($group, &$woken): void {
            $group->wait();
            $woken[] = 2;
        });

        $this->runLoop();
        $this->assertSame([], $woken);
        $group->done();
        $this->runLoop();

        $this->assertSame([1, 2], $woken);
        $this->assertTrue($first->isFulfilled());
        $this->assertTrue($second->isFulfilled());
        $this->assertLoopIdle();
    }

    #[Test]
    public function waitWithTokenCancelledRemovesOnlyThatWaiter(): void
    {
        $group = new WaitGroup();
        $group->add();
        $source = new CancellationSource();
        $other = null;

        $cancelled = async(static function () use ($group, $source): void {
            $group->wait($source->getToken());
        });
        async(static function () use ($group, &$other): void {
            $group->wait();
            $other = 'woken';
        });

        $this->runLoop();
        $source->cancel();
        $this->runLoop();
        $group->done();
        $this->runLoop();

        $this->assertTrue($cancelled->isRejected());
        $this->assertSame('woken', $other);
        $this->assertSame(0, $group->getCount());

        try {
            await($cancelled);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLoopIdle();
    }

    #[Test]
    public function alreadyCancelledTokenFailsWait(): void
    {
        $group = new WaitGroup();
        $source = new CancellationSource();
        $source->cancel();

        $future = async(static function () use ($group, $source): void {
            $group->wait($source->getToken());
        });
        $this->runLoop();

        $this->assertTrue($future->isRejected());

        try {
            await($future);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }
    }
}
