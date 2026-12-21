<?php

declare(strict_types=1);

namespace Renesans\DI;

use Closure;
use Psr\Container\ContainerInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\DI\Attribute\Scoped;
use Renesans\DI\Attribute\Singleton;
use Renesans\DI\Exception\CircularDependencyException;
use Renesans\DI\Exception\CoroutineRequiredException;
use Renesans\DI\Exception\DIException;
use Renesans\DI\Exception\NotFoundException;
use Renesans\DI\Exception\UnresolvableParameterException;
use Renesans\DI\Internal\Definition;
use Renesans\DI\Internal\ParameterDescriptor;
use Renesans\DI\Internal\PlanBuilder;
use Renesans\DI\Internal\Scope;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Reflection\ClassMetadata;
use Renesans\Reflection\Exception\ClassNotFoundException;
use Renesans\Reflection\Exception\MemberNotFoundException;
use Renesans\Reflection\MethodMetadata;
use Renesans\Reflection\ReflectionCache;

final class Container implements ContainerInterface
{
    private readonly ReflectionCache $reflection;

    private readonly EventLoop $loop;

    private readonly PlanBuilder $planBuilder;

    /** @var array<string, mixed> */
    private array $values = [];

    /** @var array<string, Definition> */
    private array $definitions = [];

    /** @var array<string, string> */
    private array $aliases = [];

    /** @var array<string, mixed> */
    private array $singletons = [];

    /** @var array<string, Future<mixed>> */
    private array $pendingSingletons = [];

    /** @var array<int, list<string>> */
    private array $stacks = [];

    /** @var array<string, ClassMetadata> */
    private array $classMetadata = [];

    /** @var array<string, list<ParameterDescriptor>> */
    private array $constructorPlans = [];

    /** @var array<string, array{0: ClassMetadata, 1: list<ParameterDescriptor>}> */
    private array $classPlans = [];

    /** @var array<string, list<ParameterDescriptor>> */
    private array $methodPlans = [];

    /** @var array<string, array{0: MethodMetadata, 1: list<ParameterDescriptor>}> */
    private array $methodInfo = [];

    /** @var array<string, class-string> */
    private array $simpleClasses = [];

    /** @var array<string, list<ParameterDescriptor>> */
    private array $functionPlans = [];

    /** @var \WeakMap<Closure, list<ParameterDescriptor>> */
    private \WeakMap $closurePlans;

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

    public function __construct(?ReflectionCache $reflection = null, ?EventLoop $loop = null)
    {
        $this->reflection = $reflection ?? new ReflectionCache();
        $this->loop = $loop ?? Loop::get();
        $this->planBuilder = new PlanBuilder();
        $this->closurePlans = new \WeakMap();
        $this->rootScope = new Scope();
        $this->scopes[spl_object_id($this->rootScope)] = $this->rootScope;
    }

    public function getReflection(): ReflectionCache
    {
        return $this->reflection;
    }

    public function get(string $id): mixed
    {
        $result = $this->resolve($id);

        if ($result instanceof Future) {
            if (Coroutine::getCurrent() === null) {
                throw new CoroutineRequiredException(
                    "Service '$id' requires a coroutine to resolve asynchronously",
                );
            }

            return $result->await();
        }

        return $result;
    }

    public function has(string $id): bool
    {
        $current = $this->resolveRegisteredId($id);

        if ($current === null) {
            return false;
        }

        if (array_key_exists($current, $this->values) || isset($this->definitions[$current])) {
            return true;
        }

        try {
            return $this->lookupMetadata($current)->isInstantiable;
        } catch (NotFoundException) {
            return false;
        }
    }

    /**
     * Returns true only for explicitly registered services: values, definitions or
     * aliases resolving to them. Autowireable classes that were never registered
     * return false (unlike has(), which also reports instantiable classes).
     */
    public function isRegistered(string $id): bool
    {
        $current = $this->resolveRegisteredId($id);

        if ($current === null) {
            return false;
        }

        return array_key_exists($current, $this->values) || isset($this->definitions[$current]);
    }

    public function hasDefinition(string $id): bool
    {
        return $this->isRegistered($id);
    }

    /**
     * Resolves aliases to the target id, returning null for an alias cycle.
     */
    private function resolveRegisteredId(string $id): ?string
    {
        $visited = [];
        $current = $id;

        while (isset($this->aliases[$current])) {
            if (isset($visited[$current])) {
                return null;
            }

            $visited[$current] = true;
            $current = $this->aliases[$current];
        }

        return $current;
    }

    /**
     * @return Future<mixed>
     */
    public function getAsync(string $id): Future
    {
        try {
            $result = $this->resolve($id);
        } catch (\Throwable $error) {
            $deferred = new Deferred($this->loop);
            $deferred->reject($error);

            return $deferred->getFuture();
        }

        if ($result instanceof Future) {
            return $result;
        }

        $deferred = new Deferred($this->loop);
        $deferred->resolve($result);

        return $deferred->getFuture();
    }

    public function value(string $id, mixed $value): self
    {
        $this->values[$id] = $value;
        unset($this->definitions[$id], $this->aliases[$id]);
        $this->clearId($id);

        return $this;
    }

    public function singleton(string $id, callable|string|null $definition = null): self
    {
        return $this->register($id, Lifetime::Singleton, $definition);
    }

    public function scoped(string $id, callable|string|null $definition = null): self
    {
        return $this->register($id, Lifetime::Scoped, $definition);
    }

    public function transient(string $id, callable|string|null $definition = null): self
    {
        return $this->register($id, Lifetime::Transient, $definition);
    }

    public function factory(string $id, callable $factory, Lifetime $lifetime = Lifetime::Transient): self
    {
        $this->putDefinition(
            $id,
            new Definition($id, Definition::KIND_FACTORY, $lifetime, factory: $factory),
        );

        return $this;
    }

    /**
     * Registers a service. A null definition autowires the id as a class-string, a
     * class-string definition autowires that class, and a callable is used as a factory
     * whose parameters are autowired. Registering an existing id overrides it and clears
     * cached singleton and scoped instances of that id.
     */
    public function register(string $id, Lifetime $lifetime, callable|string|null $definition = null): self
    {
        if ($definition === null) {
            $registered = new Definition($id, Definition::KIND_CLASS, $lifetime, $id);
        } elseif (
            is_string($definition)
            && (class_exists($definition) || interface_exists($definition))
        ) {
            $registered = new Definition($id, Definition::KIND_CLASS, $lifetime, $definition);
        } elseif (is_callable($definition)) {
            $registered = new Definition($id, Definition::KIND_FACTORY, $lifetime, factory: $definition);
        } elseif (is_string($definition)) {
            $registered = new Definition($id, Definition::KIND_CLASS, $lifetime, $definition);
        } else {
            throw new DIException("Invalid definition for service '$id'");
        }

        $this->putDefinition($id, $registered);

        return $this;
    }

    /**
     * Binds an interface to an implementation. The implementation is resolved through the
     * container: when it has no explicit registration it is registered with the given
     * lifetime, otherwise its existing registration is kept, and the interface becomes an
     * alias of the implementation.
     */
    public function bind(
        string $interface,
        string $implementation,
        Lifetime $lifetime = Lifetime::Transient,
    ): self {
        if ($interface === $implementation) {
            return $this->register($interface, $lifetime, null);
        }

        if (
            !isset($this->definitions[$implementation])
            && !isset($this->aliases[$implementation])
            && !array_key_exists($implementation, $this->values)
        ) {
            $this->register($implementation, $lifetime, null);
        }

        return $this->alias($interface, $implementation);
    }

    public function alias(string $alias, string $id): self
    {
        $this->aliases[$alias] = $id;
        unset($this->definitions[$alias], $this->values[$alias]);
        $this->clearId($alias);

        return $this;
    }

    /**
     * Invokes a callable with autowired parameters. Overrides are keyed by parameter name
     * and take priority over type/Inject resolution. Overrides are passed as-is.
     *
     * @param callable|array<mixed>|string $callable
     * @param array<string, mixed> $overrides
     */
    public function invoke(callable|array|string $callable, array $overrides = []): mixed
    {
        $inCoroutine = Coroutine::getCurrent() !== null;
        [$target, $plan, $context] = $this->prepareInvocation($callable, $inCoroutine);
        $args = $this->resolveArguments($plan, $context, $overrides);

        if ($args instanceof Future) {
            if (!$inCoroutine) {
                throw new CoroutineRequiredException(
                    "Invoking '$context' requires a coroutine because its dependencies resolve asynchronously",
                );
            }

            $args = $args->await();
        }

        $result = $target(...$args);

        if ($result instanceof Future) {
            if (!$inCoroutine) {
                throw new CoroutineRequiredException(
                    "Invoking '$context' returned a Future outside a coroutine",
                );
            }

            return $result->await();
        }

        return $result;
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
                    $first = $errors[0];
                    $count = count($errors);

                    for ($i = 1; $i < $count; $i++) {
                        $this->reportError($errors[$i]);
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
     * @param Deferred<mixed> $deferred
     */
    private function isDeferredSettled(Deferred $deferred): bool
    {
        return $deferred->isSettled();
    }

    private function isSettled(bool $settled): bool
    {
        return $settled;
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

    public function dispose(): void
    {
        $this->close();
    }

    private function putDefinition(string $id, Definition $definition): void
    {
        $this->definitions[$id] = $definition;
        unset($this->aliases[$id], $this->values[$id]);
        $this->clearId($id);
    }

    private function clearId(string $id): void
    {
        unset($this->singletons[$id], $this->pendingSingletons[$id]);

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

    private function resolve(string $id): mixed
    {
        if (array_key_exists($id, $this->singletons)) {
            return $this->singletons[$id];
        }

        if (!isset($this->aliases[$id]) && array_key_exists($id, $this->values)) {
            return $this->values[$id];
        }

        $definition = null;
        $scope = null;

        if (!isset($this->aliases[$id])) {
            $definition = $this->definitions[$id] ?? null;

            if ($definition !== null) {
                if ($definition->kind === Definition::KIND_VALUE) {
                    return $definition->value;
                }

                if ($definition->lifetime === Lifetime::Scoped) {
                    $scope = $this->currentScope();

                    if (array_key_exists($id, $scope->instances)) {
                        return $scope->instances[$id];
                    }
                }
            }
        }

        $key = Coroutine::getCurrentId() ?? 0;
        $stack = $this->stacks[$key] ?? [];

        if ($stack !== [] && in_array($id, $stack, true)) {
            $stack[] = $id;
            throw new CircularDependencyException($stack);
        }

        $this->stacks[$key][] = $id;

        try {
            if (isset($this->aliases[$id])) {
                return $this->resolve($this->aliases[$id]);
            }

            if ($definition !== null) {
                return $this->resolveDefinition($id, $definition, $scope);
            }

            return $this->resolveAutowire($id);
        } finally {
            array_pop($this->stacks[$key]);

            if ($this->stacks[$key] === []) {
                unset($this->stacks[$key]);
            }
        }
    }

    private function resolveDefinition(string $id, Definition $definition, ?Scope $scope = null): mixed
    {
        if ($definition->kind === Definition::KIND_VALUE) {
            return $definition->value;
        }

        return match ($definition->lifetime) {
            Lifetime::Singleton => $this->resolveSingleton($id, $definition),
            Lifetime::Scoped => $this->resolveScoped($id, $definition, $scope),
            Lifetime::Transient => $this->createInstance($id, $definition),
        };
    }

    private function resolveAutowire(string $id): mixed
    {
        $key = strtolower(ltrim($id, '\\'));

        if (isset($this->simpleClasses[$key])) {
            $class = $this->simpleClasses[$key];

            return new $class();
        }

        $metadata = $this->metadataFor($id);

        if ($metadata->attributes !== []) {
            if ($metadata->hasAttribute(Singleton::class)) {
                return $this->resolveSingleton($id, null);
            }

            if ($metadata->hasAttribute(Scoped::class)) {
                return $this->resolveScoped($id, null);
            }
        }

        if ($metadata->constructor === null) {
            $class = $metadata->name;
            /** @var class-string $class */
            $this->simpleClasses[$key] = $class;

            return new $class();
        }

        return $this->constructWithMetadata($metadata);
    }

    private function resolveSingleton(string $id, ?Definition $definition): mixed
    {
        if (array_key_exists($id, $this->singletons)) {
            return $this->singletons[$id];
        }

        if (isset($this->pendingSingletons[$id])) {
            return $this->pendingSingletons[$id];
        }

        $result = $this->createInstance($id, $definition);

        if ($result instanceof Future) {
            if (Coroutine::getCurrent() !== null && $result->isSettled()) {
                $result = $result->await();
            } else {
                return $this->trackSingleton($id, $result);
            }
        }

        $this->singletons[$id] = $result;

        return $result;
    }

    private function resolveScoped(string $id, ?Definition $definition, ?Scope $scope = null): mixed
    {
        $scope ??= $this->currentScope();

        if (array_key_exists($id, $scope->instances)) {
            return $scope->instances[$id];
        }

        if (isset($scope->pending[$id])) {
            return $scope->pending[$id];
        }

        $result = $this->createInstance($id, $definition);

        if ($result instanceof Future) {
            if (Coroutine::getCurrent() !== null && $result->isSettled()) {
                $result = $result->await();
            } else {
                return $this->trackScoped($scope, $id, $result);
            }
        }

        $this->storeScoped($scope, $id, $result);

        return $result;
    }

    private function createInstance(string $id, ?Definition $definition): mixed
    {
        if ($definition === null) {
            return $this->constructClass($id);
        }

        return match ($definition->kind) {
            Definition::KIND_VALUE => $definition->value,
            Definition::KIND_CLASS => $this->constructClass($definition->class ?? $id),
            Definition::KIND_FACTORY => $this->invokeFactory($definition),
            default => throw new DIException("Unknown definition kind for service '$id'"),
        };
    }

    /**
     * @param Future<mixed> $source
     * @return Future<mixed>
     */
    private function trackSingleton(string $id, Future $source): Future
    {
        $this->pendingSingletons[$id] = $source;

        $source->getDeferred()->onSettleImmediate(
            function (bool $fulfilled, mixed $payload) use ($id, $source): void {
                if (($this->pendingSingletons[$id] ?? null) !== $source) {
                    return;
                }

                unset($this->pendingSingletons[$id]);

                if ($fulfilled) {
                    $this->singletons[$id] = $payload;
                }
            },
        );

        return $source;
    }

    /**
     * @param Future<mixed> $source
     * @return Future<mixed>
     */
    private function trackScoped(Scope $scope, string $id, Future $source): Future
    {
        $scope->pending[$id] = $source;

        $source->getDeferred()->onSettleImmediate(
            function (bool $fulfilled, mixed $payload) use ($scope, $id, $source): void {
                if (($scope->pending[$id] ?? null) !== $source) {
                    return;
                }

                unset($scope->pending[$id]);

                if ($fulfilled && !$scope->disposed) {
                    $this->storeScoped($scope, $id, $payload);
                }
            },
        );

        return $source;
    }

    private function storeScoped(Scope $scope, string $id, mixed $value): void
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

    private function constructClass(string $class): object
    {
        $key = strtolower(ltrim($class, '\\'));
        $cached = $this->classPlans[$key] ?? null;

        if ($cached === null) {
            $metadata = $this->metadataFor($class);
            $plan = $this->constructorPlan($metadata);
            $cached = $this->classPlans[$key] = [$metadata, $plan];
        }

        return $this->instantiatePrepared($cached[0], $cached[1]);
    }

    private function constructWithMetadata(ClassMetadata $metadata): object
    {
        return $this->instantiatePrepared($metadata, $this->constructorPlan($metadata));
    }

    /**
     * @param list<ParameterDescriptor> $plan
     */
    private function instantiatePrepared(ClassMetadata $metadata, array $plan): object
    {
        $class = $metadata->name;

        if ($plan === []) {
            return new $class();
        }

        $args = $this->resolveArguments($plan, $class);

        if ($args instanceof Future) {
            return $this->chain(
                $args,
                static function (array $resolved) use ($class): object {
                    return new $class(...$resolved);
                },
            );
        }

        return new $class(...$args);
    }

    /**
     * @return list<ParameterDescriptor>
     */
    private function constructorPlan(ClassMetadata $metadata): array
    {
        $key = strtolower($metadata->name);

        if (isset($this->constructorPlans[$key])) {
            return $this->constructorPlans[$key];
        }

        $constructor = $metadata->constructor;

        if ($constructor === null || $constructor->parameters === []) {
            return $this->constructorPlans[$key] = [];
        }

        $declaringClass = $constructor->declaringClass !== ''
            ? $constructor->declaringClass
            : $metadata->name;
        $parentClass = null;

        try {
            $parentClass = $this->lookupMetadata($declaringClass)->parent;
        } catch (NotFoundException) {
            $parentClass = null;
        }

        $plan = $this->planBuilder->fromMetadata($constructor->parameters, $declaringClass, $parentClass);

        return $this->constructorPlans[$key] = $plan;
    }

    private function invokeFactory(Definition $definition): mixed
    {
        $callable = $definition->factory;

        if (!is_callable($callable)) {
            throw new DIException("Factory for service '{$definition->id}' is not callable");
        }

        $plan = $definition->plan ??= $this->planForFactoryCallable($callable);

        if ($plan === []) {
            return $callable();
        }

        $args = $this->resolveArguments($plan, "factory '{$definition->id}'");

        if ($args instanceof Future) {
            return $this->chain(
                $args,
                static function (array $resolved) use ($callable): mixed {
                    return $callable(...$resolved);
                },
            );
        }

        return $callable(...$args);
    }

    /**
     * @return list<ParameterDescriptor>
     */
    private function planForFactoryCallable(mixed $callable): array
    {
        if ($callable instanceof Closure) {
            return $this->closurePlan($callable);
        }

        if (is_array($callable)) {
            return $this->planForArrayCallable($callable);
        }

        if (is_string($callable)) {
            return $this->planForStringCallable($callable);
        }

        if (is_object($callable)) {
            return $this->planForMethod($this->methodMetadata($callable::class, '__invoke'));
        }

        throw new DIException('Factory definition is not callable');
    }

    /**
     * @param array<mixed> $callable
     * @return list<ParameterDescriptor>
     */
    private function planForArrayCallable(array $callable): array
    {
        if (
            count($callable) !== 2
            || !array_key_exists(0, $callable)
            || !array_key_exists(1, $callable)
            || !is_string($callable[1])
        ) {
            throw new DIException('Invalid array callable');
        }

        $target = $callable[0];

        if (is_object($target)) {
            $class = $target::class;
        } elseif (is_string($target)) {
            $class = $target;
        } else {
            throw new DIException('Invalid array callable target');
        }

        return $this->methodInfo($class, $callable[1])[1];
    }

    /**
     * @return list<ParameterDescriptor>
     */
    private function planForStringCallable(string $callable): array
    {
        if (str_contains($callable, '::')) {
            [$class, $method] = explode('::', $callable, 2);

            return $this->planForMethod($this->methodMetadata($class, $method));
        }

        return $this->functionPlan($callable);
    }

    /**
     * @return list<ParameterDescriptor>
     */
    private function planForMethod(MethodMetadata $method): array
    {
        $key = strtolower($method->declaringClass) . '::' . strtolower($method->name);

        if (isset($this->methodPlans[$key])) {
            return $this->methodPlans[$key];
        }

        $parentClass = null;

        try {
            $parentClass = $this->lookupMetadata($method->declaringClass)->parent;
        } catch (NotFoundException) {
            $parentClass = null;
        }

        $plan = $this->planBuilder->fromMetadata(
            $method->parameters,
            $method->declaringClass,
            $parentClass,
        );

        return $this->methodPlans[$key] = $plan;
    }

    /**
     * @return list<ParameterDescriptor>
     */
    private function functionPlan(string $function): array
    {
        $normalized = ltrim($function, '\\');
        $key = strtolower($normalized);

        if (isset($this->functionPlans[$key])) {
            return $this->functionPlans[$key];
        }

        try {
            $metadata = $this->reflection->function($normalized);
        } catch (MemberNotFoundException $error) {
            throw new DIException("Function '$function' is not defined", 0, $error);
        }

        $plan = $this->planBuilder->fromMetadata($metadata->parameters, null, null);

        return $this->functionPlans[$key] = $plan;
    }

    /**
     * @return list<ParameterDescriptor>
     */
    private function closurePlan(Closure $closure): array
    {
        if (isset($this->closurePlans[$closure])) {
            return $this->closurePlans[$closure];
        }

        $plan = $this->planBuilder->fromClosure($closure);

        return $this->closurePlans[$closure] = $plan;
    }

    /**
     * @param list<ParameterDescriptor> $plan
     * @param array<string, mixed> $overrides
     * @return list<mixed>|Future<list<mixed>>
     */
    private function resolveArguments(array $plan, string $context, array $overrides = []): array|Future
    {
        if ($plan === []) {
            return [];
        }

        $args = [];
        $futures = [];

        if ($overrides === []) {
            foreach ($plan as $descriptor) {
                if ($descriptor->variadic) {
                    continue;
                }

                if ($descriptor->injectId === null) {
                    if ($descriptor->typeKind === ParameterDescriptor::TYPE_CLASS) {
                        $candidate = $descriptor->classCandidates[0] ?? null;

                        if ($candidate !== null) {
                            try {
                                $value = $this->resolve($candidate);
                                if ($value instanceof Future) {
                                    $futures[count($args)] = $value;
                                    $args[] = null;
                                } else {
                                    $args[] = $value;
                                }
                                continue;
                            } catch (NotFoundException | UnresolvableParameterException) {
                                $value = $this->resolveParameter($descriptor, $context);
                                if ($value instanceof Future) {
                                    $futures[count($args)] = $value;
                                    $args[] = null;
                                } else {
                                    $args[] = $value;
                                }
                                continue;
                            }
                        }
                    } elseif (
                        $descriptor->hasDefault
                        && ($descriptor->typeKind === ParameterDescriptor::TYPE_BUILTIN
                            || $descriptor->typeKind === ParameterDescriptor::TYPE_NONE)
                    ) {
                        $args[] = $descriptor->defaultValue;
                        continue;
                    }
                }

                $value = $this->resolveParameter($descriptor, $context);

                if ($value instanceof Future) {
                    $futures[count($args)] = $value;
                    $args[] = null;
                } else {
                    $args[] = $value;
                }
            }

            if ($futures === []) {
                return $args;
            }

            return $this->chain(
                Future::all($futures),
                static function (array $resolved) use ($args): array {
                    foreach ($resolved as $index => $value) {
                        $args[$index] = $value;
                    }

                    return array_values($args);
                },
            );
        }

        foreach ($plan as $descriptor) {
            $name = $descriptor->name;

            if ($descriptor->variadic) {
                if (array_key_exists($name, $overrides)) {
                    $override = $overrides[$name];

                    if (is_array($override)) {
                        foreach ($override as $item) {
                            $args[] = $item;
                        }
                    } else {
                        $args[] = $override;
                    }
                }

                continue;
            }

            if (array_key_exists($name, $overrides)) {
                $args[] = $overrides[$name];
                continue;
            }

            $value = $this->resolveParameter($descriptor, $context);

            if ($value instanceof Future) {
                $futures[count($args)] = $value;
                $args[] = null;
            } else {
                $args[] = $value;
            }
        }

        if ($futures === []) {
            return $args;
        }

        return $this->chain(
            Future::all($futures),
            static function (array $resolved) use ($args): array {
                foreach ($resolved as $index => $value) {
                    $args[$index] = $value;
                }

                return array_values($args);
            },
        );
    }

    private function resolveParameter(ParameterDescriptor $descriptor, string $context): mixed
    {
        if ($descriptor->injectId !== null) {
            try {
                return $this->resolve($descriptor->injectId);
            } catch (NotFoundException $error) {
                throw new NotFoundException(
                    "Cannot resolve parameter \${$descriptor->name} of $context "
                    . "(Inject id '{$descriptor->injectId}'): {$error->getMessage()}",
                    0,
                    $error,
                );
            }
        }

        return match ($descriptor->typeKind) {
            ParameterDescriptor::TYPE_CLASS => $this->resolveClassParameter($descriptor, $context),
            ParameterDescriptor::TYPE_UNION => $this->resolveUnionParameter($descriptor, $context),
            ParameterDescriptor::TYPE_INTERSECTION => $this->resolveIntersectionParameter($descriptor, $context),
            default => $this->resolveBuiltinParameter($descriptor, $context),
        };
    }

    private function resolveClassParameter(ParameterDescriptor $descriptor, string $context): mixed
    {
        $candidate = $descriptor->classCandidates[0] ?? null;

        if ($candidate === null) {
            if ($descriptor->hasDefault) {
                return $descriptor->defaultValue;
            }

            if ($descriptor->allowsNull) {
                return null;
            }

            throw new UnresolvableParameterException(
                "Cannot resolve parameter \${$descriptor->name} of $context: class type cannot be resolved",
            );
        }

        try {
            return $this->resolve($candidate);
        } catch (NotFoundException $error) {
            if ($descriptor->hasDefault) {
                return $descriptor->defaultValue;
            }

            if ($descriptor->allowsNull) {
                return null;
            }

            throw new NotFoundException(
                "Cannot resolve parameter \${$descriptor->name} of $context "
                . "of type '$candidate': {$error->getMessage()}",
                0,
                $error,
            );
        } catch (UnresolvableParameterException $error) {
            if ($descriptor->hasDefault) {
                return $descriptor->defaultValue;
            }

            if ($descriptor->allowsNull) {
                return null;
            }

            throw $error;
        }
    }

    /**
     * Tries class candidates in declaration order, then falls back to the default value
     * and finally to null for nullable unions. If nothing matches it throws
     * UnresolvableParameterException.
     */
    private function resolveUnionParameter(ParameterDescriptor $descriptor, string $context): mixed
    {
        foreach ($descriptor->classCandidates as $candidate) {
            try {
                return $this->resolve($candidate);
            } catch (NotFoundException | UnresolvableParameterException) {
                continue;
            }
        }

        if ($descriptor->hasDefault) {
            return $descriptor->defaultValue;
        }

        if ($descriptor->allowsNull) {
            return null;
        }

        throw new UnresolvableParameterException(
            "Cannot resolve parameter \${$descriptor->name} of $context: no union type is resolvable",
        );
    }

    /**
     * Intersection types are never resolved implicitly: only an explicit default value is
     * used, otherwise UnresolvableParameterException is thrown.
     */
    private function resolveIntersectionParameter(ParameterDescriptor $descriptor, string $context): mixed
    {
        if ($descriptor->hasDefault) {
            return $descriptor->defaultValue;
        }

        throw new UnresolvableParameterException(
            "Cannot resolve intersection-typed parameter \${$descriptor->name} of $context",
        );
    }

    private function resolveBuiltinParameter(ParameterDescriptor $descriptor, string $context): mixed
    {
        if ($descriptor->hasDefault) {
            return $descriptor->defaultValue;
        }

        if ($descriptor->typeKind === ParameterDescriptor::TYPE_BUILTIN && $descriptor->allowsNull) {
            return null;
        }

        throw new UnresolvableParameterException(
            "Cannot resolve parameter \${$descriptor->name} of $context: "
            . ($descriptor->typeKind === ParameterDescriptor::TYPE_BUILTIN
                ? 'builtin type has no default value and is not nullable'
                : 'parameter has no type and no default value'),
        );
    }

    /**
     * @template T
     * @param Future<mixed> $source
     * @param callable(mixed): (T|Future<T>) $onFulfilled
     * @return Future<T>
     */
    private function chain(Future $source, callable $onFulfilled): Future
    {
        $deferred = new Deferred($this->loop);

        $source->getDeferred()->whenSettled(
            function (bool $fulfilled, mixed $payload) use ($deferred, $onFulfilled): void {
                if ($deferred->isSettled()) {
                    return;
                }

                if (!$fulfilled) {
                    if (!$payload instanceof \Throwable) {
                        $payload = new DIException('Asynchronous operation was rejected');
                    }

                    $deferred->reject($payload);

                    return;
                }

                try {
                    $result = $onFulfilled($payload);

                    if ($result instanceof Future) {
                        $result->getDeferred()->whenSettled(
                            function (bool $ok, mixed $value) use ($deferred): void {
                                if ($this->isDeferredSettled($deferred)) {
                                    return;
                                }

                                if ($ok) {
                                    $deferred->resolve($value);

                                    return;
                                }

                                if (!$value instanceof \Throwable) {
                                    $value = new DIException('Asynchronous operation was rejected');
                                }

                                $deferred->reject($value);
                            },
                        );

                        return;
                    }

                    $deferred->resolve($result);
                } catch (\Throwable $error) {
                    if (!$deferred->isSettled()) {
                        $deferred->reject($error);
                    }
                }
            },
        );

        return $deferred->getFuture();
    }

    /**
     * @param callable|array<mixed>|string $callable
     * @return array{0: callable, 1: list<ParameterDescriptor>, 2: string}
     */
    private function prepareInvocation(callable|array|string $callable, bool $inCoroutine): array
    {
        if ($callable instanceof Closure) {
            return [$callable, $this->closurePlan($callable), 'Closure'];
        }

        if (is_array($callable)) {
            return $this->prepareArrayInvocation($callable, $inCoroutine);
        }

        if (is_string($callable)) {
            if (str_contains($callable, '::')) {
                [$class, $method] = explode('::', $callable, 2);

                return $this->prepareArrayInvocation([$class, $method], $inCoroutine);
            }

            if (!function_exists($callable)) {
                throw new DIException("Function '$callable' is not defined");
            }

            return [$callable, $this->functionPlan($callable), $callable];
        }

        if (is_object($callable) && method_exists($callable, '__invoke')) {
            $class = $callable::class;
            [$metadata, $plan] = $this->methodInfo($class, '__invoke');

            if (!$metadata->isPublic) {
                throw new DIException("Method '$class::__invoke' is not public");
            }

            return [$callable, $plan, $class . '::__invoke'];
        }

        throw new DIException('Callable is not invokable');
    }

    /**
     * @param array<mixed> $callable
     * @return array{0: callable, 1: list<ParameterDescriptor>, 2: string}
     */
    private function prepareArrayInvocation(array $callable, bool $inCoroutine): array
    {
        if (
            count($callable) !== 2
            || !array_key_exists(0, $callable)
            || !array_key_exists(1, $callable)
            || !is_string($callable[1])
        ) {
            throw new DIException('Invalid callable array');
        }

        $target = $callable[0];
        $method = $callable[1];

        if (is_object($target)) {
            $class = $target::class;
        } elseif (is_string($target)) {
            $class = $target;
        } else {
            throw new DIException('Invalid callable array target');
        }

        [$metadata, $plan] = $this->methodInfo($class, $method);

        if (!$metadata->isPublic) {
            throw new DIException("Method '$class::$method' is not public");
        }

        if (!is_object($target) && !$metadata->isStatic) {
            $instance = $this->resolve($class);

            if ($instance instanceof Future) {
                if (!$inCoroutine) {
                    throw new CoroutineRequiredException(
                        "Invoking '$class::$method' requires a coroutine because '$class' resolves asynchronously",
                    );
                }

                $instance = $instance->await();
            }

            $target = $instance;
        }

        /** @var callable $callable */
        $callable = [$target, $method];

        return [$callable, $plan, $class . '::' . $method];
    }

    /**
     * @return array{0: MethodMetadata, 1: list<ParameterDescriptor>}
     */
    private function methodInfo(string $class, string $method): array
    {
        $key = strtolower($class) . '::' . strtolower($method);

        if (isset($this->methodInfo[$key])) {
            return $this->methodInfo[$key];
        }

        $metadata = $this->methodMetadata($class, $method);
        $plan = $this->planForMethod($metadata);

        return $this->methodInfo[$key] = [$metadata, $plan];
    }

    private function methodMetadata(string $class, string $method): MethodMetadata
    {
        try {
            return $this->reflection->method($class, $method);
        } catch (ClassNotFoundException | MemberNotFoundException $error) {
            throw new DIException(
                "Method '$class::$method' is not available: {$error->getMessage()}",
                0,
                $error,
            );
        }
    }

    private function metadataFor(string $class): ClassMetadata
    {
        $metadata = $this->lookupMetadata($class);

        if (!$metadata->isInstantiable) {
            throw new NotFoundException(
                "Service or class '$class' is not instantiable and is not registered in the container",
            );
        }

        return $metadata;
    }

    private function lookupMetadata(string $class): ClassMetadata
    {
        $normalized = ltrim($class, '\\');
        $key = strtolower($normalized);

        if (isset($this->classMetadata[$key])) {
            return $this->classMetadata[$key];
        }

        try {
            $metadata = $this->reflection->class($normalized);
        } catch (ClassNotFoundException $error) {
            throw new NotFoundException(
                "Service or class '$class' is not registered and does not exist",
                0,
                $error,
            );
        }

        $this->classMetadata[$key] = $metadata;

        return $metadata;
    }

    private function currentScope(): Scope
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
}
