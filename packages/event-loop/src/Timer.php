<?php

declare(strict_types=1);

namespace Renesans\EventLoop;

use Renesans\EventLoop\Internal\TimerQueue;

final class Timer
{
    /**
     * @internal
     */
    public function __construct(
        private TimerQueue $queue,
        private int $id,
    ) {
    }

    public function cancel(): void
    {
        $this->queue->cancel($this->id);
    }

    public function isActive(): bool
    {
        return $this->queue->isActive($this->id);
    }

    /**
     * @internal
     */
    public function getId(): int
    {
        return $this->id;
    }
}
