<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Queue\Exception\QueueDriverException;
use Renesans\Queue\FailedJob;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\QueueDriverInterface;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\ReservedJob;
use Renesans\Queue\Tests\Support\FakeClock;
use Renesans\Queue\Worker;
use Renesans\Queue\WorkerOptions;

use function Renesans\Coroutine\delay;

final class WorkerReserveTimeoutTest extends QueueTestCase
{
    private function makeMessage(string $id, int $availableAt = 1000): QueueMessage
    {
        return new QueueMessage(
            id: $id,
            queue: 'default',
            jobClass: 'test.job',
            payload: ['value' => 1],
            availableAt: $availableAt,
            createdAt: 1000,
        );
    }

    private function workerDriver(\Closure $reserve, InMemoryQueueDriver $inner): TimeoutReserveDriver
    {
        return new TimeoutReserveDriver($reserve, $inner);
    }

    #[Test]
    public function reserveTimeoutCancelsSlowReserveCoroutineAndLeavesLoopIdle(): void
    {
        $clock = new FakeClock(1000);
        $options = new QueueOptions(reserveTimeout: 1, visibilityTimeout: 2);
        $inner = new InMemoryQueueDriver($options, $clock);
        $state = new \stdClass();
        $state->cancelled = false;
        $driver = $this->workerDriver(
            static function (string $queue, int $now, int $visibilityTimeout) use ($state, $inner): ?ReservedJob {
                try {
                    delay(10.0);
                } catch (OperationCancelledException $error) {
                    $state->cancelled = true;

                    throw $error;
                }

                return $inner->reserve($queue, $now, $visibilityTimeout);
            },
            $inner,
        );
        $worker = new Worker(
            $driver,
            new HandlerRegistry(),
            $options,
            null,
            $clock,
            new WorkerOptions(maxTime: 1.05, sleepSeconds: 0.0),
        );
        $started = hrtime(true);

        $handled = $this->runCoroutine(static fn (): int => $worker->run('default'));

        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        self::assertSame(0, $handled);
        self::assertTrue((bool) $state->cancelled);
        self::assertSame('max_time', $worker->getStopReason());
        self::assertLessThan(1.8, $elapsed);
        self::assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function lateReservationAfterTimeoutIsReleasedBackToQueue(): void
    {
        $clock = new FakeClock(1000);
        $options = new QueueOptions(reserveTimeout: 1, visibilityTimeout: 30);
        $inner = new InMemoryQueueDriver($options, $clock);
        $inner->push($this->makeMessage('late-job'));
        $driver = $this->workerDriver(
            static function (string $queue, int $now, int $visibilityTimeout) use ($inner): ?ReservedJob {
                try {
                    delay(10.0);
                } catch (OperationCancelledException) {
                }

                return $inner->reserve($queue, $now, $visibilityTimeout);
            },
            $inner,
        );
        $worker = new Worker(
            $driver,
            new HandlerRegistry(),
            $options,
            null,
            $clock,
            new WorkerOptions(maxTime: 1.05, sleepSeconds: 0.0),
        );

        $handled = $this->runCoroutine(static fn (): int => $worker->run('default'));

        self::assertSame(0, $handled);
        self::assertSame(1, $driver->releases);
        self::assertSame(1, $inner->size('default'));
        $reserved = $inner->reserve('default', 1000, 30);
        self::assertNotNull($reserved);
        self::assertSame('late-job', $reserved->message->id);
        self::assertTrue($this->loop->isIdle());
    }

    #[Test]
    public function syncReserveTimeoutReleasesLateReservation(): void
    {
        $clock = new FakeClock(1000);
        $options = new QueueOptions(reserveTimeout: 1, visibilityTimeout: 30);
        $inner = new InMemoryQueueDriver($options, $clock);
        $inner->push($this->makeMessage('sync-late'));
        $driver = $this->workerDriver(
            static function (string $queue, int $now, int $visibilityTimeout) use ($inner): ?ReservedJob {
                usleep(1_050_000);

                return $inner->reserve($queue, $now, $visibilityTimeout);
            },
            $inner,
        );
        $worker = new Worker(
            $driver,
            new HandlerRegistry(),
            $options,
            null,
            $clock,
            new WorkerOptions(maxTime: 1.07, sleepSeconds: 0.0),
        );
        $started = hrtime(true);

        $handled = $worker->run('default');

        self::assertSame(0, $handled);
        self::assertSame(1, $driver->releases);
        self::assertSame(1, $inner->size('default'));
        self::assertLessThan(1.8, (hrtime(true) - $started) / 1_000_000_000);
    }
}

final class TimeoutReserveDriver implements QueueDriverInterface
{
    public int $releases = 0;

    public function __construct(private readonly \Closure $reserveBehavior, private readonly InMemoryQueueDriver $inner)
    {
    }

    public function push(QueueMessage $message): string
    {
        return $this->inner->push($message);
    }

    public function reserve(string $queue, int $now, int $visibilityTimeout): ?ReservedJob
    {
        return ($this->reserveBehavior)($queue, $now, $visibilityTimeout);
    }

    public function ack(QueueMessage $message): void
    {
        $this->inner->ack($message);
    }

    public function release(QueueMessage $message, int $delaySeconds, int $now): void
    {
        $this->releases++;
        $this->inner->release($message, $delaySeconds, $now);
    }

    public function fail(
        QueueMessage $message,
        int $now,
        ?string $errorClass = null,
        ?string $errorMessage = null,
    ): void {
        $this->inner->fail($message, $now, $errorClass, $errorMessage);
    }

    public function delete(QueueMessage $message): void
    {
        $this->inner->delete($message);
    }

    public function size(string $queue): int
    {
        return $this->inner->size($queue);
    }

    public function clear(string $queue): void
    {
        $this->inner->clear($queue);
    }

    public function failedJobs(string $queue, ?int $limit = null): array
    {
        return $this->inner->failedJobs($queue, $limit);
    }

    public function purgeFailed(string $queue): int
    {
        return $this->inner->purgeFailed($queue);
    }
}
