<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Internal\WaiterQueue;

final class WaitGroup
{
    private int $count = 0;

    /** @var WaiterQueue */
    private readonly WaiterQueue $waiters;

    private int $nextWaiterId = 0;

    public function __construct()
    {
        $this->waiters = new WaiterQueue();
    }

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

        if ($this->count !== 0 || $this->waiters->isEmpty()) {
            return;
        }

        $waiters = $this->waiters->drain();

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
                $waiter = $this->waiters->get($id);

                if ($waiter === null) {
                    return;
                }

                $this->waiters->remove($id);
                $token->removeListener($waiter[2]);
                $waiter[0]->resumeWithError($token->getCancellationError());
            });
        }

        $this->waiters->push($id, [$coroutine, $token, $tokenId]);

        $onCancel = function () use ($id): void {
            $waiter = $this->waiters->remove($id);

            if ($waiter === null) {
                return;
            }

            if ($waiter[1] !== null) {
                $waiter[1]->removeListener($waiter[2]);
            }
        };

        try {
            Coroutine::suspend($onCancel);
        } finally {
            $waiter = $this->waiters->remove($id);

            if ($waiter !== null && $waiter[1] !== null) {
                $waiter[1]->removeListener($waiter[2]);
            }
        }
    }
}
