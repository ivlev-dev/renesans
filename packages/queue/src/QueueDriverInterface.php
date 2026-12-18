<?php

declare(strict_types=1);

namespace Renesans\Queue;

interface QueueDriverInterface
{
    public function push(QueueMessage $message): string;

    public function reserve(string $queue, int $now, int $visibilityTimeout): ?ReservedJob;

    public function ack(QueueMessage $message): void;

    public function release(QueueMessage $message, int $delaySeconds, int $now): void;

    public function fail(
        QueueMessage $message,
        int $now,
        ?string $errorClass = null,
        ?string $errorMessage = null,
    ): void;

    public function delete(QueueMessage $message): void;

    public function size(string $queue): int;

    public function clear(string $queue): void;

    /**
     * @return list<FailedJob>
     */
    public function failedJobs(string $queue, ?int $limit = null): array;

    public function purgeFailed(string $queue): int;
}
