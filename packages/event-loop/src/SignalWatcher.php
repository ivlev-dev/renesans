<?php

declare(strict_types=1);

namespace Renesans\EventLoop;

use Renesans\EventLoop\Internal\SignalState;

final class SignalWatcher
{
    /**
     * @internal
     */
    public function __construct(
        private readonly EventLoop $loop,
        private readonly SignalState $state,
    ) {
    }

    public function cancel(): void
    {
        $this->loop->cancelSignalState($this->state);
    }

    public function isActive(): bool
    {
        return $this->state->active;
    }

    /**
     * @return list<int>
     */
    public function getSignals(): array
    {
        return $this->state->signals;
    }
}
