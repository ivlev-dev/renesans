<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Renesans\Queue\Exception\QueueDriverException;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\JobHandlerInterface;
use Renesans\Queue\JobResult;
use Renesans\Queue\JobStatus;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\Tests\Support\FakeClock;
use Renesans\Queue\Tests\Support\SpyQueueDriver;
use Renesans\Queue\Worker;
use Renesans\Queue\WorkerOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class WorkerTest extends QueueTestCase
{
    #[Test]
    public function processesSuccessfulJobAndAcknowledgesIt(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $options = new QueueOptions();
        $registry = new HandlerRegistry();
        $received = [];
        $registry->register('ok.job', static function (array $payload, QueueMessage $message) use (&$received): void {
            $received[] = [$payload, $message->queue, $message->attempts];
        }, 'Ok handler');
        $queue = new Queue($driver, $registry, $options, null, $clock);
        $queue->push('ok.job', ['x' => 1]);

        $logger = new class () extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };
        $processed = [];
        $failed = [];
        $worker = new Worker(
            $driver,
            $registry,
            $options,
            $logger,
            $clock,
            null,
            static function (JobResult $result) use (&$processed): void {
                $processed[] = $result;
            },
            static function (JobResult $result) use (&$failed): void {
                $failed[] = $result;
            },
        );

        $handled = $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertSame(1, $handled);
        self::assertSame([[['x' => 1], 'default', 1]], $received);
        self::assertSame(0, $driver->size('default'));
        self::assertSame('max_jobs', $worker->getStopReason());
        self::assertSame(1, $worker->getProcessedCount());
        self::assertCount(1, $processed);
        self::assertSame([], $failed);
        self::assertSame(JobStatus::Done, $processed[0]->status);
        self::assertTrue($processed[0]->isSuccess());
        self::assertFalse($processed[0]->isFailed());
        self::assertSame(1, $processed[0]->attempts);
        self::assertSame('ok.job', $processed[0]->jobClass);
        self::assertSame('default', $processed[0]->queue);
        self::assertGreaterThanOrEqual(0.0, $processed[0]->duration);
        self::assertNotEmpty($logger->records);
        self::assertSame('Queue job processed', $logger->records[0]['message']);
        self::assertSame('Ok handler', $logger->records[0]['context']['handler_label']);
        self::assertArrayHasKey('job_id', $logger->records[0]['context']);
    }

    #[Test]
    public function supportsJobHandlerInterfaceAndAsyncFutureResults(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new HandlerRegistry();
        $handler = new class () implements JobHandlerInterface {
            public bool $handled = false;

            public function handle(array $payload, QueueMessage $message): mixed
            {
                $this->handled = true;

                return async(static function (): void {
                    delay(0.01);
                });
            }
        };
        $registry->register('handler.interface', $handler);
        $queue = new Queue($driver, $registry, null, null, $clock);
        $queue->push('handler.interface', ['async' => true]);

        $result = $this->runCoroutine(static function () use ($driver, $registry, $clock): int {
            $worker = new Worker($driver, $registry, null, new NullLogger(), $clock);

            return $worker->run('default', 1);
        });

        self::assertSame(1, $result);
        self::assertTrue($handler->handled);
        self::assertSame(0, $driver->size('default'));
    }

    #[Test]
    public function retriesWithExponentialBackoffThenMovesToDeadLetter(): void
    {
        $clock = new FakeClock(1000);
        $options = new QueueOptions(
            maxAttempts: 3,
            retryBackoff: 10,
            retryBackoffMultiplier: 2.0,
            maxRetryBackoff: 100,
            visibilityTimeout: 30,
        );
        $driver = new InMemoryQueueDriver($options, $clock);
        $registry = new HandlerRegistry();
        $attempts = 0;
        $registry->register('failing.job', static function (array $payload) use (&$attempts): void {
            $attempts++;

            throw new \RuntimeException('failure ' . $attempts);
        });
        $queue = new Queue($driver, $registry, $options, null, $clock);
        $queue->push('failing.job', ['x' => 1]);

        $failedResults = [];
        $worker = new Worker(
            $driver,
            $registry,
            $options,
            new NullLogger(),
            $clock,
            null,
            null,
            static function (JobResult $result) use (&$failedResults): void {
                $failedResults[] = $result;
            },
        );

        $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertSame(JobStatus::Released, $failedResults[0]->status);
        self::assertSame(1, $failedResults[0]->attempts);
        self::assertSame(\RuntimeException::class, $failedResults[0]->errorClass);
        self::assertSame('failure 1', $failedResults[0]->errorMessage);
        self::assertSame(1, $driver->size('default'));
        self::assertNull($driver->reserve('default', 1009, 30));

        $clock->advance(10);
        $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertSame(JobStatus::Released, $failedResults[1]->status);
        self::assertSame(2, $failedResults[1]->attempts);
        self::assertSame(1, $driver->size('default'));
        self::assertNull($driver->reserve('default', 1029, 30));

        $clock->advance(20);
        $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertSame(JobStatus::DeadLetter, $failedResults[2]->status);
        self::assertSame(3, $failedResults[2]->attempts);
        self::assertSame(0, $driver->size('default'));
        self::assertCount(3, $failedResults);
        self::assertSame(3, $attempts);

        $failedJobs = $driver->failedJobs('default');
        self::assertCount(1, $failedJobs);
        self::assertSame('failing.job', $failedJobs[0]->jobClass);
        self::assertSame(3, $failedJobs[0]->attempts);
        self::assertSame(\RuntimeException::class, $failedJobs[0]->exceptionClass);
        self::assertSame('failure 3', $failedJobs[0]->exceptionMessage);
    }

    #[Test]
    public function movesJobToDeadLetterImmediatelyWhenMaxAttemptsIsOne(): void
    {
        $clock = new FakeClock(1000);
        $options = new QueueOptions(maxAttempts: 1);
        $driver = new InMemoryQueueDriver($options, $clock);
        $registry = new HandlerRegistry();
        $queue = new Queue($driver, $registry, $options, null, $clock);
        $queue->push('unknown.handler', ['x' => 1]);

        $results = [];
        $worker = new Worker(
            $driver,
            $registry,
            $options,
            new NullLogger(),
            $clock,
            null,
            null,
            static function (JobResult $result) use (&$results): void {
                $results[] = $result;
            },
        );

        $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertCount(1, $results);
        self::assertSame(JobStatus::DeadLetter, $results[0]->status);
        self::assertSame(1, $results[0]->attempts);
        self::assertNotNull($results[0]->errorClass);
        self::assertNotNull($results[0]->errorMessage);
        self::assertCount(1, $driver->failedJobs('default'));
    }

    #[Test]
    public function stopsGracefullyWhenStopIsRequested(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new HandlerRegistry();
        $count = 0;
        $registry->register('stop.job', static function () use (&$count): void {
            $count++;
        });
        $queue = new Queue($driver, $registry, null, null, $clock);
        $queue->push('stop.job');
        $queue->push('stop.job');
        $queue->push('stop.job');

        $worker = null;
        $worker = new Worker(
            $driver,
            $registry,
            null,
            new NullLogger(),
            $clock,
            null,
            static function () use (&$worker): void {
                $worker?->stop();
            },
        );

        $handled = $this->runCoroutine(static fn (): int => $worker->run('default', 0, 0.01));

        self::assertSame(1, $handled);
        self::assertSame(1, $count);
        self::assertSame('stopped', $worker->getStopReason());
        self::assertSame(2, $driver->size('default'));
        self::assertTrue($worker->isStopRequested());
    }

    #[Test]
    public function stopsAtMaxJobsWithoutTouchingRemainingJobs(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new HandlerRegistry();
        $count = 0;
        $registry->register('count.job', static function () use (&$count): void {
            $count++;
        });
        $queue = new Queue($driver, $registry, null, null, $clock);
        $queue->push('count.job');
        $queue->push('count.job');
        $queue->push('count.job');
        $worker = new Worker($driver, $registry, null, new NullLogger(), $clock);

        $handled = $this->runCoroutine(static fn (): int => $worker->run('default', 2));

        self::assertSame(2, $handled);
        self::assertSame(2, $count);
        self::assertSame('max_jobs', $worker->getStopReason());
        self::assertSame(1, $driver->size('default'));
    }

    #[Test]
    public function sleepsBetweenEmptyPollsWithoutBusyWaitingAndStopsAtMaxTime(): void
    {
        $driver = new SpyQueueDriver(new InMemoryQueueDriver());
        $registry = new HandlerRegistry();
        $worker = new Worker(
            $driver,
            $registry,
            null,
            new NullLogger(),
            new FakeClock(1000),
            new WorkerOptions(maxTime: 0.12, sleepSeconds: 0.05),
        );
        $startedAt = hrtime(true);

        $handled = $this->runCoroutine(static fn (): int => $worker->run('default'));

        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;
        self::assertSame(0, $handled);
        self::assertSame('max_time', $worker->getStopReason());
        self::assertGreaterThanOrEqual(0.10, $elapsed);
        self::assertLessThan(1.0, $elapsed);
        self::assertGreaterThanOrEqual(1, $driver->reserveCalls);
        self::assertLessThanOrEqual(5, $driver->reserveCalls);
    }

    #[Test]
    public function stopsImmediatelyWhenMemoryLimitIsExceeded(): void
    {
        $driver = new SpyQueueDriver(new InMemoryQueueDriver());
        $worker = new Worker(
            $driver,
            new HandlerRegistry(),
            null,
            new NullLogger(),
            new FakeClock(1000),
            new WorkerOptions(memoryLimitBytes: 1),
        );

        $handled = $this->runCoroutine(static fn (): int => $worker->run('default'));

        self::assertSame(0, $handled);
        self::assertSame('memory_limit', $worker->getStopReason());
        self::assertSame(0, $driver->reserveCalls);
    }

    #[Test]
    public function logsAckFailureWithoutLosingJob(): void
    {
        $clock = new FakeClock(1000);
        $inner = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $driver = new SpyQueueDriver($inner);
        $driver->ackError = new QueueDriverException('ack down');
        $registry = new HandlerRegistry();
        $registry->register('ok.job', static function (): void {
        });
        $queue = new Queue($inner, $registry, null, null, $clock);
        $queue->push('ok.job');

        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $failed = [];
        $processed = [];
        $worker = new Worker(
            $driver,
            $registry,
            null,
            $logger,
            $clock,
            null,
            static function (JobResult $result) use (&$processed): void {
                $processed[] = $result;
            },
            static function (JobResult $result) use (&$failed): void {
                $failed[] = $result;
            },
        );

        $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertSame([], $processed);
        self::assertCount(1, $failed);
        self::assertSame(JobStatus::Failed, $failed[0]->status);
        self::assertSame(QueueDriverException::class, $failed[0]->errorClass);
        self::assertContains('Queue job acknowledgement failed', $logger->messages);
        self::assertSame(1, $inner->size('default'));

        $clock->advance(61);
        $reservedAgain = $inner->reserve('default', 1061, 30);
        self::assertNotNull($reservedAgain);
        self::assertSame(2, $reservedAgain->attempts);
    }

    #[Test]
    public function logsReleaseFailureAndKeepsJobForVisibilityRetry(): void
    {
        $clock = new FakeClock(1000);
        $inner = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $driver = new SpyQueueDriver($inner);
        $driver->releaseError = new QueueDriverException('release down');
        $registry = new HandlerRegistry();
        $registry->register('failing.job', static function (): void {
            throw new \RuntimeException('boom');
        });
        $queue = new Queue($inner, $registry, null, null, $clock);
        $queue->push('failing.job');

        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $failed = [];
        $worker = new Worker(
            $driver,
            $registry,
            null,
            $logger,
            $clock,
            null,
            null,
            static function (JobResult $result) use (&$failed): void {
                $failed[] = $result;
            },
        );

        $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertCount(1, $failed);
        self::assertSame(JobStatus::Failed, $failed[0]->status);
        self::assertSame(\RuntimeException::class, $failed[0]->errorClass);
        self::assertContains('Queue job release failed', $logger->messages);
        self::assertContains('Queue job failed and will be retried', $logger->messages);
        self::assertSame(1, $inner->size('default'));

        $clock->advance(61);
        self::assertNotNull($inner->reserve('default', 1061, 30));
    }

    #[Test]
    public function renewsLeaseForLongRunningJobWithoutDuplicatingOrFailing(): void
    {
        $clock = new FakeClock(1000);
        $options = new QueueOptions(visibilityTimeout: 2);
        $driver = new InMemoryQueueDriver($options, $clock);
        $registry = new HandlerRegistry();
        $duplicateReserved = false;
        $registry->register('long.job', static function () use ($driver, $clock, &$duplicateReserved): void {
            delay(0.6);
            $clock->advance(1);
            delay(0.6);
            $clock->advance(1);
            delay(0.6);
            $clock->advance(1);
            delay(0.6);
            $duplicateReserved = $driver->reserve('default', $clock->now(), 2) !== null;
        });
        $queue = new Queue($driver, $registry, $options, null, $clock);
        $queue->push('long.job');
        $processed = [];
        $failed = [];
        $worker = new Worker(
            $driver,
            $registry,
            $options,
            new NullLogger(),
            $clock,
            null,
            static function (JobResult $result) use (&$processed): void {
                $processed[] = $result;
            },
            static function (JobResult $result) use (&$failed): void {
                $failed[] = $result;
            },
        );

        $handled = $this->runCoroutine(static fn (): int => $worker->run('default', 1));

        self::assertSame(1, $handled);
        self::assertFalse($duplicateReserved);
        self::assertSame(3, $clock->now() - 1000);
        self::assertSame(0, $driver->size('default'));
        self::assertSame([], $driver->failedJobs('default'));
        self::assertCount(1, $processed);
        self::assertSame(JobStatus::Done, $processed[0]->status);
        self::assertSame([], $failed);
    }

    #[Test]
    public function queueWorkHelperRunsWorkerWithOptions(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new HandlerRegistry();
        $count = 0;
        $registry->register('count.job', static function () use (&$count): void {
            $count++;
        });
        $queue = new Queue($driver, $registry, new QueueOptions(), null, $clock);
        $queue->push('count.job');
        $queue->push('count.job');

        $handled = $this->runCoroutine(static fn (): int => $queue->work('default', 1));

        self::assertSame(1, $handled);
        self::assertSame(1, $count);
        self::assertSame(1, $driver->size('default'));
    }
}
