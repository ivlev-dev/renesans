<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

final class Semaphore
{
    private readonly int $maxPermits;

    private int $available;

    /** @var array<int, array{0: Coroutine, 1: int, 2: ?CancellationToken, 3: ?int}> */
    private array $waiters = [];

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

        if ($this->waiters !== [] || $this->available < $permits) {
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

        if ($this->waiters === [] && $this->available >= $permits) {
            $this->available -= $permits;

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
                $token->removeListener($waiter[3]);
                $this->wake();
                $waiter[0]->resumeWithError($token->getCancellationError());
            });
        }

        $this->waiters[$id] = [$coroutine, $permits, $token, $tokenId];

        $onCancel = function () use ($id): void {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->waiters[$id]);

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
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->waiters[$id]);

                if ($waiter[2] !== null) {
                    $waiter[2]->removeListener($waiter[3]);
                }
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
        while ($this->waiters !== []) {
            $key = \array_key_first($this->waiters);
            $waiter = $this->waiters[$key];

            if ($waiter[1] > $this->available) {
                return;
            }

            unset($this->waiters[$key]);

            if ($waiter[2] !== null) {
                $waiter[2]->removeListener($waiter[3]);
            }

            $this->available -= $waiter[1];
            $this->granted[$key] = $waiter[1];
            $waiter[0]->resume(null);
        }
    }
}
