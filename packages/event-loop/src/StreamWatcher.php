<?php

declare(strict_types=1);

namespace Renesans\EventLoop;

use Renesans\EventLoop\Internal\StreamState;

final class StreamWatcher
{
    /**
     * @internal
     */
    public function __construct(
        private readonly EventLoop $loop,
        private readonly StreamState $state,
    ) {
    }

    public function cancel(): void
    {
        $this->loop->cancelStreamState($this->state);
    }

    /**
     * @internal
     * @param callable(\Throwable|null): void|null $handler
     */
    public function setCancelHandler(?callable $handler): void
    {
        $this->state->cancelHandler = $handler === null ? null : \Closure::fromCallable($handler);
    }

    public function isActive(): bool
    {
        return $this->state->active && \is_resource($this->state->stream) && $this->state->watcher?->isActive() === true;
    }

    /**
     * @return resource
     */
    public function getStream(): mixed
    {
        return $this->state->stream;
    }

    public function isReadable(): bool
    {
        return $this->state->onReadable !== null;
    }

    public function isWritable(): bool
    {
        return $this->state->onWritable !== null;
    }

    public function isOneShot(): bool
    {
        return $this->state->oneShot;
    }
}
