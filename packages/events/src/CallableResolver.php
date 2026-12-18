<?php

declare(strict_types=1);

namespace Renesans\Events;

use Renesans\Events\Exception\InvalidListenerException;

final class CallableResolver implements CallableResolverInterface
{
    /** @var array<string, string|null> */
    private array $classErrors = [];

    /** @var array<string, callable> */
    private array $callableCache = [];

    public function resolve(callable|string $listener): callable
    {
        if (!\is_string($listener)) {
            return $listener;
        }

        $listener = \trim($listener);

        if ($listener === '') {
            throw new InvalidListenerException('Listener must not be empty');
        }

        if (isset($this->callableCache[$listener])) {
            return $this->callableCache[$listener];
        }

        if (\is_callable($listener)) {
            $callable = \Closure::fromCallable($listener);

            if (\count($this->callableCache) < 256) {
                $this->callableCache[$listener] = $callable;
            }

            return $callable;
        }

        if (\str_contains($listener, '::')) {
            $parts = \explode('::', $listener, 2);
            $class = $parts[0];
            $method = $parts[1];

            if ($class === '' || $method === '') {
                throw new InvalidListenerException("Invalid listener '{$listener}'");
            }

            if (!\class_exists($class)) {
                throw new InvalidListenerException("Listener class '{$class}' does not exist");
            }

            $instance = $this->instantiate($class);

            if (!\is_callable([$instance, $method])) {
                throw new InvalidListenerException("Listener method '{$listener}' is not callable");
            }

            return \Closure::fromCallable([$instance, $method]);
        }

        if (!\class_exists($listener)) {
            throw new InvalidListenerException("Listener '{$listener}' is not callable and class does not exist");
        }

        $instance = $this->instantiate($listener);

        if (!\is_callable($instance)) {
            throw new InvalidListenerException("Listener class '{$listener}' must be invokable");
        }

        return \Closure::fromCallable($instance);
    }

    private function instantiate(string $class): object
    {
        if (!\class_exists($class)) {
            throw new InvalidListenerException("Listener class '{$class}' does not exist");
        }

        if (\array_key_exists($class, $this->classErrors)) {
            $error = $this->classErrors[$class];

            if ($error !== null) {
                throw new InvalidListenerException($error);
            }

            return new $class();
        }

        $reflection = new \ReflectionClass($class);

        if (!$reflection->isInstantiable()) {
            $error = "Listener class '{$class}' is not instantiable";
            $this->storeClassError($class, $error);
            throw new InvalidListenerException($error);
        }

        $constructor = $reflection->getConstructor();

        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            $error = "Listener class '{$class}' requires constructor arguments; use a custom callable resolver";
            $this->storeClassError($class, $error);
            throw new InvalidListenerException($error);
        }

        $this->storeClassError($class, null);

        return new $class();
    }

    private function storeClassError(string $class, ?string $error): void
    {
        if (\count($this->classErrors) >= 256) {
            $this->classErrors = [];
        }

        $this->classErrors[$class] = $error;
    }
}
