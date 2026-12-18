<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use Renesans\Http\Router;
use Renesans\OpenApi\Internal\OperationGenerator;

final class OpenApiGenerator
{
    private readonly OpenApi $openApi;

    private readonly SchemaGenerator $schemaGenerator;

    private readonly RouteRegistry $routes;

    private readonly OperationGenerator $operationGenerator;

    public function __construct(?SchemaGenerator $schemaGenerator = null, ?OpenApi $openApi = null)
    {
        $this->schemaGenerator = $schemaGenerator ?? new SchemaGenerator();
        $this->openApi = $openApi ?? new OpenApiBuilder();
        $this->routes = new RouteRegistry();
        $this->operationGenerator = new OperationGenerator($this->schemaGenerator);
    }

    public static function fromRouter(Router $router, ?callable $handlerMetadataResolver = null): self
    {
        $generator = new self();
        $generator->addRouter($router, $handlerMetadataResolver);

        return $generator;
    }

    public function schemaGenerator(): SchemaGenerator
    {
        return $this->schemaGenerator;
    }

    public function builder(): OpenApi
    {
        return $this->openApi;
    }

    /**
     * @return list<OpenApiRoute>
     */
    public function routes(): array
    {
        return $this->routes->routes();
    }

    /**
     * @param array<string, mixed>|null $contact
     * @param array<string, mixed>|null $license
     */
    public function info(
        string $title,
        string $version,
        ?string $description = null,
        ?string $termsOfService = null,
        ?array $contact = null,
        ?array $license = null,
    ): self {
        $this->openApi->info($title, $version, $description, $termsOfService, $contact, $license);

        return $this;
    }

    /**
     * @param array<string, mixed> $variables
     */
    public function server(string $url, ?string $description = null, array $variables = []): self
    {
        $this->openApi->server($url, $description, $variables);

        return $this;
    }

    /**
     * @param array<string, mixed>|null $externalDocs
     */
    public function tag(string $name, ?string $description = null, ?array $externalDocs = null): self
    {
        $this->openApi->tag($name, $description, $externalDocs);

        return $this;
    }

    public function securityScheme(string $name, SecurityScheme $scheme): self
    {
        $this->openApi->securityScheme($name, $scheme);

        return $this;
    }

    /**
     * @param list<array<string, list<string>>> $requirements
     */
    public function defaultSecurity(array $requirements): self
    {
        $this->openApi->defaultSecurity($requirements);

        return $this;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function componentSchema(string $name, array $schema): self
    {
        $this->openApi->componentsSchema($name, $schema);

        return $this;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function schema(string $name, array $schema): self
    {
        $this->openApi->componentsSchema($name, $schema);

        return $this;
    }

    /**
     * @param array<string, mixed> $response
     */
    public function componentResponse(string $name, array $response): self
    {
        $this->openApi->componentResponse($name, $response);

        return $this;
    }

    /**
     * @param array<string, mixed> $parameter
     */
    public function componentParameter(string $name, array $parameter): self
    {
        $this->openApi->componentParameter($name, $parameter);

        return $this;
    }

    /**
     * @param callable|array<int|string, mixed>|string|null $handler
     * @param array<string, mixed> $metadata
     */
    public function route(string $method, string $path, mixed $handler = null, array $metadata = []): self
    {
        $this->routes->add($method, $path, $handler, $metadata);

        return $this;
    }

    /**
     * @param callable|array<int|string, mixed>|string|null $handler
     * @param array<string, mixed> $metadata
     */
    public function registerRoute(string $method, string $path, mixed $handler = null, array $metadata = []): self
    {
        return $this->route($method, $path, $handler, $metadata);
    }

    public function addRoute(OpenApiRoute $route): self
    {
        $this->routes->addRoute($route);

        return $this;
    }

    /**
     * @param callable(OpenApiRoute): mixed $handlerMetadataResolver
     */
    public function addRouter(Router $router, ?callable $handlerMetadataResolver = null): self
    {
        $registry = RouteRegistry::fromRouter($router, $handlerMetadataResolver);

        foreach ($registry->routes() as $route) {
            $this->routes->addRoute($route);
        }

        return $this;
    }

    public function generate(): Document
    {
        $builder = clone $this->openApi;
        $this->operationGenerator->reset();

        foreach ($this->routes->routes() as $route) {
            $methods = $route->method === '*'
                ? ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']
                : [$route->method];

            foreach ($methods as $method) {
                $effectiveRoute = $route->method === '*' ? $route->withMethod($method) : $route;
                $generated = $this->operationGenerator->generate($effectiveRoute);

                if ($generated === null) {
                    continue;
                }

                $builder->path($generated['path'], $generated['method'], $generated['operation']);
            }
        }

        foreach ($this->schemaGenerator->components() as $name => $schema) {
            $builder->componentsSchema($name, $schema);
        }

        return $builder->build();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->generate()->toArray();
    }

    public function toJson(int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): string
    {
        return $this->generate()->toJson($flags);
    }
}
