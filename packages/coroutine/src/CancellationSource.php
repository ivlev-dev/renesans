<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Internal\CancellationState;

final class CancellationSource
{
    private readonly CancellationState $state;

    private ?CancellationToken $token = null;

    public function __construct()
    {
        $this->state = new CancellationState();
    }

    public function getToken(): CancellationToken
    {
        return $this->token ??= new CancellationToken($this->state);
    }

    public function isCancelled(): bool
    {
        return $this->state->cancelled;
    }

    public function cancel(?\Throwable $reason = null): void
    {
        if ($this->state->cancelled) {
            return;
        }

        $this->state->cancelled = true;
        $this->state->reason = $reason;
        $callbacks = $this->state->callbacks;
        $this->state->callbacks = [];
        $first = null;

        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (\Throwable $error) {
                $first ??= $error;
            }
        }

        if ($first !== null) {
            throw $first;
        }
    }
}
