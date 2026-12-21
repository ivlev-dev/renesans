<?php

declare(strict_types=1);

namespace Renesans\Queue;

/**
 * Optional driver capability for retrying failed (dead-letter) jobs.
 */
interface FailedJobRetryInterface
{
    /**
     * Move a failed job (or all failed jobs of the queue) back to its queue.
     *
     * @return int Number of jobs moved back to the queue.
     */
    public function retryFailed(string $queue, ?string $id = null): int;
}
