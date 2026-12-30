<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Internal\CancellationMarker;
use Renesans\Coroutine\Internal\WaiterQueue;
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

    /** @var WaiterQueue */
    private readonly WaiterQueue $waiters;

    private int $nextWaiterId = 0;

    /** @var array<int, \Closure(bool, mixed): void> */
    private array $handlers = [];

    private int $nextHandlerId = 0;

    /** @var list<\Closure(bool, mixed): void> */
    private array $settleListeners = [];

    private bool $handled = false;

    private bool $reportUnhandled = false;

    private bool $unhandledReported = false;

    private bool $futureAbandoned = false;

    public function __construct(?EventLoop $loop = null)
    {
        $this->loop = $loop ?? (Coroutine::getCurrent()?->getLoop() ?? Loop::get());
        $this->waiters = new WaiterQueue();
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

        if ($this->settleListeners === [] && $this->waiters->isEmpty() && $this->handlers === []) {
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

        if ($this->settleListeners !== [] || !$this->waiters->isEmpty() || $this->handlers !== []) {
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
    public function markHandled(): void
    {
        $this->handled = true;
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
    public function whenSettled(\Closure $handler): int
    {
        $this->handled = true;

        if ($this->state === self::STATE_PENDING) {
            $id = ++$this->nextHandlerId;
            $this->handlers[$id] = $handler;

            return $id;
        }

        $fulfilled = $this->state === self::STATE_FULFILLED;
        $payload = $fulfilled ? $this->result : $this->error;
        $this->loop->queue(static function () use ($handler, $fulfilled, $payload): void {
            $handler($fulfilled, $payload);
        });

        return 0;
    }

    /**
     * @internal
     */
    public function unsubscribeHandler(int $id): void
    {
        if ($id > 0) {
            unset($this->handlers[$id]);
        }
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
            return Coroutine::suspend($onCancel);
        } finally {
            $waiter = $this->waiters->remove($id);

            if ($waiter !== null && $waiter[1] !== null) {
                $waiter[1]->removeListener($waiter[2]);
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

        if ($error === null || $error instanceof OperationCancelledException || CancellationMarker::isCancellation($error)) {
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
        $listenerError = null;

        foreach ($listeners as $listener) {
            try {
                $listener($fulfilled, $payload);
            } catch (\Throwable $error) {
                $listenerError ??= $error;
            }
        }

        $waiters = $this->waiters->drain();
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

        if ($handlers !== []) {
            $loop = $this->loop;

            foreach ($handlers as $handler) {
                $loop->queue(static function () use ($handler, $fulfilled, $payload): void {
                    $handler($fulfilled, $payload);
                });
            }
        }

        if ($listenerError !== null) {
            $this->loop->queue(static function () use ($listenerError): void {
                throw $listenerError;
            });
        }
    }
}
