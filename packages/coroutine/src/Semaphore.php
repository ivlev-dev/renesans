<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Internal\WaiterQueue;

final class Semaphore
{
    private readonly int $maxPermits;

    private int $available;

    /** @var WaiterQueue */
    private readonly WaiterQueue $waiters;

    /** @var array<int, int> */
    private array $granted = [];

    private int $nextWaiterId = 0;

    public function __construct(int $permits)
    {
        if ($permits < 0) {
            throw new \InvalidArgumentException('Semaphore permits must not be negative');
        }

        $this->maxPermits = $permits;
        $this->available = $permits;
        $this->waiters = new WaiterQueue();
    }

    public function getAvailable(): int
    {
        return $this->available;
    }

    public function getMaxPermits(): int
    {
        return $this->maxPermits;
    }

    public function tryAcquire(int $permits = 1): bool
    {
        $this->validateRequest($permits);

        if (!$this->waiters->isEmpty() || $this->available < $permits) {
            return false;
        }

        $this->available -= $permits;

        return true;
    }

    public function acquire(int $permits = 1, ?CancellationToken $token = null): void
    {
        $this->validateRequest($permits);

        if ($token !== null) {
            $token->throwIfCancelled();
        }

        if ($this->waiters->isEmpty() && $this->available >= $permits) {
            $this->available -= $permits;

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
                $token->removeListener($waiter[3]);
                $this->wake();
                $waiter[0]->resumeWithError($token->getCancellationError());
            });
        }

        $this->waiters->push($id, [$coroutine, $permits, $token, $tokenId]);

        $onCancel = function (?\Throwable $reason = null) use ($id): void {
            $waiter = $this->waiters->remove($id);

            if ($waiter !== null) {
                if ($waiter[2] !== null) {
                    $waiter[2]->removeListener($waiter[3]);
                }

                $this->wake();

                return;
            }

            if (isset($this->granted[$id])) {
                $this->available += $this->granted[$id];
                unset($this->granted[$id]);
                $this->wake();
            }
        };

        try {
            Coroutine::suspend($onCancel);
        } finally {
            unset($this->granted[$id]);
            $waiter = $this->waiters->remove($id);

            if ($waiter !== null && $waiter[2] !== null) {
                $waiter[2]->removeListener($waiter[3]);
            }
        }
    }

    public function release(int $permits = 1): void
    {
        if ($permits <= 0) {
            throw new \InvalidArgumentException('Permits must be positive');
        }

        if ($this->available + $permits > $this->maxPermits) {
            throw new \LogicException('Cannot release more permits than the maximum');
        }

        $this->available += $permits;
        $this->wake();
    }

    private function validateRequest(int $permits): void
    {
        if ($permits <= 0) {
            throw new \InvalidArgumentException('Permits must be positive');
        }

        if ($permits > $this->maxPermits) {
            throw new \InvalidArgumentException('Permits exceed the maximum');
        }
    }

    private function wake(): void
    {
        while (true) {
            $entry = $this->waiters->peek();

            if ($entry === null) {
                return;
            }

            [$key, $waiter] = $entry;

            if ($waiter[1] > $this->available) {
                return;
            }

            $this->waiters->pop();

            if ($waiter[2] !== null) {
                $waiter[2]->removeListener($waiter[3]);
            }

            $this->available -= $waiter[1];
            $this->granted[$key] = $waiter[1];
            $waiter[0]->resume(null);
        }
    }
}
