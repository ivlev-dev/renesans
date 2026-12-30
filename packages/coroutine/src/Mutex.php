<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Internal\WaiterQueue;

final class Mutex
{
    private bool $locked = false;

    private ?Coroutine $owner = null;

    /** @var WaiterQueue */
    private readonly WaiterQueue $waiters;

    private int $nextWaiterId = 0;

    public function __construct()
    {
        $this->waiters = new WaiterQueue();
    }

    public function isLocked(): bool
    {
        return $this->locked;
    }

    public function tryLock(): bool
    {
        if ($this->locked) {
            return false;
        }

        $this->acquireOwnership(Coroutine::getCurrent());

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
            $this->acquireOwnership($current);

            return;
        }

        $coroutine = $current;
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

        $onCancel = function (?\Throwable $reason = null) use ($id, $coroutine): void {
            $waiter = $this->waiters->remove($id);

            if ($waiter !== null) {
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
            $waiter = $this->waiters->remove($id);

            if ($waiter !== null && $waiter[1] !== null) {
                $waiter[1]->removeListener($waiter[2]);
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

    private function acquireOwnership(?Coroutine $owner): void
    {
        $this->locked = true;
        $this->owner = $owner;

        if ($owner !== null) {
            $ownerId = \spl_object_id($owner);
            $weak = \WeakReference::create($this);
            $owner->onComplete(static function () use ($weak, $ownerId): void {
                $mutex = $weak->get();

                if ($mutex instanceof self && $mutex->owner !== null && \spl_object_id($mutex->owner) === $ownerId) {
                    $mutex->releaseOwnership();
                }
            });
        }
    }

    private function releaseOwnership(): void
    {
        $this->locked = false;
        $this->owner = null;

        $entry = $this->waiters->pop();

        if ($entry === null) {
            return;
        }

        $waiter = $entry[1];

        if ($waiter[1] !== null) {
            $waiter[1]->removeListener($waiter[2]);
        }

        $this->acquireOwnership($waiter[0]);
        $waiter[0]->resume(null);
    }
}
