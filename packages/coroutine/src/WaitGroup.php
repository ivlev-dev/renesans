<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

final class WaitGroup
{
    private int $count = 0;

    /** @var array<int, array{0: Coroutine, 1: ?CancellationToken, 2: ?int}> */
    private array $waiters = [];

    private int $nextWaiterId = 0;

    public function getCount(): int
    {
        return $this->count;
    }

    public function add(int $delta = 1): void
    {
        if ($delta <= 0) {
            throw new \InvalidArgumentException('WaitGroup delta must be positive');
        }

        $this->count += $delta;
    }

    public function done(): void
    {
        if ($this->count === 0) {
            throw new \LogicException('WaitGroup counter is already zero');
        }

        $this->count--;

        if ($this->count !== 0 || $this->waiters === []) {
            return;
        }

        $waiters = $this->waiters;
        $this->waiters = [];

        foreach ($waiters as $waiter) {
            if ($waiter[1] !== null) {
                $waiter[1]->removeListener($waiter[2]);
            }

            $waiter[0]->resume(null);
        }
    }

    public function wait(?CancellationToken $token = null): void
    {
        if ($token !== null) {
            $token->throwIfCancelled();
        }

        if ($this->count === 0) {
            return;
        }

        $coroutine = Coroutine::requireCurrent();
        $id = ++$this->nextWaiterId;
        $tokenId = null;

        if ($token !== null) {
            $tokenId = $token->addListener(function () use ($id, $token): void {
                $waiter = $this->waiters[$id] ?? null;

                if ($waiter === null) {
                    return;
                }

                unset($this->waiters[$id]);
                $token->removeListener($waiter[2]);
                $waiter[0]->resumeWithError($token->getCancellationError());
            });
        }

        $this->waiters[$id] = [$coroutine, $token, $tokenId];

        $onCancel = function () use ($id): void {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter === null) {
                return;
            }

            unset($this->waiters[$id]);

            if ($waiter[1] !== null) {
                $waiter[1]->removeListener($waiter[2]);
            }
        };

        try {
            Coroutine::suspend($onCancel);
        } finally {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->waiters[$id]);

                if ($waiter[1] !== null) {
                    $waiter[1]->removeListener($waiter[2]);
                }
            }
        }
    }
}
