<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\TaskGroup;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/CoroutineTestCase.php';

final class TaskGroupTest extends CoroutineTestCase
{
    #[Test]
    public function resultsPreserveSpawnOrderAndAreCached(): void
    {
        $group = new TaskGroup();
        $group->spawn(static function (): string {
            delay(0.01);
            return 'first';
        });
        $group->spawn(static function (): string {
            delay(0);
            return 'second';
        });
        $group->spawn(static function (): string {
            delay(0.005);
            return 'third';
        });

        $waiter = async(static function () use ($group): array {
            $first = $group->await();
            $second = $group->await();

            return [$first, $second];
        });

        $this->runLoop();

        $results = await($waiter);
        $this->assertSame(['first', 'second', 'third'], $results[0]);
        $this->assertSame(['first', 'second', 'third'], $results[1]);
        $this->assertSame(0, $group->getPendingCount());
        $this->assertSame(0, $group->count());
        $this->assertLoopIdle();
    }

    #[Test]
    public function failureCancelsSiblingsAndPropagatesFirstError(): void
    {
        $group = new TaskGroup();
        $slow = $group->spawn(static function (): string {
            delay(5);
            return 'slow';
        });
        $group->spawn(static function (): string {
            delay(0.005);
            throw new \RuntimeException('boom');
        });
        $third = $group->spawn(static function (): string {
            delay(5);
            return 'third';
        });

        $waiter = async(static function () use ($group): array {
            return $group->await();
        });

        $this->runLoop(0.5);

        $this->assertTrue($waiter->isRejected());

        try {
            await($waiter);
            $this->fail('Expected failure');
        } catch (\RuntimeException $error) {
            $this->assertSame('boom', $error->getMessage());
        }

        $this->assertTrue($slow->isRejected());
        $this->assertTrue($third->isRejected());
        $this->assertSame(0, $group->getPendingCount());
        $this->assertLoopIdle();

        try {
            await($slow);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(\LogicException::class);
        $group->spawn(static fn (): string => 'late');
    }

    #[Test]
    public function cancelStopsActiveChildrenAndClosesGroup(): void
    {
        $group = new TaskGroup();
        $deferred = new Deferred();
        $child = $group->spawn(static function () use ($deferred): string {
            return await($deferred->getFuture());
        });
        $waiter = async(static function () use ($group): array {
            return $group->await();
        });

        $this->runLoop();
        $group->cancel();
        $this->runLoop();

        $this->assertTrue($child->isRejected());
        $this->assertTrue($waiter->isRejected());
        $this->assertSame(0, $group->getPendingCount());
        $this->assertLoopIdle();

        try {
            await($waiter);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(\LogicException::class);
        $group->spawn(static fn (): string => 'late');
    }

    #[Test]
    public function closeForbidsNewSpawnsButLetsRunningChildrenFinish(): void
    {
        $group = new TaskGroup();
        $group->spawn(static function (): int {
            delay(0.001);
            return 1;
        });
        $group->spawn(static function (): int {
            delay(0.005);
            return 2;
        });
        $waiter = async(static fn (): array => $group->await());
        $group->close();

        $this->runLoop();

        $this->assertSame([1, 2], await($waiter));
        $this->assertLoopIdle();

        $this->expectException(\LogicException::class);
        $group->spawn(static fn (): int => 3);
    }

    #[Test]
    public function childSpawnedDuringAwaitIsIncluded(): void
    {
        $group = new TaskGroup();
        $group->spawn(static function () use ($group): string {
            delay(0.005);
            $group->spawn(static function (): string {
                delay(0.001);
                return 'nested';
            });
            return 'parent';
        });

        $waiter = async(static fn (): array => $group->await());
        $this->runLoop();

        $this->assertSame(['parent', 'nested'], await($waiter));
        $this->assertSame(0, $group->getPendingCount());
        $this->assertLoopIdle();
    }

    #[Test]
    public function emptyGroupAwaitReturnsEmptyArray(): void
    {
        $group = new TaskGroup();
        $waiter = async(static fn (): array => $group->await());
        $this->runLoop();

        $this->assertSame([], await($waiter));
    }

    #[Test]
    public function awaitOutsideCoroutineThrowsLogicException(): void
    {
        $group = new TaskGroup();

        $this->expectException(\LogicException::class);
        $group->await();
    }

    #[Test]
    public function awaitsCancelledBeforeStart(): void
    {
        $group = new TaskGroup();
        $child = $group->spawn(static function (): string {
            delay(5);
            return 'never';
        });
        $group->cancel();
        $waiter = async(static fn (): array => $group->await());
        $this->runLoop();

        $this->assertTrue($child->isRejected());
        $this->assertTrue($waiter->isRejected());
        $this->assertLoopIdle();

        try {
            await($waiter);
            $this->fail('Expected cancellation');
        } catch (OperationCancelledException) {
            $this->addToAssertionCount(1);
        }
    }
}
