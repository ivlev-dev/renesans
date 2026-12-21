<?php

declare(strict_types=1);

namespace Renesans\Events;

use Psr\Container\ContainerInterface;
use ReflectionMethod;
use Renesans\Events\Exception\InvalidListenerException;
use Throwable;

final class ContainerCallableResolver implements CallableResolverInterface
{
    private readonly CallableResolverInterface $fallback;

    public function __construct(
        private readonly ContainerInterface $container,
        ?CallableResolverInterface $fallback = null,
    ) {
        $this->fallback = $fallback ?? new CallableResolver();
    }

    public function resolve(callable|string $listener): callable
    {
        if (!\is_string($listener)) {
            return $listener;
        }

        $trimmed = \trim($listener);

        if ($trimmed === '') {
            return $this->fallback->resolve($listener);
        }

        if (\str_contains($trimmed, '::')) {
            $parts = \explode('::', $trimmed, 2);
            $id = \trim($parts[0]);
            $method = \trim($parts[1]);

            if ($id === '' || $method === '') {
                return $this->fallback->resolve($trimmed);
            }

            if (\class_exists($id) && \method_exists($id, $method)) {
                $reflection = new ReflectionMethod($id, $method);

                if ($reflection->isPublic() && $reflection->isStatic()) {
                    return static function (mixed ...$arguments) use ($reflection): mixed {
                        return $reflection->invoke(null, ...$arguments);
                    };
                }
            }

            if ($this->container->has($id)) {
                $instance = $this->getService($id);

                if (!\is_object($instance) || !\is_callable([$instance, $method])) {
                    throw new InvalidListenerException("Listener method '{$trimmed}' is not callable");
                }

                return \Closure::fromCallable([$instance, $method]);
            }

            return $this->fallback->resolve($trimmed);
        }

        if ($this->container->has($trimmed)) {
            $resolved = $this->getService($trimmed);

            if (\is_callable($resolved)) {
                return \Closure::fromCallable($resolved);
            }

            throw new InvalidListenerException("Listener service '{$trimmed}' must be callable");
        }

        return $this->fallback->resolve($trimmed);
    }

    private function getService(string $id): mixed
    {
        try {
            return $this->container->get($id);
        } catch (Throwable $error) {
            throw new InvalidListenerException(
                "Unable to resolve listener service '{$id}': " . $error->getMessage(),
                0,
                $error,
            );
        }
    }
}
