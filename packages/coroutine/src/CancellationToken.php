<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Internal\CancellationMarker;
use Renesans\Coroutine\Internal\CancellationState;

final class CancellationToken
{
    /**
     * @internal
     */
    public function __construct(
        private readonly CancellationState $state,
    ) {
    }

    public function isCancelled(): bool
    {
        return $this->state->cancelled;
    }

    public function getReason(): ?\Throwable
    {
        return $this->state->reason;
    }

    public function throwIfCancelled(): void
    {
        if ($this->state->cancelled) {
            throw $this->getCancellationError();
        }
    }

    /**
     * Registers a synchronous callback invoked when cancelled. Callbacks are invoked
     * in registration order; if a callback throws, the remaining callbacks are still
     * invoked and the first exception is rethrown afterwards. If the token is already
     * cancelled the callback is invoked immediately.
     *
     * @param callable(): void $callback
     */
    public function onCancel(callable $callback): void
    {
        if ($this->state->cancelled) {
            $callback();
            return;
        }

        $this->state->callbacks[++$this->state->nextId] = $callback instanceof \Closure
            ? $callback
            : \Closure::fromCallable($callback);
    }

    /**
     * @internal
     * @param callable(): void $callback
     */
    public function addListener(callable $callback): ?int
    {
        if ($this->state->cancelled) {
            return null;
        }

        $id = ++$this->state->nextId;
        $this->state->callbacks[$id] = $callback instanceof \Closure
            ? $callback
            : \Closure::fromCallable($callback);

        return $id;
    }

    /**
     * @internal
     */
    public function removeListener(?int $id): void
    {
        if ($id !== null) {
            unset($this->state->callbacks[$id]);
        }
    }

    /**
     * @internal
     */
    public function getCancellationError(): \Throwable
    {
        $error = $this->state->reason ?? new OperationCancelledException('Operation cancelled');
        CancellationMarker::mark($error);

        return $error;
    }
}
