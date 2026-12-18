<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

final class Mutex
{
    private bool $locked = false;

    private ?Coroutine $owner = null;

    /** @var array<int, array{0: Coroutine, 1: ?CancellationToken, 2: ?int}> */
    private array $waiters = [];

    private int $nextWaiterId = 0;

    public function isLocked(): bool
    {
        return $this->locked;
    }

    public function tryLock(): bool
    {
        if ($this->locked) {
            return false;
        }

        $this->locked = true;
        $this->owner = Coroutine::getCurrent();

        return true;
    }

    public function lock(?CancellationToken $token = null): void
    {
        if ($token !== null) {
            $token->throwIfCancelled();
        }

        $current = Coroutine::getCurrent();

        if ($this->locked) {
            if ($current === null) {
                throw new \LogicException('Cannot wait for a mutex outside of a coroutine');
            }

            if ($this->owner === $current) {
                throw new \LogicException('Mutex is not reentrant');
            }
        } else {
            $this->locked = true;
            $this->owner = $current;

            return;
        }

        $coroutine = $current;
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

        $onCancel = function () use ($id, $coroutine): void {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->waiters[$id]);

                if ($waiter[1] !== null) {
                    $waiter[1]->removeListener($waiter[2]);
                }

                return;
            }

            if ($this->locked && $this->owner === $coroutine) {
                $this->releaseOwnership();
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

    public function unlock(): void
    {
        if (!$this->locked) {
            throw new \LogicException('Mutex is not locked');
        }

        $current = Coroutine::getCurrent();

        if ($this->owner !== $current) {
            throw new \LogicException('Mutex is not owned by the current coroutine');
        }

        $this->releaseOwnership();
    }

    public function synchronized(callable $callback, ?CancellationToken $token = null): mixed
    {
        $this->lock($token);

        try {
            return $callback();
        } finally {
            $this->unlock();
        }
    }

    private function releaseOwnership(): void
    {
        $this->locked = false;
        $this->owner = null;

        if ($this->waiters === []) {
            return;
        }

        $key = \array_key_first($this->waiters);
        $waiter = $this->waiters[$key];
        unset($this->waiters[$key]);

        if ($waiter[1] !== null) {
            $waiter[1]->removeListener($waiter[2]);
        }

        $this->locked = true;
        $this->owner = $waiter[0];
        $waiter[0]->resume(null);
    }
}
