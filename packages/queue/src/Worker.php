<?php

declare(strict_types=1);

namespace Renesans\Queue;

use Psr\Log\LoggerInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Exception\TimeoutException;
use Renesans\Coroutine\Future;
use Renesans\Queue\Exception\IsolatedHandlerException;
use Renesans\Queue\Exception\QueueException;
use Renesans\Queue\Internal\IsolatedHandlerExecutor;
use Renesans\Queue\Internal\LeaseRenewer;

use function Renesans\Coroutine\delay;
use function Renesans\Coroutine\timeout;

class Worker
{
    private readonly QueueOptions $options;

    private readonly ClockInterface $clock;

    private readonly WorkerOptions $workerOptions;

    /**
     * @var (\Closure(JobResult): void)|null
     */
    private readonly ?\Closure $onJobProcessed;

    /**
     * @var (\Closure(JobResult): void)|null
     */
    private readonly ?\Closure $onJobFailed;

    private bool $stopRequested = false;

    private ?string $stopReason = null;

    private int $handledCount = 0;

    private bool $isolationUnavailableWarned = false;

    private readonly IsolatedHandlerExecutor $isolation;

    public function __construct(
        private readonly QueueDriverInterface $driver,
        private readonly JobHandlerResolverInterface $resolver,
        ?QueueOptions $options = null,
        private readonly ?LoggerInterface $logger = null,
        ?ClockInterface $clock = null,
        ?WorkerOptions $workerOptions = null,
        ?callable $onJobProcessed = null,
        ?callable $onJobFailed = null,
    ) {
        $this->options = $options ?? new QueueOptions();
        $this->clock = $clock ?? new SystemClock();
        $this->workerOptions = $workerOptions ?? new WorkerOptions();
        $this->onJobProcessed = $onJobProcessed === null ? null : \Closure::fromCallable($onJobProcessed);
        $this->onJobFailed = $onJobFailed === null ? null : \Closure::fromCallable($onJobFailed);
        $this->isolation = new IsolatedHandlerExecutor();
    }

    public function run(string $queue = 'default', int $maxJobs = 0, ?float $sleepSeconds = null): int
    {
        if (trim($queue) === '') {
            throw new QueueException('Queue name must not be empty');
        }

        if ($maxJobs < 0) {
            throw new QueueException('Max jobs must not be negative');
        }

        $effectiveMaxJobs = $maxJobs > 0 ? $maxJobs : $this->workerOptions->maxJobs;
        $effectiveSleep = $sleepSeconds ?? $this->workerOptions->sleepSeconds;

        if (!is_finite($effectiveSleep) || $effectiveSleep < 0.0) {
            throw new QueueException('Sleep seconds must be a non-negative finite number');
        }

        $workerOptions = $this->workerOptions;
        $maxTime = $workerOptions->maxTime;
        $memoryLimitBytes = $workerOptions->memoryLimitBytes;
        $visibilityTimeout = $workerOptions->visibilityTimeout ?? $this->options->visibilityTimeout;
        $startedAt = hrtime(true) / 1_000_000_000;
        $handledCount = 0;
        $this->stopRequested = false;
        $this->stopReason = null;
        $this->handledCount = 0;
        $this->isolationUnavailableWarned = false;

        while (true) {
            LeaseRenewer::dispatchPending();

            if ($this->shouldStop()) {
                $this->stopReason = 'stopped';

                break;
            }

            if ($effectiveMaxJobs > 0 && $handledCount >= $effectiveMaxJobs) {
                $this->stopReason = 'max_jobs';

                break;
            }

            if ($maxTime !== null && (hrtime(true) / 1_000_000_000 - $startedAt) >= $maxTime) {
                $this->stopReason = 'max_time';

                break;
            }

            if ($memoryLimitBytes > 0 && memory_get_usage(true) >= $memoryLimitBytes) {
                $this->stopReason = 'memory_limit';

                break;
            }

            try {
                $reserved = $this->reserveNext($queue, $visibilityTimeout);
            } catch (\Throwable $error) {
                if ($this->logger !== null) {
                    $this->logger->error('Queue job reservation failed', [
                        'queue' => $queue,
                        'error_class' => $error::class,
                        'error' => $error->getMessage(),
                    ]);
                }

                $sleep = min(5.0, max($effectiveSleep, 0.1));

                if ($maxTime !== null) {
                    $remaining = $maxTime - (hrtime(true) / 1_000_000_000 - $startedAt);

                    if ($remaining <= 0.0) {
                        $this->stopReason = 'max_time';

                        break;
                    }

                    $sleep = min($sleep, $remaining);
                }

                $this->sleep($sleep);

                continue;
            }

            if ($reserved === null) {
                if ($workerOptions->stopWhenEmpty) {
                    $this->stopReason = 'empty';

                    break;
                }

                $sleep = $effectiveSleep;

                if ($maxTime !== null) {
                    $remaining = $maxTime - (hrtime(true) / 1_000_000_000 - $startedAt);

                    if ($remaining <= 0.0) {
                        $this->stopReason = 'max_time';

                        break;
                    }

                    $sleep = min($sleep, $remaining);
                }

                if ($sleep > 0.0) {
                    $this->sleep($sleep);
                } elseif (Coroutine::getCurrent() !== null) {
                    delay(0.0);
                }

                continue;
            }

            $this->process($reserved, $visibilityTimeout);
            $handledCount++;
            $this->handledCount = $handledCount;
        }

        $this->handledCount = $handledCount;

        return $handledCount;
    }

    public function work(Queue $queue, ?WorkerOptions $options = null, string $queueName = 'default'): int
    {
        return $queue->work($queueName, ($options->maxJobs ?? null) ?? $this->workerOptions->maxJobs, $options);
    }

    private function shouldStop(): bool
    {
        return $this->stopRequested;
    }

    public function stop(): void
    {
        $this->stopRequested = true;
    }

    public function requestStop(): void
    {
        $this->stopRequested = true;
    }

    public function isStopRequested(): bool
    {
        return $this->stopRequested;
    }

    public function getStopReason(): ?string
    {
        return $this->stopReason;
    }

    public function getProcessedCount(): int
    {
        return $this->handledCount;
    }

    public function getOptions(): WorkerOptions
    {
        return $this->workerOptions;
    }

    private function process(ReservedJob $reserved, int $visibilityTimeout): void
    {
        $message = $reserved->message;
        $startedAt = hrtime(true);
        $attempts = $reserved->attempts;
        $leaseRenewer = $this->startLeaseRenewal($reserved, $visibilityTimeout);
        $error = null;

        try {
            $handler = $this->resolver->resolve($message->jobClass);
            $result = $this->executeHandler($handler, $message);
            $timeoutSeconds = $message->timeout;

            if ($result instanceof Future) {
                if ($timeoutSeconds !== null) {
                    $result = timeout(
                        $result,
                        $timeoutSeconds,
                        sprintf('Queue job "%s" timed out after %.3f seconds', $message->id, $timeoutSeconds),
                    );
                }

                $result->await();
            } elseif ($timeoutSeconds !== null) {
                $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;

                if ($elapsed > $timeoutSeconds) {
                    throw new TimeoutException(
                        sprintf('Queue job "%s" timed out after %.3f seconds', $message->id, $timeoutSeconds),
                    );
                }
            }
        } catch (\Throwable $caught) {
            $error = $caught;
        } finally {
            $leaseRenewer?->stop();
        }

        if ($error !== null) {
            $this->handleFailure($reserved, $error, $startedAt);

            return;
        }

        $duration = (hrtime(true) - $startedAt) / 1_000_000_000;

        try {
            $this->driver->ack($message);
        } catch (\Throwable $error) {
            if ($this->logger !== null) {
                $this->logError('Queue job acknowledgement failed', $message, [
                    'error_class' => $error::class,
                    'error' => $error->getMessage(),
                ]);
            }

            $jobResult = new JobResult(
                id: $message->id,
                queue: $message->queue,
                jobClass: $message->jobClass,
                status: JobStatus::Failed,
                attempts: $attempts,
                duration: $duration,
                errorClass: $error::class,
                errorMessage: $error->getMessage(),
            );
            $this->notifyFailed($jobResult);

            return;
        }

        $jobResult = new JobResult(
            id: $message->id,
            queue: $message->queue,
            jobClass: $message->jobClass,
            status: JobStatus::Done,
            attempts: $attempts,
            duration: $duration,
        );

        if ($this->logger !== null) {
            $this->logInfo('Queue job processed', $message, [
                'attempts' => $attempts,
                'duration' => $duration,
            ]);
        }

        $this->notifyProcessed($jobResult);
    }

    private function reserveNext(string $queue, int $visibilityTimeout): ?ReservedJob
    {
        $reserveTimeout = (float) $this->options->reserveTimeout;

        if (Coroutine::getCurrent() === null) {
            $startedAt = hrtime(true);
            $reserved = $this->driver->reserve($queue, $this->clock->now(), $visibilityTimeout);

            if (
                $reserveTimeout > 0.0
                && $reserved !== null
                && (hrtime(true) - $startedAt) / 1_000_000_000 > $reserveTimeout
            ) {
                $this->releaseTimedOutReservation($reserved);

                throw new TimeoutException(
                    sprintf('Queue reserve timed out after %d seconds', $this->options->reserveTimeout),
                );
            }

            return $reserved;
        }

        if ($reserveTimeout <= 0.0) {
            return $this->driver->reserve($queue, $this->clock->now(), $visibilityTimeout);
        }

        $driver = $this->driver;
        $clock = $this->clock;
        $coroutine = Coroutine::create(static fn (): ?ReservedJob => $driver->reserve(
            $queue,
            $clock->now(),
            $visibilityTimeout,
        ));
        $sourceFuture = $coroutine->getFuture();

        try {
            return timeout(
                $sourceFuture,
                $reserveTimeout,
                sprintf('Queue reserve timed out after %d seconds', $this->options->reserveTimeout),
            )->await();
        } catch (TimeoutException $error) {
            $coroutine->cancel($error);
            $lateReservation = null;

            try {
                $lateReservation = $sourceFuture->await();
            } catch (OperationCancelledException) {
                $lateReservation = null;
            } catch (\Throwable $lateError) {
                if ($this->logger !== null) {
                    $this->logger->error('Queue reserve failed after timeout', [
                        'queue' => $queue,
                        'error_class' => $lateError::class,
                        'error' => $lateError->getMessage(),
                    ]);
                } else {
                    \error_log(sprintf(
                        'Queue reserve failed after timeout on "%s": %s: %s',
                        $queue,
                        $lateError::class,
                        $lateError->getMessage(),
                    ));
                }
            }

            if ($lateReservation instanceof ReservedJob) {
                $this->releaseTimedOutReservation($lateReservation);
            }

            throw $error;
        }
    }

    private function releaseTimedOutReservation(ReservedJob $reserved): void
    {
        try {
            $this->driver->release($reserved->message, 0, $this->clock->now());
        } catch (\Throwable $error) {
            if ($this->logger !== null) {
                $this->logError('Queue timed out reservation release failed', $reserved->message, [
                    'error_class' => $error::class,
                    'error' => $error->getMessage(),
                ]);
            } else {
                \error_log(sprintf(
                    'Queue timed out reservation release failed for job "%s": %s',
                    $reserved->message->id,
                    $error->getMessage(),
                ));
            }
        }
    }

    private function startLeaseRenewal(ReservedJob $reserved, int $visibilityTimeout): ?LeaseRenewer
    {
        if (!$this->driver instanceof QueueLeaseRenewalInterface) {
            return null;
        }

        if ($this->driver instanceof InMemoryQueueDriver && Coroutine::getCurrent() === null) {
            return null;
        }

        $renewer = new LeaseRenewer(
            $this->driver,
            $reserved->message,
            $this->clock,
            $visibilityTimeout,
            function (\Throwable $error) use ($reserved): void {
                if ($this->logger !== null) {
                    $this->logError('Queue job lease renewal failed', $reserved->message, [
                        'error_class' => $error::class,
                        'error' => $error->getMessage(),
                    ]);
                }
            },
        );
        $renewer->start();

        return $renewer;
    }

    private function executeHandler(JobHandlerInterface|callable $handler, QueueMessage $message): mixed
    {
        if ($this->requiresIsolation($handler, $message)) {
            if (IsolatedHandlerExecutor::isAvailable()) {
                $this->isolation->execute($handler, $message->payload, $message);

                return null;
            }

            $this->warnIsolationUnavailable($message);
        }

        if ($handler instanceof JobHandlerInterface) {
            return $handler->handle($message->payload, $message);
        }

        return $handler($message->payload, $message);
    }

    private function requiresIsolation(JobHandlerInterface|callable $handler, QueueMessage $message): bool
    {
        if ($handler instanceof IsolatedJobHandlerInterface) {
            return true;
        }

        return $this->resolver instanceof HandlerRegistry && $this->resolver->isIsolated($message->jobClass);
    }

    private function warnIsolationUnavailable(QueueMessage $message): void
    {
        if ($this->isolationUnavailableWarned) {
            return;
        }

        $this->isolationUnavailableWarned = true;
        $warning = 'Queue handler isolation requires the pcntl extension; executing handler inline';

        if ($this->logger !== null) {
            $this->logWarning($warning, $message, [
                'reason' => 'pcntl_unavailable',
            ]);

            return;
        }

        trigger_error($warning, E_USER_WARNING);
    }

    private function handleFailure(ReservedJob $reserved, \Throwable $error, int $startedAt): void
    {
        $message = $reserved->message;
        $attempts = $reserved->attempts;
        $duration = (hrtime(true) - $startedAt) / 1_000_000_000;
        $errorClass = $error instanceof IsolatedHandlerException ? $error->errorClass() : $error::class;
        $errorMessage = $error instanceof IsolatedHandlerException ? $error->errorMessage() : $error->getMessage();

        if ($attempts < $message->maxAttempts) {
            $delaySeconds = $this->options->retryBackoffFor($attempts);
            $status = JobStatus::Released;

            try {
                $this->driver->release($message, $delaySeconds, $this->clock->now());
            } catch (\Throwable $releaseError) {
                $status = JobStatus::Failed;

                if ($this->logger !== null) {
                    $this->logError('Queue job release failed', $message, [
                        'error_class' => $releaseError::class,
                        'error' => $releaseError->getMessage(),
                    ]);
                }
            }

            $jobResult = new JobResult(
                id: $message->id,
                queue: $message->queue,
                jobClass: $message->jobClass,
                status: $status,
                attempts: $attempts,
                duration: $duration,
                errorClass: $errorClass,
                errorMessage: $errorMessage,
            );

            if ($this->logger !== null) {
                $this->logWarning('Queue job failed and will be retried', $message, [
                    'attempts' => $attempts,
                    'max_attempts' => $message->maxAttempts,
                    'delay' => $delaySeconds,
                    'error_class' => $errorClass,
                    'error' => $errorMessage,
                ]);
            }

            $this->notifyFailed($jobResult);

            return;
        }

        $status = JobStatus::DeadLetter;

        try {
            $this->driver->fail($message, $this->clock->now(), $errorClass, $errorMessage);
        } catch (\Throwable $failError) {
            $status = JobStatus::Failed;

            if ($this->logger !== null) {
                $this->logError('Queue job dead-lettering failed', $message, [
                    'error_class' => $failError::class,
                    'error' => $failError->getMessage(),
                ]);
            }
        }

        $jobResult = new JobResult(
            id: $message->id,
            queue: $message->queue,
            jobClass: $message->jobClass,
            status: $status,
            attempts: $attempts,
            duration: $duration,
            errorClass: $errorClass,
            errorMessage: $errorMessage,
        );

        if ($this->logger !== null) {
            $this->logError('Queue job moved to dead-letter storage', $message, [
                'attempts' => $attempts,
                'max_attempts' => $message->maxAttempts,
                'error_class' => $errorClass,
                'error' => $errorMessage,
            ]);
        }

        $this->notifyFailed($jobResult);
    }

    private function sleep(float $seconds): void
    {
        if (Coroutine::getCurrent() !== null) {
            delay($seconds);

            return;
        }

        usleep((int) ($seconds * 1_000_000));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logInfo(string $message, QueueMessage $job, array $context): void
    {
        $this->logger?->info($message, $this->logContext($job, $context));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logWarning(string $message, QueueMessage $job, array $context): void
    {
        $this->logger?->warning($message, $this->logContext($job, $context));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logError(string $message, QueueMessage $job, array $context): void
    {
        $this->logger?->error($message, $this->logContext($job, $context));
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function logContext(QueueMessage $job, array $context): array
    {
        $label = $this->resolver instanceof HandlerRegistry ? $this->resolver->label($job->jobClass) : null;

        return array_merge([
            'job_id' => $job->id,
            'queue' => $job->queue,
            'job' => $job->jobClass,
            'handler_label' => $label ?? $job->jobClass,
        ], $context);
    }

    private function notifyProcessed(JobResult $result): void
    {
        if ($this->onJobProcessed === null) {
            return;
        }

        try {
            ($this->onJobProcessed)($result);
        } catch (\Throwable) {
            // Worker callback failure must not break the job processing loop.
        }
    }

    private function notifyFailed(JobResult $result): void
    {
        if ($this->onJobFailed === null) {
            return;
        }

        try {
            ($this->onJobFailed)($result);
        } catch (\Throwable) {
            // Worker callback failure must not break the job processing loop.
        }
    }
}
