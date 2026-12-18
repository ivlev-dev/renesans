<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Exception\ChannelClosedException;

/**
 * @template T
 */
final class Channel
{
    private readonly int $capacity;

    private bool $closed = false;

    /** @var array<int, mixed> */
    private array $buffer = [];

    private int $head = 0;

    private int $size = 0;

    /** @var array<int, array{0: Coroutine, 1: mixed, 2: ?CancellationToken, 3: ?int}> */
    private array $sendWaiters = [];

    /** @var array<int, array{0: Coroutine, 1: ?CancellationToken, 2: ?int}> */
    private array $receiveWaiters = [];

    private int $nextWaiterId = 0;

    public function __construct(int $capacity = 0)
    {
        if ($capacity < 0) {
            throw new \InvalidArgumentException('Channel capacity must not be negative');
        }

        $this->capacity = $capacity;
    }

    public function capacity(): int
    {
        return $this->capacity;
    }

    public function length(): int
    {
        return $this->size;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function trySend(mixed $value): bool
    {
        if ($this->closed) {
            throw new ChannelClosedException('Channel is closed');
        }

        if ($this->capacity === 0) {
            if ($this->receiveWaiters === []) {
                return false;
            }

            $waiter = $this->popReceiver();
            $waiter[0]->resume($value);

            return true;
        }

        if ($this->size >= $this->capacity) {
            return false;
        }

        if ($this->receiveWaiters !== []) {
            $waiter = $this->popReceiver();
            $waiter[0]->resume($value);

            return true;
        }

        $this->buffer[] = $value;
        $this->size++;

        return true;
    }

    public function tryReceive(mixed &$value): bool
    {
        if ($this->size > 0) {
            $value = $this->popBuffer();
            $this->refillFromSender();

            return true;
        }

        if ($this->sendWaiters !== []) {
            $waiter = $this->popSender();
            $value = $waiter[1];
            $waiter[0]->resume(null);

            return true;
        }

        if ($this->closed) {
            throw new ChannelClosedException('Channel is closed');
        }

        return false;
    }

    public function send(mixed $value, ?CancellationToken $token = null): void
    {
        if ($this->closed) {
            throw new ChannelClosedException('Channel is closed');
        }

        if ($token !== null) {
            $token->throwIfCancelled();
        }

        if ($this->capacity === 0) {
            if ($this->receiveWaiters !== []) {
                $waiter = $this->popReceiver();
                $waiter[0]->resume($value);

                return;
            }
        } elseif ($this->size < $this->capacity) {
            if ($this->receiveWaiters !== []) {
                $waiter = $this->popReceiver();
                $waiter[0]->resume($value);

                return;
            }

            $this->buffer[] = $value;
            $this->size++;

            return;
        }

        $coroutine = Coroutine::requireCurrent();
        $id = ++$this->nextWaiterId;
        $tokenId = null;

        if ($token !== null) {
            $tokenId = $token->addListener(function () use ($id, $token): void {
                $waiter = $this->sendWaiters[$id] ?? null;

                if ($waiter === null) {
                    return;
                }

                unset($this->sendWaiters[$id]);
                $token->removeListener($waiter[3]);
                $waiter[0]->resumeWithError($token->getCancellationError());
            });
        }

        $this->sendWaiters[$id] = [$coroutine, $value, $token, $tokenId];

        $onCancel = function () use ($id): void {
            $waiter = $this->sendWaiters[$id] ?? null;

            if ($waiter === null) {
                return;
            }

            unset($this->sendWaiters[$id]);

            if ($waiter[2] !== null) {
                $waiter[2]->removeListener($waiter[3]);
            }
        };

        try {
            Coroutine::suspend($onCancel);
        } finally {
            $waiter = $this->sendWaiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->sendWaiters[$id]);

                if ($waiter[2] !== null) {
                    $waiter[2]->removeListener($waiter[3]);
                }
            }
        }
    }

    public function receive(?CancellationToken $token = null): mixed
    {
        if ($token !== null) {
            $token->throwIfCancelled();
        }

        if ($this->size > 0) {
            $value = $this->popBuffer();
            $this->refillFromSender();

            return $value;
        }

        if ($this->sendWaiters !== []) {
            $waiter = $this->popSender();
            $value = $waiter[1];
            $waiter[0]->resume(null);

            return $value;
        }

        if ($this->closed) {
            throw new ChannelClosedException('Channel is closed');
        }

        $coroutine = Coroutine::requireCurrent();
        $id = ++$this->nextWaiterId;
        $tokenId = null;

        if ($token !== null) {
            $tokenId = $token->addListener(function () use ($id, $token): void {
                $waiter = $this->receiveWaiters[$id] ?? null;

                if ($waiter === null) {
                    return;
                }

                unset($this->receiveWaiters[$id]);
                $token->removeListener($waiter[2]);
                $waiter[0]->resumeWithError($token->getCancellationError());
            });
        }

        $this->receiveWaiters[$id] = [$coroutine, $token, $tokenId];

        $onCancel = function () use ($id): void {
            $waiter = $this->receiveWaiters[$id] ?? null;

            if ($waiter === null) {
                return;
            }

            unset($this->receiveWaiters[$id]);

            if ($waiter[1] !== null) {
                $waiter[1]->removeListener($waiter[2]);
            }
        };

        try {
            return Coroutine::suspend($onCancel);
        } finally {
            $waiter = $this->receiveWaiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->receiveWaiters[$id]);

                if ($waiter[1] !== null) {
                    $waiter[1]->removeListener($waiter[2]);
                }
            }
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        $senders = $this->sendWaiters;
        $this->sendWaiters = [];

        foreach ($senders as $waiter) {
            if ($waiter[2] !== null) {
                $waiter[2]->removeListener($waiter[3]);
            }

            $waiter[0]->resumeWithError(new ChannelClosedException('Channel is closed'));
        }

        $receivers = $this->receiveWaiters;
        $this->receiveWaiters = [];

        foreach ($receivers as $waiter) {
            if ($waiter[1] !== null) {
                $waiter[1]->removeListener($waiter[2]);
            }

            $waiter[0]->resumeWithError(new ChannelClosedException('Channel is closed'));
        }
    }

    private function popBuffer(): mixed
    {
        $value = $this->buffer[$this->head];
        unset($this->buffer[$this->head]);
        $this->head++;
        $this->size--;

        if ($this->size === 0) {
            $this->buffer = [];
            $this->head = 0;
        }

        return $value;
    }

    /**
     * @return array{0: Coroutine, 1: mixed, 2: ?CancellationToken, 3: ?int}
     */
    private function popSender(): array
    {
        $key = \array_key_first($this->sendWaiters);
        if ($key === null) {
            throw new \LogicException('No sender waiters');
        }

        $waiter = $this->sendWaiters[$key];
        unset($this->sendWaiters[$key]);

        if ($waiter[2] !== null) {
            $waiter[2]->removeListener($waiter[3]);
        }

        return $waiter;
    }

    /**
     * @return array{0: Coroutine, 1: ?CancellationToken, 2: ?int}
     */
    private function popReceiver(): array
    {
        $key = \array_key_first($this->receiveWaiters);
        if ($key === null) {
            throw new \LogicException('No receiver waiters');
        }

        $waiter = $this->receiveWaiters[$key];
        unset($this->receiveWaiters[$key]);

        if ($waiter[1] !== null) {
            $waiter[1]->removeListener($waiter[2]);
        }

        return $waiter;
    }

    private function refillFromSender(): void
    {
        if ($this->capacity === 0 || $this->sendWaiters === [] || $this->size >= $this->capacity) {
            return;
        }

        $waiter = $this->popSender();
        $this->buffer[] = $waiter[1];
        $this->size++;
        $waiter[0]->resume(null);
    }
}
