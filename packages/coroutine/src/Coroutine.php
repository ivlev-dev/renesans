<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

final class Coroutine
{
    private static ?self $current = null;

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
        $this->fiber = new \Fiber(static function () use ($closure, $args): mixed {
            return $closure(...$args);
        });
    }

    public static function create(callable $callback, mixed ...$args): self
    {
        $loop = self::$current !== null ? self::$current->loop : Loop::get();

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
        return self::$current;
    }

    public static function getCurrentId(): ?int
    {
        return self::$current?->id;
    }

    /**
     * @internal
     */
    public static function requireCurrent(): self
    {
        $current = self::$current;

        if ($current === null) {
            throw new \LogicException('Operation must be called inside a coroutine');
        }

        return $current;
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
        return self::$current === $this;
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

        if (self::$current === $this) {
            $this->cancelPendingError = $error;
            throw $error;
        }

        if ($this->suspended) {
            $this->cancelPendingError = $error;
            $onCancel = $this->onCancel;
            $this->onCancel = null;

            if ($onCancel !== null) {
                try {
                    $onCancel();
                } catch (\Throwable) {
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
        if (self::$current !== null || $this->terminated || !$this->suspended || $this->resumeScheduled) {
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
        $previous = self::$current;
        self::$current = $this;

        try {
            $this->fiber->start();

            if ($this->fiber->isTerminated()) {
                $this->finishFulfilled($this->fiber->getReturn());
            }
        } catch (\Throwable $error) {
            $this->finishRejected($error);
        } finally {
            self::$current = $previous;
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
        $current = self::$current;

        if ($current === null) {
            throw new \LogicException('Operation must be called inside a coroutine');
        }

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
            $this->resumeError = null;
            $this->resumeThrow = false;
            $this->resumeValue = null;
            $this->executeResume(true, $error);
            return;
        }

        $this->resumeScheduled = false;
        $this->suspended = false;
        $previous = self::$current;
        self::$current = $this;

        try {
            $this->fiber->resume();
        } catch (\Throwable $error) {
            self::$current = $previous;
            $this->finishRejected($error);
            return;
        }

        self::$current = $previous;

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
        if ($this->terminated || !$this->suspended) {
            return;
        }

        $this->suspended = false;
        $this->onCancel = null;
        $previous = self::$current;
        self::$current = $this;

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
        } finally {
            self::$current = $previous;
        }
    }

    private function finishFulfilled(mixed $result): void
    {
        if ($this->terminated) {
            return;
        }

        $this->terminated = true;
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
        $this->suspended = false;
        $this->onCancel = null;
        $this->resumeScheduled = false;
        $this->resumeSelfCallback = null;
        $this->yieldCallback = null;
        $this->completionFulfilled = false;
        $this->completionValue = $error;
        $this->runCompletionCallbacks(false, $error);

        if ($this->reportUnhandled && $error !== $this->cancelPendingError) {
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
