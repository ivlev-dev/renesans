<?php

declare(strict_types=1);

namespace Renesans\Http\Routing;

use Closure;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use Renesans\Http\Routing\Exception\ControllerResolutionException;
use Throwable;

/**
 * Resolves callables, [ClassName::class, 'method'] pairs and "Class@method"
 * strings into an invokable controller plus its reflection metadata.
 */
final class ControllerResolver
{
    public function __construct(
        private ?ServiceResolverInterface $services = null,
    ) {
    }

    public function setServiceResolver(?ServiceResolverInterface $services): self
    {
        $this->services = $services;

        return $this;
    }

    public function getServiceResolver(): ?ServiceResolverInterface
    {
        return $this->services;
    }

    /**
     * @param callable|array<array-key, mixed>|RequestHandlerInterface $handler
     */
    public function resolve(callable|array|RequestHandlerInterface $handler): ResolvedController
    {
        if ($handler instanceof RequestHandlerInterface) {
            $reflection = new ReflectionMethod($handler, 'handle');

            return new ResolvedController($reflection, $handler->handle(...));
        }

        if (\is_array($handler)) {
            return $this->resolveArray($handler);
        }

        if ($handler instanceof Closure) {
            return new ResolvedController(new ReflectionFunction($handler), $handler);
        }

        if (\is_object($handler)) {
            if (!\method_exists($handler, '__invoke')) {
                throw ControllerResolutionException::forHandler($handler, 'Object is not invokable');
            }

            $reflection = new ReflectionMethod($handler, '__invoke');

            if (!$reflection->isPublic()) {
                throw ControllerResolutionException::forHandler($handler, 'Method __invoke must be public');
            }

            return new ResolvedController($reflection, Closure::fromCallable($handler));
        }

        if (\is_string($handler)) {
            return $this->resolveString($handler);
        }

        throw ControllerResolutionException::forHandler($handler, 'Unsupported handler type');
    }

    /**
     * @param array<array-key, mixed> $handler
     */
    private function resolveArray(array $handler): ResolvedController
    {
        if (\count($handler) !== 2 || !\array_key_exists(0, $handler) || !\array_key_exists(1, $handler)) {
            throw ControllerResolutionException::forHandler($handler, 'Controller array must be [class-or-object, method]');
        }

        $target = $handler[0];
        $method = $handler[1];

        if (!\is_string($method) || $method === '') {
            throw ControllerResolutionException::forHandler($handler, 'Controller method name must be a non-empty string');
        }

        if (\is_object($target)) {
            return $this->resolveObjectMethod($target, $method);
        }

        if (\is_string($target)) {
            return $this->resolveClassMethod($target, $method);
        }

        throw ControllerResolutionException::forHandler($handler, 'Controller target must be a class name or object');
    }

    private function resolveString(string $handler): ResolvedController
    {
        if (\str_contains($handler, '@')) {
            $parts = \explode('@', $handler, 2);

            if ($parts[0] === '' || $parts[1] === '') {
                throw ControllerResolutionException::forHandler($handler, 'Malformed "Class@method" handler');
            }

            return $this->resolveClassMethod($parts[0], $parts[1]);
        }

        if (\str_contains($handler, '::')) {
            $parts = \explode('::', $handler, 2);

            if ($parts[0] === '' || $parts[1] === '') {
                throw ControllerResolutionException::forHandler($handler, 'Malformed "Class::method" handler');
            }

            return $this->resolveClassMethod($parts[0], $parts[1]);
        }

        if (\function_exists($handler)) {
            $closure = Closure::fromCallable($handler);

            return new ResolvedController(new ReflectionFunction($closure), $closure);
        }

        if (\class_exists($handler)) {
            return $this->resolveClassMethod($handler, '__invoke');
        }

        if (\is_callable($handler)) {
            $closure = Closure::fromCallable($handler);

            return new ResolvedController(new ReflectionFunction($closure), $closure);
        }

        throw ControllerResolutionException::forHandler($handler, 'Handler is not callable');
    }

    private function resolveObjectMethod(object $target, string $method): ResolvedController
    {
        if (!\method_exists($target, $method)) {
            throw ControllerResolutionException::forHandler($target, \sprintf('Method %s::%s() does not exist', $target::class, $method));
        }

        try {
            $reflection = new ReflectionMethod($target, $method);
        } catch (ReflectionException $error) {
            throw ControllerResolutionException::forHandler($target, $error->getMessage());
        }

        if (!$reflection->isPublic()) {
            throw ControllerResolutionException::forHandler($target, \sprintf('Method %s::%s() must be public', $target::class, $method));
        }

        $callable = [$target, $method];

        if (!\is_callable($callable)) {
            throw ControllerResolutionException::forHandler($target, \sprintf('Method %s::%s() is not callable', $target::class, $method));
        }

        return new ResolvedController($reflection, Closure::fromCallable($callable));
    }

    private function resolveClassMethod(string $class, string $method): ResolvedController
    {
        if (!\class_exists($class)) {
            throw ControllerResolutionException::forHandler($class, \sprintf('Controller class %s does not exist', $class));
        }

        try {
            $reflection = new ReflectionMethod($class, $method);
        } catch (ReflectionException $error) {
            throw ControllerResolutionException::forHandler($class, $error->getMessage());
        }

        if (!$reflection->isPublic()) {
            throw ControllerResolutionException::forHandler($class, \sprintf('Method %s::%s() must be public', $class, $method));
        }

        if ($reflection->isStatic()) {
            $callable = [$class, $method];

            if (!\is_callable($callable)) {
                throw ControllerResolutionException::forHandler($class, \sprintf('Method %s::%s() is not callable', $class, $method));
            }

            return new ResolvedController($reflection, Closure::fromCallable($callable));
        }

        $instance = $this->instantiate($class);
        $callable = [$instance, $method];

        if (!\is_callable($callable)) {
            throw ControllerResolutionException::forHandler($class, \sprintf('Method %s::%s() is not callable', $class, $method));
        }

        return new ResolvedController($reflection, Closure::fromCallable($callable));
    }

    /**
     * @param class-string $class
     */
    private function instantiate(string $class): object
    {
        if ($this->services !== null && $this->services->has($class)) {
            $service = $this->services->get($class);

            if (!\is_object($service) || !$service instanceof $class) {
                throw ControllerResolutionException::forHandler(
                    $class,
                    \sprintf('Service %s must be an instance of %s', $class, $class),
                );
            }

            return $service;
        }

        try {
            $reflection = new ReflectionClass($class);

            if (!$reflection->isInstantiable()) {
                throw ControllerResolutionException::forHandler($class, 'Class is not instantiable');
            }

            $instance = $reflection->newInstance();
        } catch (ControllerResolutionException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw ControllerResolutionException::forHandler($class, $error->getMessage());
        }

        return $instance;
    }
}
