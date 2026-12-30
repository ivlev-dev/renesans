<?php

declare(strict_types=1);

namespace Renesans\Scheduler\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Exception\TimeoutException;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Scheduler\CronExpression;
use Renesans\Scheduler\Exception\InvalidCronExpressionException;
use Renesans\Scheduler\Exception\InvalidSchedulerException;
use Renesans\Scheduler\Exception\SchedulerStoreException;
use Renesans\Scheduler\InMemorySchedulerStore;
use Renesans\Scheduler\JobInterface;
use Renesans\Scheduler\ScheduledTask;
use Renesans\Scheduler\Scheduler;
use Renesans\Scheduler\SchedulerOptions;
use Renesans\Scheduler\SchedulerStoreInterface;
use Renesans\Scheduler\TaskStatus;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class SchedulerTest extends TestCase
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
    public function registersTasksWithScheduleAndFluentHelpers(): void
    {
        $scheduler = new Scheduler(null, $this->loop, null, null, 'Europe/Moscow');
        $task = $scheduler->add('report', '0 9 * * *', static function (): void {
        });

        self::assertSame('report', $task->name);
        self::assertSame('0 9 * * *', $task->expression->expression());
        self::assertSame('Europe/Moscow', $task->timezone);
        self::assertFalse($task->withoutOverlapping);
        self::assertSame(300, $task->lockTtlSeconds);

        $scheduler->schedule('utc', CronExpression::parse('*/5 * * * *', 'UTC'), static function (): void {
        });
        $scheduler->everyMinute('minute', static function (): void {
        });
        $scheduler->everyFiveMinutes('five', static function (): void {
        });
        $scheduler->hourly('hour', static function (): void {
        });
        $daily = $scheduler->daily('day', static function (): void {
        }, 12, 30);

        self::assertSame('30 12 * * *', $daily->expression->expression());
        self::assertSame('*/5 * * * *', $scheduler->getTask('five')?->expression->expression());
        self::assertSame('0 * * * *', $scheduler->getTask('hour')?->expression->expression());
        self::assertSame('* * * * *', $scheduler->getTask('minute')?->expression->expression());
        self::assertSame('UTC', $scheduler->getTask('utc')?->timezone);
        self::assertTrue($scheduler->hasTask('report'));
        self::assertNull($scheduler->getTask('missing'));
        self::assertCount(6, $scheduler->tasks());
        self::assertSame($scheduler->store(), $scheduler->store());

        $scheduler->removeTask('report');
        self::assertFalse($scheduler->hasTask('report'));
    }

    #[Test]
    public function rejectsDuplicateAndInvalidTasks(): void
    {
        $scheduler = new Scheduler(null, $this->loop);
        $scheduler->add('dup', '* * * * *', static function (): void {
        });

        try {
            $scheduler->add('dup', '* * * * *', static function (): void {
            });
            self::fail('Expected duplicate task exception');
        } catch (InvalidSchedulerException $error) {
            self::assertStringContainsString('already registered', $error->getMessage());
        }

        foreach ([
            static fn () => $scheduler->add('', '* * * * *', static function (): void {
            }),
            static fn () => $scheduler->add('bad tz', '* * * * *', static function (): void {
            }, 'Not/A_Zone'),
            static fn () => $scheduler->add('bad ttl', '* * * * *', static function (): void {
            }, null, true, 0),
            static fn () => $scheduler->daily('bad hour', static function (): void {
            }, 24, 0),
            static fn () => $scheduler->daily('bad minute', static function (): void {
            }, 0, 60),
            static fn () => new Scheduler(null, null, null, null, 'Not/A_Zone'),
        ] as $callback) {
            try {
                $callback();
                self::fail('Expected invalid scheduler exception');
            } catch (InvalidSchedulerException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }

        try {
            new ScheduledTask('bad', 'not a cron', static function (): void {
            });
            self::fail('Expected invalid cron exception');
        } catch (InvalidCronExpressionException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function scheduledTaskAcceptsJobInterfaceAndTimezone(): void
    {
        $job = new SyncJobFixture();
        $task = new ScheduledTask('job', '15 8 * * *', $job, 'Europe/Moscow', true, 120);

        self::assertInstanceOf(JobInterface::class, $task->handler);
        self::assertSame('Europe/Moscow', $task->timezone);
        self::assertTrue($task->withoutOverlapping);
        self::assertSame(120, $task->lockTtlSeconds);
        self::assertSame('Europe/Moscow', $task->expression->timezone());

        $fromCron = new ScheduledTask('cron', CronExpression::parse('0 0 * * *', 'UTC'), $job);
        self::assertSame('UTC', $fromCron->timezone);
    }

    #[Test]
    public function runDueExecutesDueTasksOncePerMinuteAndTracksLastRun(): void
    {
        $store = new InMemorySchedulerStore();
        $scheduler = new Scheduler($store, $this->loop);
        $calls = 0;
        $scheduler->add('every-minute', '* * * * *', static function () use (&$calls): void {
            $calls++;
        });
        $scheduler->add('yearly', '0 0 1 1 *', static function () use (&$calls): void {
            $calls += 100;
        });
        $timestamp = $this->utcTimestamp('2025-06-15 10:00:10');

        $results = $scheduler->runDue($timestamp);

        self::assertCount(1, $results);
        self::assertSame('every-minute', $results[0]->taskName);
        self::assertSame(TaskStatus::Success, $results[0]->status);
        self::assertTrue($results[0]->isSuccess());
        self::assertFalse($results[0]->isFailed());
        self::assertSame($timestamp, $results[0]->startedAt);
        self::assertGreaterThanOrEqual(0.0, $results[0]->durationSeconds);
        self::assertNull($results[0]->error);
        self::assertSame(1, $calls);
        self::assertSame($timestamp, $store->lastRun('every-minute'));

        $duplicate = $scheduler->runDue($timestamp + 20);
        self::assertCount(1, $duplicate);
        self::assertSame(TaskStatus::Skipped, $duplicate[0]->status);
        self::assertTrue($duplicate[0]->isSkipped());
        self::assertSame(1, $calls);
        self::assertSame($timestamp, $store->lastRun('every-minute'));

        $nextMinute = $scheduler->runDue($timestamp + 60);
        self::assertCount(1, $nextMinute);
        self::assertTrue($nextMinute[0]->isSuccess());
        self::assertSame(2, $calls);
        self::assertSame($timestamp + 60, $store->lastRun('every-minute'));

        $store->clearRun('every-minute');
        $afterClear = $scheduler->runDue($timestamp + 60);
        self::assertCount(1, $afterClear);
        self::assertTrue($afterClear[0]->isSuccess());
        self::assertSame(3, $calls);
    }

    #[Test]
    public function runDueCatchesExceptionsAndContinuesWithOtherTasks(): void
    {
        $logger = new RecordingLogger();
        $scheduler = new Scheduler(null, $this->loop, $logger);
        $error = new \RuntimeException('task failed');
        $calls = 0;
        $scheduler->add('fails', '* * * * *', static function () use ($error): void {
            throw $error;
        }, null, false);
        $scheduler->add('succeeds', '* * * * *', static function () use (&$calls): void {
            $calls++;
        });

        $results = $scheduler->runDue($this->utcTimestamp('2025-06-15 10:00:00'));

        self::assertCount(2, $results);
        self::assertSame('fails', $results[0]->taskName);
        self::assertSame(TaskStatus::Failed, $results[0]->status);
        self::assertTrue($results[0]->isFailed());
        self::assertSame($error, $results[0]->error);
        self::assertGreaterThanOrEqual(0.0, $results[0]->durationSeconds);
        self::assertSame('succeeds', $results[1]->taskName);
        self::assertSame(TaskStatus::Success, $results[1]->status);
        self::assertSame(1, $calls);
        self::assertCount(1, $logger->records);
        self::assertSame('Scheduled task failed', $logger->records[0]['message']);
        self::assertSame($error, $logger->records[0]['context']['exception']);
    }

    #[Test]
    public function runDueExecutesJobInterfaceAndAwaitsFutureHandlers(): void
    {
        $scheduler = new Scheduler(null, $this->loop);
        $job = new SyncJobFixture();
        $scheduler->add('sync-job', '* * * * *', $job);
        $finished = false;
        $scheduler->add('async', '* * * * *', static function () use (&$finished): Future {
            return async(static function () use (&$finished): void {
                delay(0.01);
                $finished = true;
            });
        });
        $scheduler->add('async-job', '* * * * *', new AsyncJobFixture());

        $results = $this->runInCoroutine(function () use ($scheduler): array {
            return $scheduler->runDue($this->utcTimestamp('2025-06-15 10:00:00'));
        });

        self::assertCount(3, $results);
        foreach ($results as $result) {
            self::assertSame(TaskStatus::Success, $result->status, $result->taskName);
            self::assertNull($result->error);
        }

        self::assertSame(1, $job->calls);
        self::assertTrue($finished);
    }

    #[Test]
    public function withoutOverlappingSkipsLockedTaskAndReleasesLockAfterExecution(): void
    {
        $store = new InMemorySchedulerStore();
        $scheduler = new Scheduler($store, $this->loop);
        $calls = 0;
        $scheduler->add('overlap', '* * * * *', static function () use (&$calls): void {
            $calls++;
        }, null, true, 60);
        $timestamp = $this->utcTimestamp('2025-06-15 10:00:00');

        self::assertTrue($store->acquireLock('overlap', 'other', 60));
        $lockedResults = $scheduler->runDue($timestamp);

        self::assertCount(1, $lockedResults);
        self::assertSame(TaskStatus::Locked, $lockedResults[0]->status);
        self::assertTrue($lockedResults[0]->isLocked());
        self::assertSame(0, $calls);
        self::assertNull($store->lastRun('overlap'));
        self::assertTrue($store->isLocked('overlap'));
        self::assertFalse($store->releaseLock('overlap', 'wrong-owner'));
        self::assertTrue($store->releaseLock('overlap', 'other'));

        $successResults = $scheduler->runDue($timestamp + 60);

        self::assertCount(1, $successResults);
        self::assertTrue($successResults[0]->isSuccess());
        self::assertSame(1, $calls);
        self::assertFalse($store->isLocked('overlap'));

        $scheduler->add('failing-lock', '* * * * *', static function (): void {
            throw new \RuntimeException('locked failure');
        }, null, true, 60);
        $failureResults = $scheduler->runDue($timestamp + 120);

        self::assertCount(2, $failureResults);
        self::assertSame(TaskStatus::Failed, $failureResults[1]->status);
        self::assertFalse($store->isLocked('failing-lock'));
    }

    #[Test]
    public function storeFailuresProduceFailedResults(): void
    {
        $timestamp = $this->utcTimestamp('2025-06-15 10:00:00');

        $lockStore = new ThrowingStore('acquireLock');
        $lockScheduler = new Scheduler($lockStore, $this->loop);
        $called = false;
        $lockScheduler->add('lock-fail', '* * * * *', static function () use (&$called): void {
            $called = true;
        }, null, true);
        $lockResults = $lockScheduler->runDue($timestamp);

        self::assertCount(1, $lockResults);
        self::assertSame(TaskStatus::Failed, $lockResults[0]->status);
        self::assertInstanceOf(SchedulerStoreException::class, $lockResults[0]->error);
        self::assertFalse($called);

        $claimStore = new ThrowingStore('claimRun');
        $claimScheduler = new Scheduler($claimStore, $this->loop);
        $claimScheduler->add('claim-fail', '* * * * *', static function (): void {
        });
        $claimResults = $claimScheduler->runDue($timestamp);

        self::assertCount(1, $claimResults);
        self::assertSame(TaskStatus::Failed, $claimResults[0]->status);
        self::assertInstanceOf(SchedulerStoreException::class, $claimResults[0]->error);
    }

    #[Test]
    public function runDueRespectsTaskAndSchedulerTimezones(): void
    {
        $scheduler = new Scheduler(null, $this->loop);
        $calls = 0;
        $scheduler->add('moscow', '0 9 * * *', static function () use (&$calls): void {
            $calls++;
        }, 'Europe/Moscow');

        $notDue = $scheduler->runDue($this->utcTimestamp('2025-01-01 09:00:00'));
        self::assertSame([], $notDue);

        $due = $scheduler->runDue($this->utcTimestamp('2025-01-01 06:00:00'));
        self::assertCount(1, $due);
        self::assertTrue($due[0]->isSuccess());
        self::assertSame(1, $calls);

        $moscowScheduler = new Scheduler(null, $this->loop, null, null, 'Europe/Moscow');
        $task = $moscowScheduler->everyMinute('default-tz', static function (): void {
        });
        self::assertSame('Europe/Moscow', $task->timezone);
    }

    #[Test]
    public function daemonStopsAfterMaxIterationsAndExecutesTaskOncePerMinute(): void
    {
        $now = $this->utcTimestamp('2025-06-15 10:00:00');
        $scheduler = new Scheduler(
            new InMemorySchedulerStore(),
            $this->loop,
            null,
            static function () use (&$now): int {
                return $now;
            },
        );
        $calls = 0;
        $scheduler->everyMinute('daemon-task', static function () use (&$calls): void {
            $calls++;
        });

        $started = \hrtime(true);
        $scheduler->daemon(new SchedulerOptions(tickIntervalSeconds: 0.01, maxIterations: 2));
        $elapsed = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertSame(1, $calls);
        self::assertFalse($scheduler->isRunning());
        self::assertLessThan(1.0, $elapsed);
        self::assertGreaterThan(0.0, $elapsed);

        $now += 60;
        $scheduler->runLoop(new SchedulerOptions(tickIntervalSeconds: 0.01, maxIterations: 1, runImmediately: true));
        self::assertSame(2, $calls);
        self::assertFalse($scheduler->isRunning());
    }

    #[Test]
    public function daemonStopsAfterMaxRuntimeAndViaStop(): void
    {
        $scheduler = new Scheduler(new InMemorySchedulerStore(), $this->loop);
        $started = \hrtime(true);
        $scheduler->daemon(new SchedulerOptions(
            tickIntervalSeconds: 1.0,
            maxRuntimeSeconds: 0.05,
            runImmediately: false,
        ));
        $elapsed = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertGreaterThanOrEqual(0.04, $elapsed);
        self::assertLessThan(1.0, $elapsed);
        self::assertFalse($scheduler->isRunning());

        $stopScheduler = new Scheduler(
            new InMemorySchedulerStore(),
            $this->loop,
            null,
            fn (): int => $this->utcTimestamp('2025-06-15 10:00:00'),
        );
        $calls = 0;
        $stopScheduler->everyMinute('stop-task', static function () use ($stopScheduler, &$calls): void {
            $calls++;
            $stopScheduler->stop();
        });

        $stopScheduler->daemon(new SchedulerOptions(tickIntervalSeconds: 1.0, runImmediately: true));

        self::assertSame(1, $calls);
        self::assertFalse($stopScheduler->isRunning());
    }

    #[Test]
    public function validatesSchedulerOptions(): void
    {
        $defaults = new SchedulerOptions();
        self::assertSame(1.0, $defaults->tickIntervalSeconds);
        self::assertNull($defaults->maxIterations);
        self::assertNull($defaults->maxRuntimeSeconds);
        self::assertSame(300.0, $defaults->taskTimeoutSeconds);
        self::assertTrue($defaults->runImmediately);

        $invalid = [
            static fn () => new SchedulerOptions(tickIntervalSeconds: 0.0),
            static fn () => new SchedulerOptions(tickIntervalSeconds: -1.0),
            static fn () => new SchedulerOptions(tickIntervalSeconds: INF),
            static fn () => new SchedulerOptions(tickIntervalSeconds: NAN),
            static fn () => new SchedulerOptions(maxIterations: 0),
            static fn () => new SchedulerOptions(maxIterations: -1),
            static fn () => new SchedulerOptions(maxRuntimeSeconds: 0.0),
            static fn () => new SchedulerOptions(maxRuntimeSeconds: -0.5),
            static fn () => new SchedulerOptions(maxRuntimeSeconds: INF),
            static fn () => new SchedulerOptions(maxRuntimeSeconds: NAN),
            static fn () => new SchedulerOptions(taskTimeoutSeconds: 0.0),
            static fn () => new SchedulerOptions(taskTimeoutSeconds: -1.0),
            static fn () => new SchedulerOptions(taskTimeoutSeconds: INF),
            static fn () => new SchedulerOptions(taskTimeoutSeconds: NAN),
        ];

        foreach ($invalid as $factory) {
            try {
                $factory();
                self::fail('Expected invalid scheduler options exception');
            } catch (InvalidSchedulerException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    #[Test]
    public function runDueFailsHungFutureTaskAfterTimeout(): void
    {
        $scheduler = new Scheduler(null, $this->loop);
        $scheduler->add('hung', '* * * * *', static function (): Future {
            return (new Deferred())->getFuture();
        });

        $started = \hrtime(true);
        $results = $this->runInCoroutine(static function () use ($scheduler): array {
            return $scheduler->runDue(null, 0.05);
        });
        $elapsed = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertCount(1, $results);
        self::assertSame(TaskStatus::Failed, $results[0]->status);
        self::assertInstanceOf(TimeoutException::class, $results[0]->error);
        self::assertStringContainsString('hung', $results[0]->error->getMessage());
        self::assertLessThan(1.0, $elapsed);
    }

    #[Test]
    public function daemonRecoversAfterHungTaskTimeoutAndStopsAtMaxIterations(): void
    {
        $scheduler = new Scheduler(null, $this->loop);
        $calls = 0;
        $scheduler->add('hung', '* * * * *', static function () use (&$calls): Future {
            $calls++;

            return (new Deferred())->getFuture();
        });

        $started = \hrtime(true);
        $scheduler->daemon(new SchedulerOptions(
            tickIntervalSeconds: 0.01,
            maxIterations: 2,
            runImmediately: true,
            taskTimeoutSeconds: 0.02,
        ));
        $elapsed = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertSame(1, $calls);
        self::assertFalse($scheduler->isRunning());
        self::assertLessThan(1.0, $elapsed);
    }

    #[Test]
    public function longRunningTaskRenewsOverlapLockUntilCompletion(): void
    {
        $store = new InMemorySchedulerStore();
        $scheduler = new Scheduler($store, $this->loop);
        $completed = false;
        $scheduler->add('long-overlap', '* * * * *', static function () use (&$completed): Future {
            return async(static function () use (&$completed): void {
                delay(2.3);
                $completed = true;
            });
        }, null, true, 2);
        $timestamp = $this->utcTimestamp('2025-06-15 10:00:00');
        $secondOwnerAcquired = null;

        $result = $this->runInCoroutine(function () use ($scheduler, $store, $timestamp, &$secondOwnerAcquired): array {
            $competitor = async(static function () use ($store, &$secondOwnerAcquired): void {
                delay(2.1);
                $secondOwnerAcquired = $store->acquireLock('long-overlap', 'other-owner', 5);
            });

            $results = $scheduler->runDue($timestamp);
            $competitor->await();

            return $results;
        });

        self::assertCount(1, $result);
        self::assertTrue($result[0]->isSuccess());
        self::assertTrue($completed);
        self::assertFalse($secondOwnerAcquired);
        self::assertFalse($store->isLocked('long-overlap'));
    }

    #[Test]
    public function failedLockAcquisitionDoesNotConsumeRunClaim(): void
    {
        $store = new ThrowingStore('acquireLock');
        $scheduler = new Scheduler($store, $this->loop);
        $scheduler->add('claim-not-consumed', '* * * * *', static function (): void {
        }, null, true);
        $timestamp = $this->utcTimestamp('2025-06-15 10:00:00');

        $results = $scheduler->runDue($timestamp);

        self::assertCount(1, $results);
        self::assertSame(TaskStatus::Failed, $results[0]->status);
        self::assertNull($store->lastRun('claim-not-consumed'));
    }

    #[Test]
    public function synchronousTaskExceedingTimeoutIsMarkedFailedAfterReturn(): void
    {
        $scheduler = new Scheduler(null, $this->loop);
        $scheduler->add('blocking', '* * * * *', static function (): void {
            usleep(30_000);
        });
        $timestamp = $this->utcTimestamp('2025-06-15 10:00:00');

        $results = $scheduler->runDue($timestamp, 0.01);

        self::assertCount(1, $results);
        self::assertSame(TaskStatus::Failed, $results[0]->status);
        self::assertInstanceOf(TimeoutException::class, $results[0]->error);
    }

    private function utcTimestamp(string $dateTime): int
    {
        return (new \DateTimeImmutable($dateTime, new \DateTimeZone('UTC')))->getTimestamp();
    }

    /**
     * @param callable(): mixed $callback
     */
    private function runInCoroutine(callable $callback, float $timeout = 2.6): mixed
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

final class SyncJobFixture implements JobInterface
{
    public int $calls = 0;

    public function handle(): void
    {
        $this->calls++;
    }
}

final class AsyncJobFixture implements JobInterface
{
    /**
     * @return Future<void>
     */
    public function handle(): Future
    {
        return async(static function (): void {
            delay(0.005);
        });
    }
}

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}

final class ThrowingStore implements SchedulerStoreInterface
{
    /** @var array<string, int> */
    private array $lastRuns = [];

    /** @var array<string, string> */
    private array $locks = [];

    public function __construct(private readonly string $failOn)
    {
    }

    public function claimRun(string $taskName, int $timestamp): bool
    {
        if ($this->failOn === 'claimRun') {
            throw new SchedulerStoreException('claim failed');
        }

        $this->lastRuns[$taskName] = $timestamp;

        return true;
    }

    public function lastRun(string $taskName): ?int
    {
        return $this->lastRuns[$taskName] ?? null;
    }

    public function clearRun(string $taskName): void
    {
        unset($this->lastRuns[$taskName]);
    }

    public function acquireLock(string $taskName, string $owner, int $ttlSeconds): bool
    {
        unset($ttlSeconds);

        if ($this->failOn === 'acquireLock') {
            throw new SchedulerStoreException('lock failed');
        }

        if (isset($this->locks[$taskName])) {
            return false;
        }

        $this->locks[$taskName] = $owner;

        return true;
    }

    public function releaseLock(string $taskName, string $owner): bool
    {
        if ($this->failOn === 'releaseLock') {
            throw new SchedulerStoreException('unlock failed');
        }

        if (($this->locks[$taskName] ?? null) !== $owner) {
            return false;
        }

        unset($this->locks[$taskName]);

        return true;
    }

    public function isLocked(string $taskName): bool
    {
        return isset($this->locks[$taskName]);
    }
}
