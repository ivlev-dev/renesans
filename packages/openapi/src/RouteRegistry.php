<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use InvalidArgumentException;
use ReflectionProperty;
use Renesans\Http\Router;
use RuntimeException;
use Throwable;

final class RouteRegistry
{
    private static ?ReflectionProperty $routesProperty = null;

    /** @var list<OpenApiRoute> */
    private array $routes = [];

    /**
     * @param callable|array<int|string, mixed>|string|null $handler
     * @param array<string, mixed> $metadata
     */
    public function add(string $method, string $path, mixed $handler = null, array $metadata = []): self
    {
        $this->routes[] = new OpenApiRoute($method, $path, $handler, $metadata);

        return $this;
    }

    public function addRoute(OpenApiRoute $route): self
    {
        $this->routes[] = $route;

        return $this;
    }

    /**
     * @return list<OpenApiRoute>
     */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * @param callable(OpenApiRoute): mixed $handlerMetadataResolver
     */
    public static function fromRouter(Router $router, ?callable $handlerMetadataResolver = null): self
    {
        $registry = new self();

        try {
            $property = self::$routesProperty ??= new ReflectionProperty(Router::class, 'routes');
            $rawRoutes = $property->getValue($router);
        } catch (Throwable $exception) {
            throw new RuntimeException('Unable to read routes from Router', 0, $exception);
        }

        if (!is_array($rawRoutes)) {
            throw new RuntimeException('Router routes storage has an unexpected format');
        }

        foreach ($rawRoutes as $rawRoute) {
            if (!is_array($rawRoute)) {
                throw new RuntimeException('Router route entry has an unexpected format');
            }

            $method = $rawRoute['method'] ?? null;
            $path = $rawRoute['path'] ?? null;
            $handler = $rawRoute['handler'] ?? null;

            if (!is_string($method) || !is_string($path)) {
                throw new RuntimeException('Router route entry is missing method or path');
            }

            $route = new OpenApiRoute($method, $path, $handler);

            if ($handlerMetadataResolver !== null) {
                $metadata = $handlerMetadataResolver($route);

                if (!is_array($metadata)) {
                    throw new InvalidArgumentException('Handler metadata resolver must return an array');
                }

                /** @var array<string, mixed> $metadata */
                $route = new OpenApiRoute($method, $path, $handler, $metadata);
            }

            $registry->addRoute($route);
        }

        return $registry;
    }
}
