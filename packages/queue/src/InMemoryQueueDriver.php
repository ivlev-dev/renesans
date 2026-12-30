<?php

declare(strict_types=1);

namespace Renesans\Queue;

use InvalidArgumentException;
use Renesans\Queue\Exception\QueueDriverException;

final class InMemoryQueueDriver implements QueueDriverInterface, FailedJobRetryInterface, QueueLeaseRenewalInterface
{
    private readonly QueueOptions $options;

    private readonly ClockInterface $clock;

    /**
     * @var array<string, array<string, array{QueueMessage, int}>>
     */
    private array $queues = [];

    /**
     * @var array<string, list<FailedJob>>
     */
    private array $failed = [];

    public function __construct(?QueueOptions $options = null, ?ClockInterface $clock = null)
    {
        $this->options = $options ?? new QueueOptions();
        $this->clock = $clock ?? new SystemClock();
    }

    public function push(QueueMessage $message): string
    {
        $queue = $message->queue;

        if (isset($this->queues[$queue][$message->id])) {
            throw new QueueDriverException(sprintf('Job "%s" already exists in queue "%s"', $message->id, $queue));
        }

        if ($message->uniqueId !== null && isset($this->queues[$queue])) {
            foreach ($this->queues[$queue] as $existingId => [$existing]) {
                if ($existing->uniqueId === $message->uniqueId) {
                    return (string) $existingId;
                }
            }
        }

        $stored = $message->reservationToken === null ? $message : $message->withReservationToken(null);
        $this->queues[$queue][$message->id] = [$stored, 0];

        return $message->id;
    }

    public function reserve(string $queue, int $now, int $visibilityTimeout): ?ReservedJob
    {
        if ($visibilityTimeout < 1) {
            throw new InvalidArgumentException('Visibility timeout must be at least 1 second');
        }

        if (!isset($this->queues[$queue])) {
            return null;
        }

        $entries = &$this->queues[$queue];

        foreach ($entries as $id => $entry) {
            $message = $entry[0];

            if ($message->availableAt > $now) {
                continue;
            }

            if ($message->reservationToken !== null && $entry[1] > $now) {
                continue;
            }

            $token = bin2hex(random_bytes(16));
            $attempts = $message->attempts + 1;
            $reservedUntil = $now + $visibilityTimeout;
            $updated = new QueueMessage(
                id: $message->id,
                queue: $message->queue,
                jobClass: $message->jobClass,
                payload: $message->payload,
                attempts: $attempts,
                maxAttempts: $message->maxAttempts,
                availableAt: $message->availableAt,
                createdAt: $message->createdAt,
                timeout: $message->timeout,
                uniqueId: $message->uniqueId,
                reservationToken: $token,
                metadata: $message->metadata,
            );
            $entries[$id] = [$updated, $reservedUntil];

            return new ReservedJob($updated, $token, $reservedUntil, $attempts);
        }

        return null;
    }

    public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
    {
        if ($visibilityTimeout < 1) {
            throw new InvalidArgumentException('Visibility timeout must be at least 1 second');
        }

        $this->requireReservation($message);
        $until = $now + $visibilityTimeout;
        $this->queues[$message->queue][$message->id][1] = $until;

        return $until;
    }

    public function ack(QueueMessage $message): void
    {
        $this->requireReservation($message);
        unset($this->queues[$message->queue][$message->id]);
    }

    public function release(QueueMessage $message, int $delaySeconds, int $now): void
    {
        if ($delaySeconds < 0) {
            throw new InvalidArgumentException('Release delay must not be negative');
        }

        $entry = $this->requireReservation($message);
        $stored = $entry[0];
        $updated = new QueueMessage(
            id: $stored->id,
            queue: $stored->queue,
            jobClass: $stored->jobClass,
            payload: $stored->payload,
            attempts: $stored->attempts,
            maxAttempts: $stored->maxAttempts,
            availableAt: $now + $delaySeconds,
            createdAt: $stored->createdAt,
            timeout: $stored->timeout,
            uniqueId: $stored->uniqueId,
            reservationToken: null,
            metadata: $stored->metadata,
        );
        $this->queues[$message->queue][$message->id] = [$updated, 0];
    }

    public function fail(
        QueueMessage $message,
        int $now,
        ?string $errorClass = null,
        ?string $errorMessage = null,
    ): void {
        $entry = $this->requireReservation($message);
        unset($this->queues[$message->queue][$message->id]);

        $failedJob = FailedJob::fromMessage($entry[0], $now, $errorClass, $errorMessage);
        $this->failed[$this->options->deadLetterQueue($message->queue)][] = $failedJob;
    }

    public function delete(QueueMessage $message): void
    {
        if (!isset($this->queues[$message->queue][$message->id])) {
            return;
        }

        if ($message->reservationToken !== null) {
            $this->requireReservation($message);
        }

        unset($this->queues[$message->queue][$message->id]);
    }

    public function size(string $queue): int
    {
        return count($this->queues[$queue] ?? []);
    }

    public function clear(string $queue): void
    {
        unset($this->queues[$queue]);
    }

    public function failedJobs(string $queue, ?int $limit = null): array
    {
        if ($limit !== null && $limit < 0) {
            throw new InvalidArgumentException('Limit must not be negative');
        }

        $original = $this->options->originalQueue($queue);
        $jobs = $this->failed[$this->options->deadLetterQueue($original)] ?? [];

        if ($limit === null) {
            return $jobs;
        }

        return array_slice($jobs, 0, $limit);
    }

    public function purgeFailed(string $queue): int
    {
        $key = $this->options->deadLetterQueue($this->options->originalQueue($queue));
        $count = count($this->failed[$key] ?? []);
        unset($this->failed[$key]);

        return $count;
    }

    public function retryFailed(string $queue, ?string $id = null): int
    {
        if ($id !== null && trim($id) === '') {
            throw new InvalidArgumentException('Failed job id must not be empty');
        }

        $key = $this->options->deadLetterQueue($this->options->originalQueue($queue));
        $failed = $this->failed[$key] ?? [];

        if ($failed === []) {
            return 0;
        }

        $remaining = [];
        $retried = 0;

        foreach ($failed as $job) {
            if ($id !== null && $job->id !== $id) {
                $remaining[] = $job;
                continue;
            }

            $targetQueue = $this->options->originalQueue($job->queue);
            $message = new QueueMessage(
                id: $job->id,
                queue: $targetQueue,
                jobClass: $job->jobClass,
                payload: $job->payload,
                attempts: 0,
                maxAttempts: $job->maxAttempts,
                availableAt: $this->clock->now(),
                createdAt: $job->createdAt > 0 ? $job->createdAt : time(),
            );
            $this->queues[$targetQueue][$message->id] = [$message, 0];
            $retried++;
        }

        if ($remaining === []) {
            unset($this->failed[$key]);
        } else {
            $this->failed[$key] = $remaining;
        }

        return $retried;
    }

    /**
     * @return array{QueueMessage, int}
     */
    private function requireReservation(QueueMessage $message): array
    {
        $entry = $this->queues[$message->queue][$message->id] ?? null;

        if ($entry === null) {
            throw new QueueDriverException(sprintf('Job "%s" is not reserved or does not exist', $message->id));
        }

        $token = $entry[0]->reservationToken;

        if ($token === null || $token !== $message->reservationToken) {
            throw new QueueDriverException(sprintf('Reservation token mismatch for job "%s"', $message->id));
        }

        return $entry;
    }

    public function clock(): ClockInterface
    {
        return $this->clock;
    }

    public function now(): int
    {
        return $this->clock->now();
    }
}
