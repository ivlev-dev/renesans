<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Internal\CancellationMarker;
use Renesans\Coroutine\Internal\CoroutineContext;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

final class Coroutine
{
    private static int $nextId = 0;

    private readonly int $id;

    /** @var Deferred<mixed> */
    private readonly Deferred $deferred;

    /** @var Future<mixed> */
    private readonly Future $future;

    /** @var \Fiber<null, mixed, mixed, mixed> */
    private readonly \Fiber $fiber;

    private bool $started = false;

    private bool $suspended = false;

    private bool $terminated = false;

    private bool $cancelledBeforeStart = false;

    private bool $reportUnhandled = false;

    private ?\Closure $onCancel = null;

    private bool $resumeScheduled = false;

    private ?\Closure $yieldCallback = null;

    private ?\Closure $resumeSelfCallback = null;

    private bool $resumeThrow = false;

    private mixed $resumeValue = null;

    private ?\Throwable $resumeError = null;

    private ?\Throwable $cancelPendingError = null;

    private bool $completionFulfilled = false;

    private mixed $completionValue = null;

    /** @var list<\Closure(bool, mixed): void> */
    private array $completionCallbacks = [];

    /**
     * @internal
     */
    public function __construct(
        private readonly EventLoop $loop,
        callable $callback,
        mixed ...$args,
    ) {
        $this->id = ++self::$nextId;
        $closure = $callback instanceof \Closure ? $callback : \Closure::fromCallable($callback);
        $this->deferred = new Deferred($loop);
        $this->future = new Future($this->deferred);
        $this->fiber = new \Fiber(static function () use ($closure, $args, $loop): mixed {
            return Loop::scoped($loop, $closure, ...$args);
        });
        CoroutineContext::bind($this->fiber, $this);
    }

    public static function create(callable $callback, mixed ...$args): self
    {
        $current = CoroutineContext::current();
        $loop = $current !== null ? $current->loop : Loop::get();

        return self::createOn($loop, $callback, ...$args);
    }

    /**
     * @internal
     */
    public static function createOn(EventLoop $loop, callable $callback, mixed ...$args): self
    {
        $coroutine = new self($loop, $callback, ...$args);
        $loop->queueClosure($coroutine->start(...));

        return $coroutine;
    }

    /**
     * @internal
     */
    public static function createOnImmediate(EventLoop $loop, callable $callback, mixed ...$args): self
    {
        $coroutine = new self($loop, $callback, ...$args);
        $coroutine->start();

        return $coroutine;
    }

    public static function getCurrent(): ?self
    {
        return CoroutineContext::current();
    }

    public static function getCurrentId(): ?int
    {
        return CoroutineContext::current()?->id;
    }

    /**
     * @internal
     */
    public static function requireCurrent(): self
    {
        return CoroutineContext::current() ?? throw new \LogicException('Operation must be called inside a coroutine');
    }

    /**
     * @internal
     * @param (callable(): void)|null $onCancel
     */
    public static function suspend(?callable $onCancel = null): mixed
    {
        $current = self::requireCurrent();

        if ($onCancel === null) {
            return $current->suspendInternal(null);
        }

        return $current->suspendInternal($onCancel instanceof \Closure ? $onCancel : \Closure::fromCallable($onCancel));
    }

    /**
     * @internal
     */
    public function forwardUnhandledErrorsToLoop(): void
    {
        $this->reportUnhandled = true;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function isRunning(): bool
    {
        return CoroutineContext::current() === $this;
    }

    public function isSuspended(): bool
    {
        return $this->suspended;
    }

    public function isTerminated(): bool
    {
        return $this->terminated;
    }

    public function getLoop(): EventLoop
    {
        return $this->loop;
    }

    /**
     * @return Future<mixed>
     */
    public function getFuture(): Future
    {
        return $this->future;
    }

    /**
     * @internal
     * @param callable(bool, mixed): void $callback
     */
    public function onComplete(callable $callback): void
    {
        $closure = \Closure::fromCallable($callback);

        if ($this->terminated) {
            $closure($this->completionFulfilled, $this->completionValue);

            return;
        }

        $this->completionCallbacks[] = $closure;
    }

    public function cancel(?\Throwable $reason = null): void
    {
        if ($this->terminated) {
            return;
        }

        $error = new OperationCancelledException(
            $reason?->getMessage() ?? 'Coroutine cancelled',
            0,
            $reason,
        );

        if (!$this->started) {
            $this->cancelledBeforeStart = true;
            $this->cancelPendingError = $error;
            $this->finishRejected($error);
            return;
        }

        if (CoroutineContext::current() === $this) {
            $this->cancelPendingError = $error;
            throw $error;
        }

        if ($this->suspended) {
            $this->cancelPendingError = $error;
            $onCancel = $this->onCancel;
            $this->onCancel = null;

            if ($onCancel !== null) {
                try {
                    $onCancel($error);
                } catch (\Throwable) {
                    // Исключение в onCancel не должно ломать процесс отмены корутины.
                }
            }

            $this->scheduleResume(true, $error);
        }
    }

    /**
     * @internal
     */
    public function resume(mixed $value = null): void
    {
        $this->scheduleResume(false, $value);
    }

    /**
     * @internal
     */
    public function resumeDirect(mixed $value = null): bool
    {
        if (CoroutineContext::current() !== null || $this->terminated || !$this->suspended || $this->resumeScheduled) {
            $this->scheduleResume(false, $value);

            return false;
        }

        $this->executeResume(false, $value);

        return true;
    }

    /**
     * @internal
     */
    public function resumeWithError(\Throwable $error): void
    {
        $this->scheduleResume(true, $error);
    }

    private function start(): void
    {
        if ($this->started || $this->terminated || $this->cancelledBeforeStart) {
            return;
        }

        $this->started = true;

        try {
            $this->fiber->start();

            if ($this->fiber->isTerminated()) {
                $this->finishFulfilled($this->fiber->getReturn());
            }
        } catch (\Throwable $error) {
            $this->finishRejected($error);
        }
    }

    /**
     * @param (\Closure(): void)|null $onCancel
     */
    private function suspendInternal(?\Closure $onCancel): mixed
    {
        $this->onCancel = $onCancel;
        $this->suspended = true;

        try {
            return \Fiber::suspend();
        } finally {
            $this->onCancel = null;
            $this->suspended = false;
        }
    }

    private function scheduleResume(bool $throw, mixed $payload): void
    {
        if ($this->terminated || !$this->suspended) {
            return;
        }

        if ($this->resumeScheduled) {
            if ($throw) {
                $this->resumeThrow = true;
                $this->resumeError = $payload;
                $this->resumeValue = null;
            }

            return;
        }

        $this->resumeScheduled = true;
        $this->resumeThrow = $throw;
        $this->resumeError = $throw ? $payload : null;
        $this->resumeValue = $throw ? null : $payload;

        $this->loop->queueClosure($this->resumeSelfCallback ??= $this->resumeScheduled(...));
    }

    /**
     * @internal
     */
    public static function yieldCurrent(): void
    {
        $current = CoroutineContext::current() ?? throw new \LogicException('Operation must be called inside a coroutine');
        $current->suspended = true;
        $current->resumeScheduled = true;
        $current->loop->queueClosure($current->yieldCallback ??= $current->resumeFromYield(...));
        \Fiber::suspend();
    }

    private function resumeFromYield(): void
    {
        if (!$this->suspended) {
            return;
        }

        $error = $this->resumeError;

        if ($error !== null) {
            $this->resumeScheduled = false;
            $this->resumeError = null;
            $this->resumeThrow = false;
            $this->resumeValue = null;
            $this->executeResume(true, $error);
            return;
        }

        $this->resumeScheduled = false;
        $this->suspended = false;

        try {
            $this->fiber->resume();
        } catch (\Throwable $error) {
            $this->finishRejected($error);
            return;
        }

        if ($this->fiber->isTerminated()) {
            $this->finishFulfilled($this->fiber->getReturn());
        }
    }

    private function resumeScheduled(): void
    {
        if (!$this->resumeScheduled) {
            return;
        }

        $this->resumeScheduled = false;
        $throw = $this->resumeThrow;
        $error = $this->resumeError;
        $value = $this->resumeValue;
        $this->resumeThrow = false;
        $this->resumeError = null;
        $this->resumeValue = null;

        if ($this->terminated || !$this->suspended) {
            return;
        }

        $this->executeResume($throw, $throw ? $error : $value);
    }

    private function executeResume(bool $throw, mixed $payload): void
    {
        $this->resumeScheduled = false;
        $this->resumeThrow = false;
        $this->resumeError = null;
        $this->resumeValue = null;

        if ($this->terminated || !$this->suspended) {
            return;
        }

        $this->suspended = false;
        $this->onCancel = null;

        try {
            if ($throw) {
                $this->fiber->throw($payload instanceof \Throwable ? $payload : new \RuntimeException('Invalid resume payload'));
            } else {
                $this->fiber->resume($payload);
            }

            if ($this->fiber->isTerminated()) {
                $this->finishFulfilled($this->fiber->getReturn());
            }
        } catch (\Throwable $error) {
            $this->finishRejected($error);
        }
    }

    private function finishFulfilled(mixed $result): void
    {
        if ($this->terminated) {
            return;
        }

        $this->terminated = true;
        CoroutineContext::unbind($this->fiber);
        $this->suspended = false;
        $this->onCancel = null;
        $this->resumeScheduled = false;
        $this->resumeSelfCallback = null;
        $this->yieldCallback = null;
        $this->completionFulfilled = true;
        $this->completionValue = $result;
        $this->runCompletionCallbacks(true, $result);
        $this->deferred->resolve($result);
    }

    private function finishRejected(\Throwable $error): void
    {
        if ($this->terminated) {
            return;
        }

        $this->terminated = true;
        CoroutineContext::unbind($this->fiber);
        $this->suspended = false;
        $this->onCancel = null;
        $this->resumeScheduled = false;
        $this->resumeSelfCallback = null;
        $this->yieldCallback = null;
        $this->completionFulfilled = false;
        $this->completionValue = $error;
        $this->runCompletionCallbacks(false, $error);

        if ($this->reportUnhandled && $error !== $this->cancelPendingError && !CancellationMarker::isCancellation($error)) {
            $this->loop->queue(static function () use ($error): void {
                throw $error;
            });
        }

        $this->deferred->reject($error);
    }

    private function runCompletionCallbacks(bool $fulfilled, mixed $value): void
    {
        if ($this->completionCallbacks === []) {
            return;
        }

        $callbacks = $this->completionCallbacks;
        $this->completionCallbacks = [];

        foreach ($callbacks as $callback) {
            try {
                $callback($fulfilled, $value);
            } catch (\Throwable $error) {
                $this->loop->queue(static function () use ($error): void {
                    throw $error;
                });
            }
        }
    }
}
