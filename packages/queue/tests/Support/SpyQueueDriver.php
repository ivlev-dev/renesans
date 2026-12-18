<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests\Support;

use Renesans\Queue\FailedJob;
use Renesans\Queue\QueueDriverInterface;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\ReservedJob;

final class SpyQueueDriver implements QueueDriverInterface
{
    public int $reserveCalls = 0;

    public int $ackCalls = 0;

    public int $releaseCalls = 0;

    public int $failCalls = 0;

    public ?\Throwable $ackError = null;

    public ?\Throwable $releaseError = null;

    public ?\Throwable $failError = null;

    public function __construct(
        private readonly QueueDriverInterface $inner,
    ) {
    }

    public function push(QueueMessage $message): string
    {
        return $this->inner->push($message);
    }

    public function reserve(string $queue, int $now, int $visibilityTimeout): ?ReservedJob
    {
        $this->reserveCalls++;

        return $this->inner->reserve($queue, $now, $visibilityTimeout);
    }

    public function ack(QueueMessage $message): void
    {
        $this->ackCalls++;

        if ($this->ackError !== null) {
            throw $this->ackError;
        }

        $this->inner->ack($message);
    }

    public function release(QueueMessage $message, int $delaySeconds, int $now): void
    {
        $this->releaseCalls++;

        if ($this->releaseError !== null) {
            throw $this->releaseError;
        }

        $this->inner->release($message, $delaySeconds, $now);
    }

    public function fail(
        QueueMessage $message,
        int $now,
        ?string $errorClass = null,
        ?string $errorMessage = null,
    ): void {
        $this->failCalls++;

        if ($this->failError !== null) {
            throw $this->failError;
        }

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
