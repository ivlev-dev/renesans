<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

use Psr\Log\LoggerInterface;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Exception\TimeoutException;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\SignalWatcher;
use Renesans\EventLoop\Timer;
use Renesans\Scheduler\Exception\InvalidCronExpressionException;
use Renesans\Scheduler\Exception\InvalidSchedulerException;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;
use function Renesans\Coroutine\timeout;

final class Scheduler
{
    public const float DEFAULT_TASK_TIMEOUT_SECONDS = 300.0;
    /** @var array<string, ScheduledTask> */
    private array $tasks = [];

    private readonly SchedulerStoreInterface $store;

    private readonly ?LoggerInterface $logger;

    private readonly ?\Closure $clock;

    private readonly string $timezone;

    private ?Timer $daemonTimer = null;

    private bool $daemonRunning = false;

    private bool $stopRequested = false;

    private bool $tickRunning = false;

    public function __construct(
        ?SchedulerStoreInterface $store = null,
        ?EventLoop $loop = null,
        ?LoggerInterface $logger = null,
        ?callable $clock = null,
        string $timezone = 'UTC',
    ) {
        $this->store = $store ?? new InMemorySchedulerStore($clock);
        $this->loop = $loop ?? Loop::get();
        $this->logger = $logger;
        $this->clock = $clock === null ? null : \Closure::fromCallable($clock);
        $this->timezone = self::validateTimezone($timezone);
    }

    private readonly EventLoop $loop;

    public function add(
        string $name,
        CronExpression|string $expression,
        callable|JobInterface $callback,
        ?string $timezone = null,
        bool $withoutOverlapping = false,
        int $lockTtlSeconds = 300,
    ): ScheduledTask {
        if (isset($this->tasks[$name])) {
            throw new InvalidSchedulerException("Task '{$name}' is already registered");
        }

        if ($timezone !== null) {
            self::validateTimezone($timezone);
        }

        $taskTimezone = $timezone ?? $this->timezone;
        $cron = $expression instanceof CronExpression
            ? $expression
            : new CronExpression($expression, $taskTimezone);
        $task = new ScheduledTask(
            $name,
            $cron,
            $callback,
            $timezone,
            $withoutOverlapping,
            $lockTtlSeconds,
        );

        $this->tasks[$name] = $task;

        return $task;
    }

    public function schedule(
        string $name,
        CronExpression|string $expression,
        callable|JobInterface $callback,
        ?string $timezone = null,
        bool $withoutOverlapping = false,
        int $lockTtlSeconds = 300,
    ): ScheduledTask {
        return $this->add(
            $name,
            $expression,
            $callback,
            $timezone,
            $withoutOverlapping,
            $lockTtlSeconds,
        );
    }

    public function everyMinute(
        string $name,
        callable|JobInterface $callback,
        ?string $timezone = null,
        bool $withoutOverlapping = false,
        int $lockTtlSeconds = 300,
    ): ScheduledTask {
        return $this->add($name, '* * * * *', $callback, $timezone, $withoutOverlapping, $lockTtlSeconds);
    }

    public function everyFiveMinutes(
        string $name,
        callable|JobInterface $callback,
        ?string $timezone = null,
        bool $withoutOverlapping = false,
        int $lockTtlSeconds = 300,
    ): ScheduledTask {
        return $this->add($name, '*/5 * * * *', $callback, $timezone, $withoutOverlapping, $lockTtlSeconds);
    }

    public function hourly(
        string $name,
        callable|JobInterface $callback,
        ?string $timezone = null,
        bool $withoutOverlapping = false,
        int $lockTtlSeconds = 300,
    ): ScheduledTask {
        return $this->add($name, '0 * * * *', $callback, $timezone, $withoutOverlapping, $lockTtlSeconds);
    }

    public function daily(
        string $name,
        callable|JobInterface $callback,
        int $hour = 0,
        int $minute = 0,
        ?string $timezone = null,
        bool $withoutOverlapping = false,
        int $lockTtlSeconds = 300,
    ): ScheduledTask {
        if ($hour < 0 || $hour > 23) {
            throw new InvalidSchedulerException('Hour must be between 0 and 23');
        }

        if ($minute < 0 || $minute > 59) {
            throw new InvalidSchedulerException('Minute must be between 0 and 59');
        }

        return $this->add(
            $name,
            \sprintf('%d %d * * *', $minute, $hour),
            $callback,
            $timezone,
            $withoutOverlapping,
            $lockTtlSeconds,
        );
    }

    /**
     * @return array<string, ScheduledTask>
     */
    public function tasks(): array
    {
        return $this->tasks;
    }

    public function getTask(string $name): ?ScheduledTask
    {
        return $this->tasks[$name] ?? null;
    }

    public function hasTask(string $name): bool
    {
        return isset($this->tasks[$name]);
    }

    public function removeTask(string $name): void
    {
        unset($this->tasks[$name]);
    }

    public function store(): SchedulerStoreInterface
    {
        return $this->store;
    }

    /**
     * @return list<TaskResult>
     */
    public function runDue(?int $now = null, ?float $taskTimeoutSeconds = self::DEFAULT_TASK_TIMEOUT_SECONDS): array
    {
        if ($taskTimeoutSeconds !== null
            && (!\is_finite($taskTimeoutSeconds) || $taskTimeoutSeconds <= 0.0)
        ) {
            throw new InvalidSchedulerException('Task timeout must be a finite positive number');
        }

        $timestamp = $now ?? $this->now();
        $results = [];

        $store = $this->store;
        $logger = $this->logger;

        foreach ($this->tasks as $task) {
            $expression = $task->expression;

            if (!$expression->matches($timestamp, $task->timezone === $expression->timezone() ? null : $task->timezone)) {
                continue;
            }

            $owner = '';
            $locked = false;

            if ($task->withoutOverlapping) {
                $owner = \bin2hex(\random_bytes(16));

                try {
                    if (!$store->acquireLock($task->name, $owner, $task->lockTtlSeconds)) {
                        $results[] = new TaskResult(
                            $task->name,
                            TaskStatus::Locked,
                            $timestamp,
                            0.0,
                        );
                        continue;
                    }

                    $locked = true;
                } catch (\Throwable $error) {
                    $logger?->error('Scheduled task lock acquisition failed', [
                        'task' => $task->name,
                        'exception' => $error,
                    ]);
                    $results[] = new TaskResult(
                        $task->name,
                        TaskStatus::Failed,
                        $timestamp,
                        0.0,
                        $error,
                    );
                    continue;
                }
            }

            try {
                if (!$store->claimRun($task->name, $timestamp)) {
                    if ($locked) {
                        try {
                            $store->releaseLock($task->name, $owner);
                        } catch (\Throwable $error) {
                            $logger?->error('Scheduled task lock release failed', [
                                'task' => $task->name,
                                'exception' => $error,
                            ]);
                        }
                    }

                    $results[] = new TaskResult(
                        $task->name,
                        TaskStatus::Skipped,
                        $timestamp,
                        0.0,
                    );
                    continue;
                }
            } catch (\Throwable $error) {
                if ($locked) {
                    try {
                        $store->releaseLock($task->name, $owner);
                    } catch (\Throwable $releaseError) {
                        $logger?->error('Scheduled task lock release failed', [
                            'task' => $task->name,
                            'exception' => $releaseError,
                        ]);

                        if ($logger === null) {
                            \error_log(sprintf(
                                'Scheduled task lock release failed for "%s": %s: %s',
                                $task->name,
                                $releaseError::class,
                                $releaseError->getMessage(),
                            ));
                        }
                    }
                }

                $logger?->error('Scheduled task run claim failed', [
                    'task' => $task->name,
                    'exception' => $error,
                ]);
                $results[] = new TaskResult(
                    $task->name,
                    TaskStatus::Failed,
                    $timestamp,
                    0.0,
                    $error,
                );
                continue;
            }

            $renewCancellation = null;
            $renewFuture = null;

            if ($locked && $store instanceof SchedulerLockRenewalInterface && Coroutine::getCurrent() !== null) {
                $renewCancellation = new CancellationSource();
                $renewToken = $renewCancellation->getToken();
                $interval = max(0.05, min($task->lockTtlSeconds / 3.0, 5.0));
                $taskName = $task->name;
                $lockTtl = $task->lockTtlSeconds;
                $renewLogger = $logger;
                $renewFuture = async(static function () use (
                    $store,
                    $taskName,
                    $owner,
                    $lockTtl,
                    $interval,
                    $renewToken,
                    $renewLogger,
                ): void {
                    try {
                        while (!$renewToken->isCancelled()) {
                            delay($interval, $renewToken);

                            if (!$store->renewLock($taskName, $owner, $lockTtl)) {
                                return;
                            }
                        }
                    } catch (OperationCancelledException) {
                        $renewFuture = null;
                    } catch (\Throwable $renewError) {
                        $renewLogger?->error('Scheduled task lock renewal failed', [
                            'task' => $taskName,
                            'exception' => $renewError,
                        ]);

                        if ($renewLogger === null) {
                            \error_log(sprintf(
                                'Scheduled task lock renewal failed for "%s": %s: %s',
                                $taskName,
                                $renewError::class,
                                $renewError->getMessage(),
                            ));
                        }
                    }
                });
            }

            $start = \hrtime(true);

            try {
                $this->invoke($task, $taskTimeoutSeconds);
                $duration = (\hrtime(true) - $start) / 1_000_000_000;

                if ($taskTimeoutSeconds !== null && $duration > $taskTimeoutSeconds) {
                    throw new TimeoutException(\sprintf(
                        "Scheduled task '%s' timed out after %.3f seconds",
                        $task->name,
                        $taskTimeoutSeconds,
                    ));
                }

                $results[] = new TaskResult(
                    $task->name,
                    TaskStatus::Success,
                    $timestamp,
                    $duration,
                );
            } catch (\Throwable $error) {
                $duration = (\hrtime(true) - $start) / 1_000_000_000;
                $logger?->error('Scheduled task failed', [
                    'task' => $task->name,
                    'exception' => $error,
                ]);
                $results[] = new TaskResult(
                    $task->name,
                    TaskStatus::Failed,
                    $timestamp,
                    $duration,
                    $error,
                );
            } finally {
                if ($renewCancellation !== null) {
                    try {
                        $renewCancellation->cancel();
                    } catch (\Throwable $cancelError) {
                        $logger?->error('Scheduled task lock renewal cancellation failed', [
                            'task' => $task->name,
                            'exception' => $cancelError,
                        ]);

                        if ($logger === null) {
                            \error_log(sprintf(
                                'Scheduled task lock renewal cancellation failed for "%s": %s: %s',
                                $task->name,
                                $cancelError::class,
                                $cancelError->getMessage(),
                            ));
                        }
                    }
                }

                if ($renewFuture instanceof Future) {
                    try {
                        $renewFuture->await();
                    } catch (OperationCancelledException) {
                        $renewFuture = null;
                    } catch (\Throwable $renewError) {
                        $logger?->error('Scheduled task lock renewal failed', [
                            'task' => $task->name,
                            'exception' => $renewError,
                        ]);

                        if ($logger === null) {
                            \error_log(sprintf(
                                'Scheduled task lock renewal failed for "%s": %s: %s',
                                $task->name,
                                $renewError::class,
                                $renewError->getMessage(),
                            ));
                        }
                    }
                }

                if ($locked) {
                    try {
                        $store->releaseLock($task->name, $owner);
                    } catch (\Throwable $error) {
                        $logger?->error('Scheduled task lock release failed', [
                            'task' => $task->name,
                            'exception' => $error,
                        ]);
                    }
                }
            }
        }

        return $results;
    }

    public function daemon(?SchedulerOptions $options = null): void
    {
        $this->runLoop($options);
    }

    public function runLoop(?SchedulerOptions $options = null): void
    {
        if ($this->daemonRunning) {
            throw new InvalidSchedulerException('Scheduler daemon is already running');
        }

        $options ??= new SchedulerOptions();
        $this->daemonRunning = true;
        $this->stopRequested = false;
        $loop = $this->loop;
        $iterations = 0;

        $tick = function () use (&$iterations, $options): void {
            if ($this->stopRequested || $this->tickRunning) {
                return;
            }

            $this->tickRunning = true;
            $iterations++;
            $currentIteration = $iterations;

            try {
                $coroutine = Coroutine::createOnImmediate($this->loop, function () use ($options, $currentIteration): void {
                    try {
                        $this->runDue(null, $options->taskTimeoutSeconds);
                    } catch (\Throwable $error) {
                        $this->logger?->error('Scheduler tick failed', ['exception' => $error]);
                    } finally {
                        $this->tickRunning = false;

                        if ($this->stopRequested
                            || ($options->maxIterations !== null && $currentIteration >= $options->maxIterations)
                        ) {
                            $this->stopLoop();
                        }
                    }
                });

                if (!$coroutine->isTerminated()) {
                    $coroutine->getFuture()->catch(function (\Throwable $error): void {
                        $this->tickRunning = false;
                        $this->logger?->error('Scheduler tick failed', ['exception' => $error]);
                    });
                }
            } catch (\Throwable $error) {
                $this->tickRunning = false;
                $this->logger?->error('Scheduler tick failed', ['exception' => $error]);
            }
        };

        if ($options->runImmediately) {
            $loop->queue($tick);
        }

        $timer = $loop->repeat($options->tickIntervalSeconds, $tick);
        $this->daemonTimer = $timer;
        $runtimeTimer = null;

        if ($options->maxRuntimeSeconds !== null) {
            $runtimeTimer = $loop->delay($options->maxRuntimeSeconds, function (): void {
                $this->stop();
            });
        }

        $signalWatcher = null;

        if (\function_exists('pcntl_signal') && \defined('SIGINT') && \defined('SIGTERM')) {
            try {
                $signalWatcher = $loop->onSignal([\SIGINT, \SIGTERM], function (): void {
                    $this->stop();
                });
            } catch (\Throwable) {
                $signalWatcher = null;
            }
        }

        try {
            $loop->run();
        } finally {
            $timer->cancel();

            if ($runtimeTimer !== null) {
                $runtimeTimer->cancel();
            }

            if ($signalWatcher instanceof SignalWatcher) {
                $signalWatcher->cancel();
            }

            $this->daemonTimer = null;
            $this->tickRunning = false;
            $this->daemonRunning = false;
            $this->stopRequested = false;
        }
    }

    public function stop(): void
    {
        $this->stopRequested = true;

        if ($this->daemonTimer !== null) {
            $this->daemonTimer->cancel();
            $this->daemonTimer = null;
        }

        if (!$this->tickRunning) {
            $this->stopLoop();
        }
    }

    private function stopLoop(): void
    {
        if ($this->daemonTimer !== null) {
            $this->daemonTimer->cancel();
            $this->daemonTimer = null;
        }

        if ($this->loop->isRunning()) {
            $this->loop->stop();
        }
    }

    public function isRunning(): bool
    {
        return $this->daemonRunning;
    }

    /**
     * Next run timestamp for a single task strictly after $now (or the scheduler clock).
     *
     * @throws InvalidCronExpressionException When the expression has no upcoming run.
     */
    public function nextRunForTask(ScheduledTask $task, ?int $now = null): int
    {
        $timestamp = $now ?? $this->now();
        $timezone = $task->timezone === $task->expression->timezone() ? null : $task->timezone;

        return $task->expression->nextRunTimestampAfter($timestamp, $timezone);
    }

    /**
     * Earliest next run timestamp across all tasks, or null when there are no tasks
     * with an upcoming run.
     */
    public function nextRunAt(?int $now = null): ?int
    {
        $timestamp = $now ?? $this->now();
        $next = null;

        foreach ($this->tasks as $task) {
            try {
                $candidate = $this->nextRunForTask($task, $timestamp);
            } catch (InvalidCronExpressionException) {
                continue;
            }

            if ($next === null || $candidate < $next) {
                $next = $candidate;
            }
        }

        return $next;
    }

    /**
     * Daemon mode that sleeps until the next due minute instead of polling at a fixed interval.
     * Handles SIGINT/SIGTERM and finishes the current tick before stopping gracefully.
     */
    public function work(?SchedulerOptions $options = null): void
    {
        if ($this->daemonRunning) {
            throw new InvalidSchedulerException('Scheduler daemon is already running');
        }

        $options ??= new SchedulerOptions();

        if ($this->tasks === []) {
            return;
        }

        $loop = $this->loop;
        $iterations = 0;
        $timer = null;
        $runtimeTimer = null;
        $signalWatcher = null;
        $scheduleNext = null;

        $this->daemonRunning = true;
        $this->stopRequested = false;
        $this->tickRunning = false;
        $this->daemonTimer = null;

        $runTick = function (\Closure $afterTick) use (&$iterations, $options): void {
            if ($this->stopRequested || $this->tickRunning) {
                return;
            }

            $this->tickRunning = true;
            $iteration = ++$iterations;

            try {
                $coroutine = Coroutine::createOnImmediate(
                    $this->loop,
                    function () use ($options, $iteration, $afterTick): void {
                        try {
                            $this->runDue(null, $options->taskTimeoutSeconds);
                        } catch (\Throwable $error) {
                            $this->logger?->error('Scheduler tick failed', ['exception' => $error]);
                        } finally {
                            $this->tickRunning = false;

                            if (
                                $this->stopRequested
                                || ($options->maxIterations !== null && $iteration >= $options->maxIterations)
                            ) {
                                $this->stopLoop();
                            } else {
                                $afterTick();
                            }
                        }
                    },
                );

                if (!$coroutine->isTerminated()) {
                    $coroutine->getFuture()->catch(function (\Throwable $error): void {
                        $this->tickRunning = false;
                        $this->daemonTimer = null;
                        $this->logger?->error('Scheduler tick failed', ['exception' => $error]);
                    });
                }
            } catch (\Throwable $error) {
                $this->tickRunning = false;
                $this->logger?->error('Scheduler tick failed', ['exception' => $error]);
            }
        };

        $scheduleNext = static function (): void {
        };
        $scheduleNext = function () use (&$scheduleNext, &$timer, $loop, $runTick): void {
            if ($this->stopRequested) {
                $this->stopLoop();

                return;
            }

            $now = $this->now();
            $next = $this->nextRunAt($now);

            if ($next === null) {
                $this->stopRequested = true;
                $this->stopLoop();

                return;
            }

            $delaySeconds = max(0.0, (float) ($next - $now));
            $timer = $loop->delay($delaySeconds, function () use (&$timer, $runTick, $scheduleNext): void {
                $timer = null;
                $this->daemonTimer = null;

                if ($this->stopRequested) {
                    return;
                }

                $runTick($scheduleNext);
            });
            $this->daemonTimer = $timer;
        };

        try {
            if ($options->runImmediately) {
                $loop->queue(function () use ($runTick, $scheduleNext): void {
                    $runTick($scheduleNext);
                });
            } else {
                $scheduleNext();
            }

            if ($options->maxRuntimeSeconds !== null) {
                $runtimeTimer = $loop->delay($options->maxRuntimeSeconds, function (): void {
                    $this->stop();
                });
            }

            if (function_exists('pcntl_signal') && defined('SIGINT') && defined('SIGTERM')) {
                try {
                    $signalWatcher = $loop->onSignal([SIGINT, SIGTERM], function (): void {
                        $this->stop();
                    });
                } catch (\Throwable) {
                    $signalWatcher = null;
                }
            }

            if (!$this->stopRequested) {
                $loop->run();
            }
        } finally {
            if ($timer !== null) {
                $timer->cancel();
            }

            if ($this->daemonTimer !== null) {
                $this->daemonTimer->cancel();
            }

            if ($runtimeTimer !== null) {
                $runtimeTimer->cancel();
            }

            if ($signalWatcher instanceof SignalWatcher) {
                $signalWatcher->cancel();
            }

            $this->daemonTimer = null;
            $this->tickRunning = false;
            $this->daemonRunning = false;
            $this->stopRequested = false;
        }
    }

    private function invoke(ScheduledTask $task, ?float $timeoutSeconds): mixed
    {
        $handler = $task->handler;
        $result = $handler instanceof JobInterface ? $handler->handle() : $handler();

        if ($result instanceof Future) {
            if ($timeoutSeconds === null) {
                return $result->await();
            }

            return timeout(
                $result,
                $timeoutSeconds,
                \sprintf("Scheduled task '%s' timed out after %.3f seconds", $task->name, $timeoutSeconds),
            )->await();
        }

        return $result;
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return \time();
        }

        $value = ($this->clock)();

        if (!\is_int($value)) {
            throw new InvalidSchedulerException('Scheduler clock must return an integer timestamp');
        }

        return $value;
    }

    private static function validateTimezone(string $timezone): string
    {
        if (\trim($timezone) === '') {
            throw new InvalidSchedulerException('Timezone must not be empty');
        }

        try {
            new \DateTimeZone($timezone);
        } catch (\Throwable $error) {
            throw new InvalidSchedulerException("Invalid timezone '{$timezone}'", 0, $error);
        }

        return $timezone;
    }
}
