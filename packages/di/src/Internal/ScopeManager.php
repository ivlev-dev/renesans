<?php

declare(strict_types=1);

namespace Renesans\DI\Internal;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\DI\AsyncDisposableInterface;
use Renesans\DI\DisposableInterface;
use Renesans\DI\Exception\CoroutineRequiredException;
use Renesans\DI\Exception\DIException;
use Renesans\EventLoop\EventLoop;

/**
 * Owns root, ambient and per-coroutine scopes, their scoped instances and
 * ordered disposal of disposable services.
 *
 * @internal
 */
final class ScopeManager
{
    private Scope $rootScope;

    /** @var array<int, Scope> */
    private array $scopes = [];

    /** @var array<int, Scope> */
    private array $coroutineScopes = [];

    /** @var array<int, true> */
    private array $coroutineScopeDeferred = [];

    private ?Scope $ambientScope = null;

    private bool $ambientScopeDeferred = false;

    private ?Coroutine $driverCoroutine = null;

    /** @var ?Deferred<callable|null> */
    private ?Deferred $driverSignal = null;

    public function __construct(
        private readonly EventLoop $loop,
    ) {
        $this->rootScope = new Scope();
        $this->scopes[spl_object_id($this->rootScope)] = $this->rootScope;
    }

    public function currentScope(): Scope
    {
        $coroutine = Coroutine::getCurrent();

        if ($coroutine === null) {
            if ($this->ambientScope !== null) {
                return $this->ambientScope;
            }

            if ($this->ambientScopeDeferred) {
                $scope = new Scope();
                $this->ambientScope = $scope;
                $this->ambientScopeDeferred = false;
                $this->scopes[spl_object_id($scope)] = $scope;

                return $scope;
            }

            return $this->rootScope;
        }

        $id = $coroutine->getId();
        $existing = $this->coroutineScopes[$id] ?? null;

        if ($existing !== null) {
            return $existing;
        }

        if (isset($this->coroutineScopeDeferred[$id])) {
            $scope = new Scope($id);
            $this->coroutineScopes[$id] = $scope;
            unset($this->coroutineScopeDeferred[$id]);
            $this->scopes[spl_object_id($scope)] = $scope;

            return $scope;
        }

        $scope = new Scope($id);
        $this->coroutineScopes[$id] = $scope;
        $this->scopes[spl_object_id($scope)] = $scope;
        $coroutine->onComplete(function (bool $fulfilled, mixed $value) use ($scope): void {
            $this->releaseScopeAutomatic($scope);
        });

        return $scope;
    }

    /**
     * @param Future<mixed> $source
     * @return Future<mixed>
     */
    public function trackScoped(Scope $scope, string $id, Future $source): Future
    {
        $scope->pending[$id] = $source;

        $source->getDeferred()->onSettleImmediate(
            function (bool $fulfilled, mixed $payload) use ($scope, $id, $source): void {
                $pending = $scope->pending[$id] ?? null;

                if ($pending !== null && $pending !== $source) {
                    return;
                }

                if ($pending === $source) {
                    unset($scope->pending[$id]);
                }

                if (!$fulfilled) {
                    return;
                }

                if ($scope->disposed || $pending === null) {
                    $this->disposeLateValue($payload);

                    return;
                }

                $this->storeScoped($scope, $id, $payload);
            },
        );

        return $source;
    }

    private function disposeLateValue(mixed $value): void
    {
        if (!is_object($value)) {
            return;
        }

        if ($value instanceof DisposableInterface) {
            try {
                $value->dispose();
            } catch (\Throwable $error) {
                $this->reportError($error);
            }
        }

        if (!$value instanceof AsyncDisposableInterface) {
            return;
        }

        if (Coroutine::getCurrent() !== null) {
            try {
                $value->disposeAsync()->await();
            } catch (\Throwable $error) {
                $this->reportError($error);
            }

            return;
        }

        Coroutine::createOn($this->loop, function () use ($value): void {
            try {
                $value->disposeAsync()->await();
            } catch (\Throwable $error) {
                $this->reportError($error);
            }
        });
    }

    public function storeScoped(Scope $scope, string $id, mixed $value): void
    {
        $scope->instances[$id] = $value;

        if (
            !is_object($value)
            || (
                !$value instanceof DisposableInterface
                && !$value instanceof AsyncDisposableInterface
            )
        ) {
            return;
        }

        $objectId = spl_object_id($value);

        if (isset($scope->disposableIds[$objectId])) {
            return;
        }

        $scope->disposableIds[$objectId] = true;
        $scope->disposables[] = ['id' => $id, 'object' => $value];
    }

    public function clearService(string $id): void
    {
        foreach ($this->scopes as $scope) {
            if ($scope->instances === [] && $scope->pending === [] && $scope->disposables === []) {
                continue;
            }

            unset($scope->instances[$id], $scope->pending[$id]);

            if ($scope->disposables === []) {
                continue;
            }

            $remaining = [];
            $ids = [];
            $changed = false;

            foreach ($scope->disposables as $entry) {
                if ($entry['id'] === $id) {
                    $changed = true;
                    continue;
                }

                $remaining[] = $entry;
                $ids[spl_object_id($entry['object'])] = true;
            }

            if (!$changed) {
                continue;
            }

            $scope->disposables = $remaining;
            $scope->disposableIds = $ids;
        }
    }

    /**
     * Executes the callback in a dedicated coroutine with an isolated scope and releases all
     * scoped services after the callback finishes. Works inside a coroutine (awaits the
     * scope coroutine) and outside a coroutine (runs the container event loop until done).
     * Outside a coroutine while the loop is already running it throws CoroutineRequiredException.
     * Disposal failures after a successful callback are thrown (the first one) while the rest
     * are forwarded to the loop error handler. If the callback fails, its exception has priority
     * and all disposal failures are forwarded to the loop error handler.
     */
    public function withScope(callable $callback, mixed ...$args): mixed
    {
        $coroutine = Coroutine::getCurrent();
        $inCoroutine = $coroutine !== null;

        if (!$inCoroutine && $this->loop->isRunning()) {
            throw new CoroutineRequiredException(
                'withScope() cannot be called outside a coroutine while the event loop is running',
            );
        }

        $coroutineId = $coroutine?->getId();
        $previousScope = null;
        $previousDeferred = false;

        if ($coroutineId !== null) {
            $previousScope = $this->coroutineScopes[$coroutineId] ?? null;
            $previousDeferred = isset($this->coroutineScopeDeferred[$coroutineId]);
            unset($this->coroutineScopes[$coroutineId]);
            $this->coroutineScopeDeferred[$coroutineId] = true;
        } else {
            $previousScope = $this->ambientScope;
            $previousDeferred = $this->ambientScopeDeferred;
            $this->ambientScope = null;
            $this->ambientScopeDeferred = true;
        }

        try {
            try {
                $result = $callback(...$args);

                if ($result instanceof Future) {
                    $result = $inCoroutine
                        ? $result->await()
                        : $this->awaitFutureOutsideCoroutine($result, 'withScope()');
                }

                $scope = $coroutineId !== null
                    ? ($this->coroutineScopes[$coroutineId] ?? null)
                    : $this->ambientScope;
                $errors = $scope !== null ? $this->releaseScope($scope, $inCoroutine) : [];

                if ($errors !== []) {
                    $first = array_shift($errors);

                    foreach ($errors as $extra) {
                        $this->reportError($extra);
                    }

                    throw $first;
                }

                return $result;
            } catch (\Throwable $error) {
                $scope = $coroutineId !== null
                    ? ($this->coroutineScopes[$coroutineId] ?? null)
                    : $this->ambientScope;

                if ($scope !== null) {
                    foreach ($this->releaseScope($scope, $inCoroutine) as $disposeError) {
                        $this->reportError($disposeError);
                    }
                }

                throw $error;
            }
        } finally {
            if ($coroutineId !== null) {
                unset($this->coroutineScopes[$coroutineId], $this->coroutineScopeDeferred[$coroutineId]);

                if ($previousScope !== null) {
                    $this->coroutineScopes[$coroutineId] = $previousScope;
                }

                if ($previousDeferred) {
                    $this->coroutineScopeDeferred[$coroutineId] = true;
                }
            } else {
                $this->ambientScope = $previousScope;
                $this->ambientScopeDeferred = $previousDeferred;
            }
        }
    }

    /**
     * Releases the root scope and resets scoped services. Inside a coroutine asynchronous
     * disposers are awaited. Outside a coroutine the event loop is driven until async disposal
     * finishes. All disposers run in reverse creation order; the first disposal error is thrown.
     */
    public function close(): void
    {
        $old = $this->rootScope;
        $this->rootScope = new Scope();
        $this->scopes[spl_object_id($this->rootScope)] = $this->rootScope;
        $objects = $this->extractScopeDisposables($old);

        if ($objects === []) {
            return;
        }

        if (Coroutine::getCurrent() !== null) {
            $errors = $this->disposeListAwait($objects);

            if ($errors !== []) {
                throw $errors[0];
            }

            return;
        }

        $hasAsync = false;

        foreach ($objects as $object) {
            if ($object instanceof AsyncDisposableInterface) {
                $hasAsync = true;
                break;
            }
        }

        if (!$hasAsync) {
            $errors = $this->disposeListSync($objects);

            if ($errors !== []) {
                throw $errors[0];
            }

            return;
        }

        if ($this->loop->isRunning()) {
            Coroutine::createOn($this->loop, function () use ($objects): void {
                foreach ($this->disposeListAwait($objects) as $error) {
                    $this->reportError($error);
                }
            });

            return;
        }

        $future = $this->runCoroutineOutside(function () use ($objects): array {
            return $this->disposeListAwait($objects);
        });
        $errors = $this->awaitFutureOutsideCoroutine($future, 'close()');

        if (!is_array($errors)) {
            return;
        }

        if ($errors !== []) {
            throw $errors[0];
        }
    }

    /**
     * @return list<\Throwable>
     */
    private function releaseScope(Scope $scope, bool $inCoroutine): array
    {
        if (
            $scope->instances === []
            && $scope->pending === []
            && $scope->disposables === []
            && !$scope->disposed
        ) {
            $scope->disposed = true;
            $this->detachScope($scope);

            return [];
        }

        $objects = $this->extractScopeDisposables($scope);

        if ($objects === []) {
            return [];
        }

        if ($inCoroutine) {
            return $this->disposeListAwait($objects);
        }

        $hasAsync = false;

        foreach ($objects as $object) {
            if ($object instanceof AsyncDisposableInterface) {
                $hasAsync = true;
                break;
            }
        }

        if (!$hasAsync) {
            return $this->disposeListSync($objects);
        }

        $errors = [];
        $future = $this->runCoroutineOutside(function () use ($objects, &$errors): void {
            $errors = $this->disposeListAwait($objects);
        });

        $this->awaitFutureOutsideCoroutine($future, 'withScope()');

        return $errors;
    }

    /**
     * @return Future<mixed>
     */
    private function runCoroutineOutside(callable $callback): Future
    {
        if (Coroutine::getCurrent() !== null) {
            return Coroutine::createOnImmediate($this->loop, $callback)->getFuture();
        }

        if ($this->driverCoroutine === null || $this->driverCoroutine->isTerminated()) {
            /** @var Deferred<callable|null> $driverSignal */
            $driverSignal = new Deferred($this->loop);
            $this->driverSignal = $driverSignal;
            $this->driverCoroutine = Coroutine::createOnImmediate($this->loop, function (): void {
                while ($this->driverSignal !== null) {
                    $signal = $this->driverSignal;

                    try {
                        $task = $signal->getFuture()->await();
                    } catch (\Throwable) {
                        return;
                    }

                    $this->driverSignal = null;

                    if (is_callable($task)) {
                        $task();
                    }

                    $this->ensureDriverSignal();
                }
            });
        }

        $signal = $this->driverSignal;

        if ($signal === null) {
            return Coroutine::createOnImmediate($this->loop, $callback)->getFuture();
        }

        $this->driverSignal = null;
        $result = new Deferred($this->loop);

        $signal->resolve(function () use ($callback, $result): void {
            try {
                $result->resolve($this->withScope($callback));
            } catch (\Throwable $error) {
                if (!$result->isSettled()) {
                    $result->reject($error);
                }
            }
        });

        return $result->getFuture();
    }

    private function ensureDriverSignal(): void
    {
        if ($this->driverSignal === null) {
            /** @var Deferred<callable|null> $signal */
            $signal = new Deferred($this->loop);
            $this->driverSignal = $signal;
        }
    }

    /**
     * @param Future<mixed> $future
     */
    private function awaitFutureOutsideCoroutine(Future $future, string $context): mixed
    {
        if ($future->isSettled()) {
            return $future->await();
        }

        $settled = false;
        $value = null;
        $error = null;

        $future->getDeferred()->onSettleImmediate(static function (bool $fulfilled, mixed $payload) use (
            &$settled,
            &$value,
            &$error,
        ): void {
            $settled = true;

            if ($fulfilled) {
                $value = $payload;
                return;
            }

            $error = $payload instanceof \Throwable
                ? $payload
                : new DIException('Asynchronous operation was rejected');
        });

        while (!$settled) {
            if (!$this->loop->runOnce()) {
                if ($this->isSettled($settled)) {
                    break;
                }

                throw new DIException("Event loop became idle before $context completed");
            }
        }

        if ($error !== null) {
            throw $error;
        }

        return $value;
    }

    /**
     * @return list<object>
     */
    private function extractScopeDisposables(Scope $scope): array
    {
        if ($scope->disposed) {
            return [];
        }

        $scope->disposed = true;
        $objects = [];

        for ($i = count($scope->disposables) - 1; $i >= 0; $i--) {
            $objects[] = $scope->disposables[$i]['object'];
        }

        $scope->instances = [];
        $scope->pending = [];
        $scope->disposables = [];
        $scope->disposableIds = [];
        $this->detachScope($scope);

        return $objects;
    }

    private function detachScope(Scope $scope): void
    {
        unset($this->scopes[spl_object_id($scope)]);

        if (
            $scope->coroutineId !== null
            && ($this->coroutineScopes[$scope->coroutineId] ?? null) === $scope
        ) {
            unset($this->coroutineScopes[$scope->coroutineId]);
        }
    }

    private function releaseScopeAutomatic(Scope $scope): void
    {
        if (
            $scope->instances === []
            && $scope->pending === []
            && $scope->disposables === []
            && !$scope->disposed
        ) {
            $scope->disposed = true;
            $this->detachScope($scope);

            return;
        }

        $objects = $this->extractScopeDisposables($scope);

        if ($objects === []) {
            return;
        }

        $hasAsync = false;

        foreach ($objects as $object) {
            if ($object instanceof AsyncDisposableInterface) {
                $hasAsync = true;
                break;
            }
        }

        if (!$hasAsync) {
            foreach ($objects as $object) {
                if (!$object instanceof DisposableInterface) {
                    continue;
                }

                try {
                    $object->dispose();
                } catch (\Throwable $error) {
                    $this->reportError($error);
                }
            }

            return;
        }

        Coroutine::createOn($this->loop, function () use ($objects): void {
            foreach ($objects as $object) {
                if ($object instanceof DisposableInterface) {
                    try {
                        $object->dispose();
                    } catch (\Throwable $error) {
                        $this->reportError($error);
                    }
                }

                if ($object instanceof AsyncDisposableInterface) {
                    try {
                        $object->disposeAsync()->await();
                    } catch (\Throwable $error) {
                        $this->reportError($error);
                    }
                }
            }
        });
    }

    /**
     * @param list<object> $objects
     * @return list<\Throwable>
     */
    private function disposeListSync(array $objects): array
    {
        $errors = [];

        foreach ($objects as $object) {
            if (!$object instanceof DisposableInterface) {
                continue;
            }

            try {
                $object->dispose();
            } catch (\Throwable $error) {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    /**
     * @param list<object> $objects
     * @return list<\Throwable>
     */
    private function disposeListAwait(array $objects): array
    {
        $errors = [];

        foreach ($objects as $object) {
            if ($object instanceof DisposableInterface) {
                try {
                    $object->dispose();
                } catch (\Throwable $error) {
                    $errors[] = $error;
                }
            }

            if ($object instanceof AsyncDisposableInterface) {
                try {
                    $object->disposeAsync()->await();
                } catch (\Throwable $error) {
                    $errors[] = $error;
                }
            }
        }

        return $errors;
    }

    private function reportError(\Throwable $error): void
    {
        $this->loop->queue(static function () use ($error): void {
            throw $error;
        });
    }

    private function isSettled(bool $settled): bool
    {
        return $settled;
    }
}
