<?php

declare(strict_types=1);

namespace Renesans\DI\Internal;

use Closure;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\DI\Exception\CoroutineRequiredException;
use Renesans\DI\Exception\DIException;
use Renesans\DI\Exception\NotFoundException;
use Renesans\DI\Exception\UnresolvableParameterException;
use Renesans\EventLoop\EventLoop;

/**
 * Plans and invokes callables with autowired arguments, user overrides and
 * asynchronous dependency resolution.
 *
 * @internal
 */
final class Invoker
{
    /**
     * @param \Closure(string): mixed $resolver
     */
    public function __construct(
        private readonly ReflectionPlanner $planner,
        private readonly Closure $resolver,
        private readonly EventLoop $loop,
    ) {
    }

    /**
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

    public function invokeFactory(Definition $definition): mixed
    {
        $callable = $definition->factory;

        if (!is_callable($callable)) {
            throw new DIException("Factory for service '{$definition->id}' is not callable");
        }

        $plan = $definition->plan ??= $this->planner->planForCallable($callable);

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
     * @param callable|array<mixed>|string $callable
     * @return array{0: callable, 1: list<ParameterDescriptor>, 2: string}
     */
    private function prepareInvocation(callable|array|string $callable, bool $inCoroutine): array
    {
        if ($callable instanceof Closure) {
            return [$callable, $this->planner->closurePlan($callable), 'Closure'];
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

            return [$callable, $this->planner->functionPlan($callable), $callable];
        }

        if (is_object($callable) && method_exists($callable, '__invoke')) {
            $class = $callable::class;
            [$metadata, $plan] = $this->planner->methodInfo($class, '__invoke');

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

        [$metadata, $plan] = $this->planner->methodInfo($class, $method);

        if (!$metadata->isPublic) {
            throw new DIException("Method '$class::$method' is not public");
        }

        if (!is_object($target) && !$metadata->isStatic) {
            $instance = ($this->resolver)($class);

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
     * @param list<ParameterDescriptor> $plan
     * @param array<string, mixed> $overrides
     * @return list<mixed>|Future<list<mixed>>
     */
    public function resolveArguments(array $plan, string $context, array $overrides = []): array|Future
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
                                $value = ($this->resolver)($candidate);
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
                return ($this->resolver)($descriptor->injectId);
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
            return ($this->resolver)($candidate);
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
                return ($this->resolver)($candidate);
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
    public function chain(Future $source, callable $onFulfilled): Future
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
     * @param Deferred<mixed> $deferred
     */
    private function isDeferredSettled(Deferred $deferred): bool
    {
        return $deferred->isSettled();
    }
}
