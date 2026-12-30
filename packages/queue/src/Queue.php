<?php

declare(strict_types=1);

namespace Renesans\Queue;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Renesans\Queue\Exception\InvalidJobException;
use Renesans\Queue\Exception\QueueException;

final class Queue
{
    private readonly QueueOptions $options;

    private readonly JobSerializerInterface $serializer;

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly QueueDriverInterface $driver,
        private readonly JobHandlerResolverInterface $resolver,
        ?QueueOptions $options = null,
        ?JobSerializerInterface $serializer = null,
        ?ClockInterface $clock = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->options = $options ?? new QueueOptions();
        $this->serializer = $serializer ?? new DefaultJobSerializer();
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function push(
        string|callable|JobInterface $job,
        array $payload = [],
        string $queue = 'default',
        int $delaySeconds = 0,
        ?int $maxAttempts = null,
        ?float $timeout = null,
        ?string $uniqueId = null,
    ): string {
        if ($job instanceof JobInterface) {
            $jobClass = $job::class;
            $jobPayload = $payload === [] ? $job->payload() : $payload;
        } elseif (is_string($job)) {
            $jobClass = trim($job);
            $jobPayload = $payload;

            if ($jobClass === '') {
                throw new InvalidJobException('Job class must not be empty');
            }
        } elseif (is_callable($job)) {
            if (!$this->resolver instanceof HandlerRegistry) {
                throw new InvalidJobException('Callable jobs require a HandlerRegistry resolver');
            }

            $resolvedName = $this->resolver->nameFor($job);

            if ($resolvedName === null) {
                throw new InvalidJobException('Callable job is not registered in HandlerRegistry');
            }

            $jobClass = $resolvedName;
            $jobPayload = $payload;
        } else {
            throw new InvalidJobException('Unsupported job type');
        }

        if ($queue === '') {
            $queueName = $this->options->defaultQueue;
        } else {
            if (trim($queue) === '') {
                throw new InvalidJobException('Queue name must not be empty');
            }

            $queueName = $queue;
        }

        if ($delaySeconds < 0) {
            throw new InvalidJobException('Job delay must not be negative');
        }

        $attempts = $maxAttempts ?? $this->options->maxAttempts;

        if ($attempts < 1) {
            throw new InvalidJobException('Job max attempts must be at least 1');
        }

        if ($timeout !== null && (!is_finite($timeout) || $timeout <= 0.0)) {
            throw new InvalidJobException('Job timeout must be a positive finite number');
        }

        if ($uniqueId !== null && trim($uniqueId) === '') {
            throw new InvalidJobException('Job unique id must not be empty');
        }

        if ($uniqueId !== null) {
            $uniqueId = trim($uniqueId);
        }

        $this->serializer->encodePayload($jobPayload);

        $now = $this->clock->now();
        $message = new QueueMessage(
            id: QueueMessage::generateId(),
            queue: $queueName,
            jobClass: $jobClass,
            payload: $jobPayload,
            attempts: 0,
            maxAttempts: $attempts,
            availableAt: $now + $delaySeconds,
            createdAt: $now,
            timeout: $timeout,
            uniqueId: $uniqueId,
        );

        return $this->driver->push($message);
    }

    public function dispatch(JobInterface $job, ?string $queue = null): string
    {
        return $this->push(
            $job,
            $job->payload(),
            $queue ?? $this->options->defaultQueue,
        );
    }

    public function worker(
        ?WorkerOptions $workerOptions = null,
        ?LoggerInterface $logger = null,
        ?callable $onJobProcessed = null,
        ?callable $onJobFailed = null,
    ): Worker {
        return new Worker(
            $this->driver,
            $this->resolver,
            $this->options,
            $logger ?? $this->logger,
            $this->clock,
            $workerOptions,
            $onJobProcessed,
            $onJobFailed,
        );
    }

    public function work(string $queue = 'default', int $maxJobs = 0, ?WorkerOptions $workerOptions = null): int
    {
        if ($maxJobs < 0) {
            throw new InvalidArgumentException('Max jobs must not be negative');
        }

        $worker = $this->worker($workerOptions);

        return $worker->run($queue, $maxJobs > 0 ? $maxJobs : ($workerOptions->maxJobs ?? 0));
    }

    public function size(string $queue = 'default'): int
    {
        return $this->driver->size($queue);
    }

    /**
     * @return list<FailedJob>
     */
    public function failedJobs(string $queue = 'default', ?int $limit = null): array
    {
        return $this->driver->failedJobs($queue, $limit);
    }

    public function clear(string $queue = 'default'): void
    {
        $this->driver->clear($queue);
    }

    public function purgeFailed(string $queue = 'default'): int
    {
        return $this->driver->purgeFailed($queue);
    }

    public function retryFailed(string $queue = 'default', ?string $id = null): int
    {
        if (!$this->driver instanceof FailedJobRetryInterface) {
            throw new QueueException('Queue driver does not support retrying failed jobs');
        }

        return $this->driver->retryFailed($queue, $id);
    }

    public function driver(): QueueDriverInterface
    {
        return $this->driver;
    }

    public function resolver(): JobHandlerResolverInterface
    {
        return $this->resolver;
    }

    public function options(): QueueOptions
    {
        return $this->options;
    }

    public function serializer(): JobSerializerInterface
    {
        return $this->serializer;
    }

    public function clock(): ClockInterface
    {
        return $this->clock;
    }
}
