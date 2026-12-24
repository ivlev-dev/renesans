<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

/**
 * @template T
 */
final class Deferred
{
    private const STATE_PENDING = 0;
    private const STATE_FULFILLED = 1;
    private const STATE_REJECTED = 2;

    /** @var \WeakReference<Future<T>>|null */
    private ?\WeakReference $future = null;

    private readonly EventLoop $loop;

    private int $state = self::STATE_PENDING;

    private mixed $result = null;

    private ?\Throwable $error = null;

    /** @var array<int, array{0: Coroutine, 1: ?CancellationToken, 2: ?int}> */
    private array $waiters = [];

    private int $nextWaiterId = 0;

    /** @var list<\Closure(bool, mixed): void> */
    private array $handlers = [];

    /** @var list<\Closure(bool, mixed): void> */
    private array $settleListeners = [];

    private bool $handled = false;

    private bool $reportUnhandled = false;

    private bool $unhandledReported = false;

    private bool $futureAbandoned = false;

    public function __construct(?EventLoop $loop = null)
    {
        $this->loop = $loop ?? (Coroutine::getCurrent()?->getLoop() ?? Loop::get());
    }

    /**
     * @return Future<T>
     */
    public function getFuture(): Future
    {
        $existing = $this->future?->get();

        if ($existing instanceof Future) {
            return $existing;
        }

        $future = new Future($this);
        $this->future = \WeakReference::create($future);
        $this->futureAbandoned = false;

        return $future;
    }

    public function isSettled(): bool
    {
        return $this->state !== self::STATE_PENDING;
    }

    /**
     * @param T $value
     */
    public function resolve(mixed $value = null): void
    {
        if ($this->state !== self::STATE_PENDING) {
            throw new \LogicException('Deferred is already settled');
        }

        $this->state = self::STATE_FULFILLED;
        $this->result = $value;

        if ($this->settleListeners === [] && $this->waiters === [] && $this->handlers === []) {
            return;
        }

        $this->settleInternal(true, $value);
    }

    public function reject(\Throwable $error): void
    {
        if ($this->state !== self::STATE_PENDING) {
            throw new \LogicException('Deferred is already settled');
        }

        $this->state = self::STATE_REJECTED;
        $this->error = $error;

        if ($this->settleListeners !== [] || $this->waiters !== [] || $this->handlers !== []) {
            $this->settleInternal(false, $error);
        }

        $this->reportUnhandledIfAbandoned();
    }

    /**
     * @internal
     */
    public function enableUnhandledReporting(): void
    {
        $this->reportUnhandled = true;
        $this->reportUnhandledIfAbandoned();
    }

    /**
     * @internal
     */
    public function reportsUnhandledErrors(): bool
    {
        return $this->reportUnhandled;
    }

    /**
     * @internal
     */
    public function notifyFutureAbandoned(): void
    {
        $this->futureAbandoned = true;
        $this->reportUnhandledIfAbandoned();
    }

    /**
     * @internal
     */
    public function getLoop(): EventLoop
    {
        return $this->loop;
    }

    /**
     * @internal
     */
    public function isFulfilled(): bool
    {
        return $this->state === self::STATE_FULFILLED;
    }

    /**
     * @internal
     */
    public function isRejected(): bool
    {
        return $this->state === self::STATE_REJECTED;
    }

    /**
     * @internal
     */
    public function getResult(): mixed
    {
        return $this->result;
    }

    /**
     * @internal
     */
    public function getError(): ?\Throwable
    {
        return $this->error;
    }

    /**
     * @internal
     * @param \Closure(bool, mixed): void $listener
     */
    public function onSettleImmediate(\Closure $listener): void
    {
        $this->handled = true;

        if ($this->state === self::STATE_PENDING) {
            $this->settleListeners[] = $listener;
            return;
        }

        $fulfilled = $this->state === self::STATE_FULFILLED;
        $listener($fulfilled, $fulfilled ? $this->result : $this->error);
    }

    /**
     * @internal
     * @param \Closure(bool, mixed): void $handler
     */
    public function whenSettled(\Closure $handler): void
    {
        $this->handled = true;

        if ($this->state === self::STATE_PENDING) {
            $this->handlers[] = $handler;
            return;
        }

        $fulfilled = $this->state === self::STATE_FULFILLED;
        $payload = $fulfilled ? $this->result : $this->error;
        $this->loop->queue(static function () use ($handler, $fulfilled, $payload): void {
            $handler($fulfilled, $payload);
        });
    }

    /**
     * @internal
     */
    public function await(?CancellationToken $token = null): mixed
    {
        $this->handled = true;

        if ($this->state === self::STATE_FULFILLED) {
            return $this->result;
        }

        if ($this->state === self::STATE_REJECTED) {
            throw $this->error ?? new \RuntimeException('Rejected deferred has no error');
        }

        $coroutine = Coroutine::requireCurrent();

        if ($token !== null) {
            $token->throwIfCancelled();
        }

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
            return Coroutine::suspend($onCancel);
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

    private function reportUnhandledIfAbandoned(): void
    {
        if (!$this->reportUnhandled || !$this->futureAbandoned || $this->handled || $this->unhandledReported) {
            return;
        }

        if ($this->state !== self::STATE_REJECTED) {
            return;
        }

        $this->unhandledReported = true;
        $error = $this->error;

        if ($error === null || $error instanceof OperationCancelledException) {
            return;
        }

        $this->loop->queue(static function () use ($error): void {
            throw $error;
        });
    }

    private function settleInternal(bool $fulfilled, mixed $payload): void
    {
        $listeners = $this->settleListeners;
        $this->settleListeners = [];

        foreach ($listeners as $listener) {
            $listener($fulfilled, $payload);
        }

        $waiters = $this->waiters;
        $this->waiters = [];
        $handlers = $this->handlers;
        $this->handlers = [];

        foreach ($waiters as [$coroutine, $token, $tokenId]) {
            if ($token !== null) {
                $token->removeListener($tokenId);
            }

            if ($fulfilled) {
                $coroutine->resume($payload);
            } else {
                $coroutine->resumeWithError($payload);
            }
        }

        if ($handlers === []) {
            return;
        }

        $loop = $this->loop;

        foreach ($handlers as $handler) {
            $loop->queue(static function () use ($handler, $fulfilled, $payload): void {
                $handler($fulfilled, $payload);
            });
        }
    }
}
