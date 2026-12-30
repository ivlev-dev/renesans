<?php

declare(strict_types=1);

namespace Renesans\DI;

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
use Renesans\DI\Internal\Definition;
use Renesans\DI\Internal\Invoker;
use Renesans\DI\Internal\ParameterDescriptor;
use Renesans\DI\Internal\ReflectionPlanner;
use Renesans\DI\Internal\Scope;
use Renesans\DI\Internal\ScopeManager;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Reflection\ClassMetadata;
use Renesans\Reflection\ReflectionCache;

final class Container implements ContainerInterface
{
    private readonly ReflectionPlanner $planner;

    private readonly EventLoop $loop;

    private readonly Invoker $invoker;

    private readonly ScopeManager $scopes;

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

    public function __construct(?ReflectionCache $reflection = null, ?EventLoop $loop = null)
    {
        $this->planner = new ReflectionPlanner($reflection);
        $this->loop = $loop ?? Loop::get();
        $this->scopes = new ScopeManager($this->loop);
        $this->invoker = new Invoker($this->planner, $this->resolve(...), $this->loop);
    }

    public function getReflection(): ReflectionCache
    {
        return $this->planner->reflection();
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
            return $this->planner->lookupMetadata($current)->isInstantiable;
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
        return $this->invoker->invoke($callable, $overrides);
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
        return $this->scopes->withScope($callback, ...$args);
    }

    /**
     * Releases the root scope and resets scoped services. Inside a coroutine asynchronous
     * disposers are awaited. Outside a coroutine the event loop is driven until async disposal
     * finishes; when the loop is already running outside a coroutine disposal is scheduled in
     * the loop and its errors are reported to the loop error handler. All disposers run in
     * reverse creation order; otherwise the first disposal error is thrown.
     */
    public function close(): void
    {
        $this->scopes->close();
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
        $this->scopes->clearService($id);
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
                    $scope = $this->scopes->currentScope();

                    if (array_key_exists($id, $scope->instances)) {
                        return $scope->instances[$id];
                    }
                }
            }
        }

        if (!isset($this->aliases[$id]) && $definition === null) {
            $simpleKey = strtolower(ltrim($id, '\\'));
            $simple = $this->planner->simpleClass($simpleKey);

            if ($simple !== null) {
                return new $simple();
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
        $simple = $this->planner->simpleClass($key);

        if ($simple !== null) {
            return new $simple();
        }

        $metadata = $this->planner->metadataFor($id);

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
            $this->planner->rememberSimpleClass($key, $class);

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
        $scope ??= $this->scopes->currentScope();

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
                return $this->scopes->trackScoped($scope, $id, $result);
            }
        }

        $this->scopes->storeScoped($scope, $id, $result);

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
            Definition::KIND_FACTORY => $this->invoker->invokeFactory($definition),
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

    private function constructClass(string $class): object
    {
        return $this->instantiatePrepared(...$this->planner->classPlan($class));
    }

    private function constructWithMetadata(ClassMetadata $metadata): object
    {
        return $this->instantiatePrepared($metadata, $this->planner->constructorPlan($metadata));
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

        $args = $this->invoker->resolveArguments($plan, $class);

        if ($args instanceof Future) {
            return $this->invoker->chain(
                $args,
                static function (array $resolved) use ($class): object {
                    return new $class(...$resolved);
                },
            );
        }

        return new $class(...$args);
    }
}
