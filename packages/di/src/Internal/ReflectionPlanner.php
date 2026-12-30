<?php

declare(strict_types=1);

namespace Renesans\DI\Internal;

use Closure;
use Renesans\DI\Exception\DIException;
use Renesans\DI\Exception\NotFoundException;
use Renesans\Reflection\ClassMetadata;
use Renesans\Reflection\Exception\ClassNotFoundException;
use Renesans\Reflection\Exception\MemberNotFoundException;
use Renesans\Reflection\MethodMetadata;
use Renesans\Reflection\ReflectionCache;

/**
 * Caches reflection metadata and parameter plans for classes, methods, functions
 * and closures so the container resolves every callable signature at most once.
 *
 * @internal
 */
final class ReflectionPlanner
{
    private readonly ReflectionCache $reflection;

    private readonly PlanBuilder $planBuilder;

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

    /** @var array<string, true> */
    private array $missingClasses = [];

    /** @var array<string, true> */
    private array $nonInstantiableClasses = [];

    /** @var array<string, list<ParameterDescriptor>> */
    private array $functionPlans = [];

    /** @var \WeakMap<Closure, list<ParameterDescriptor>> */
    private \WeakMap $closurePlans;

    public function __construct(?ReflectionCache $reflection = null)
    {
        $this->reflection = $reflection ?? new ReflectionCache();
        $this->planBuilder = new PlanBuilder();
        $this->closurePlans = new \WeakMap();
    }

    public function reflection(): ReflectionCache
    {
        return $this->reflection;
    }

    public function lookupMetadata(string $class): ClassMetadata
    {
        $normalized = ltrim($class, '\\');
        $key = strtolower($normalized);

        if (isset($this->classMetadata[$key])) {
            return $this->classMetadata[$key];
        }

        if (isset($this->missingClasses[$key])) {
            throw new NotFoundException("Service or class '$class' is not registered and does not exist");
        }

        try {
            $metadata = $this->reflection->class($normalized);
        } catch (ClassNotFoundException $error) {
            $this->missingClasses[$key] = true;

            throw new NotFoundException(
                "Service or class '$class' is not registered and does not exist",
                0,
                $error,
            );
        }

        $this->classMetadata[$key] = $metadata;

        return $metadata;
    }

    public function metadataFor(string $class): ClassMetadata
    {
        $key = strtolower(ltrim($class, '\\'));

        if (isset($this->nonInstantiableClasses[$key])) {
            throw new NotFoundException(
                "Service or class '$class' is not instantiable and is not registered in the container",
            );
        }

        $metadata = $this->lookupMetadata($class);

        if (!$metadata->isInstantiable) {
            $this->nonInstantiableClasses[$key] = true;

            throw new NotFoundException(
                "Service or class '$class' is not instantiable and is not registered in the container",
            );
        }

        return $metadata;
    }

    /**
     * @return array{0: ClassMetadata, 1: list<ParameterDescriptor>}
     */
    public function classPlan(string $class): array
    {
        $key = strtolower(ltrim($class, '\\'));

        if (isset($this->classPlans[$key])) {
            return $this->classPlans[$key];
        }

        $metadata = $this->metadataFor($class);
        $plan = $this->constructorPlan($metadata);

        return $this->classPlans[$key] = [$metadata, $plan];
    }

    /**
     * @return list<ParameterDescriptor>
     */
    public function constructorPlan(ClassMetadata $metadata): array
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

    public function simpleClass(string $key): ?string
    {
        return $this->simpleClasses[$key] ?? null;
    }

    /**
     * @param class-string $class
     */
    public function rememberSimpleClass(string $key, string $class): void
    {
        $this->simpleClasses[$key] = $class;
    }

    /**
     * @return list<ParameterDescriptor>
     */
    public function closurePlan(Closure $closure): array
    {
        if (isset($this->closurePlans[$closure])) {
            return $this->closurePlans[$closure];
        }

        $plan = $this->planBuilder->fromClosure($closure);

        return $this->closurePlans[$closure] = $plan;
    }

    /**
     * @return array{0: MethodMetadata, 1: list<ParameterDescriptor>}
     */
    public function methodInfo(string $class, string $method): array
    {
        $key = strtolower($class) . '::' . strtolower($method);

        if (isset($this->methodInfo[$key])) {
            return $this->methodInfo[$key];
        }

        $metadata = $this->methodMetadata($class, $method);
        $plan = $this->planForMethod($metadata);

        return $this->methodInfo[$key] = [$metadata, $plan];
    }

    public function methodMetadata(string $class, string $method): MethodMetadata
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

    /**
     * @return list<ParameterDescriptor>
     */
    public function planForMethod(MethodMetadata $method): array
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
    public function functionPlan(string $function): array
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
    public function planForCallable(mixed $callable): array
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
}
