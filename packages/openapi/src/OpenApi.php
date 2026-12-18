<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use InvalidArgumentException;

class OpenApi
{
    /** @var array<string, mixed> */
    private array $info;

    /** @var list<array<string, mixed>> */
    private array $servers = [];

    /** @var list<array<string, mixed>> */
    private array $tags = [];

    /** @var array<string, array<string, mixed>> */
    private array $securitySchemes = [];

    /** @var list<array<string, list<string>>> */
    private array $security = [];

    /** @var array<string, array<string, mixed>> */
    private array $componentSchemas = [];

    /** @var array<string, array<string, mixed>> */
    private array $componentResponses = [];

    /** @var array<string, array<string, mixed>> */
    private array $componentParameters = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $paths = [];

    public function __construct(string $title = 'API', string $version = '1.0.0', ?string $description = null)
    {
        $this->info = [
            'title' => $title,
            'version' => $version,
        ];

        if ($description !== null) {
            $this->info['description'] = $description;
        }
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
    ): static {
        if ($title === '') {
            throw new InvalidArgumentException('Info title must not be empty');
        }

        if ($version === '') {
            throw new InvalidArgumentException('Info version must not be empty');
        }

        $info = [
            'title' => $title,
            'version' => $version,
        ];

        if ($description !== null) {
            $info['description'] = $description;
        }

        if ($termsOfService !== null) {
            $info['termsOfService'] = $termsOfService;
        }

        if ($contact !== null) {
            $info['contact'] = $contact;
        }

        if ($license !== null) {
            $info['license'] = $license;
        }

        $this->info = $info;

        return $this;
    }

    /**
     * @param array<string, mixed> $variables
     */
    public function server(string $url, ?string $description = null, array $variables = []): static
    {
        if ($url === '') {
            throw new InvalidArgumentException('Server URL must not be empty');
        }

        $server = ['url' => $url];

        if ($description !== null) {
            $server['description'] = $description;
        }

        if ($variables !== []) {
            $server['variables'] = $variables;
        }

        $this->servers[] = $server;

        return $this;
    }

    /**
     * @param array<string, mixed>|null $externalDocs
     */
    public function tag(string $name, ?string $description = null, ?array $externalDocs = null): static
    {
        if ($name === '') {
            throw new InvalidArgumentException('Tag name must not be empty');
        }

        $tag = ['name' => $name];

        if ($description !== null) {
            $tag['description'] = $description;
        }

        if ($externalDocs !== null) {
            $tag['externalDocs'] = $externalDocs;
        }

        $this->tags[] = $tag;

        return $this;
    }

    public function securityScheme(string $name, SecurityScheme $scheme): static
    {
        if ($name === '') {
            throw new InvalidArgumentException('Security scheme name must not be empty');
        }

        $this->securitySchemes[$name] = $scheme->toArray();

        return $this;
    }

    /**
     * @param list<array<string, list<string>>> $requirements
     */
    public function defaultSecurity(array $requirements): static
    {
        $this->security = $requirements;

        return $this;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function componentsSchema(string $name, array $schema): static
    {
        if ($name === '') {
            throw new InvalidArgumentException('Component schema name must not be empty');
        }

        $this->componentSchemas[$name] = $schema;

        return $this;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function schema(string $name, array $schema): static
    {
        return $this->componentsSchema($name, $schema);
    }

    /**
     * @param array<string, mixed> $response
     */
    public function componentResponse(string $name, array $response): static
    {
        if ($name === '') {
            throw new InvalidArgumentException('Component response name must not be empty');
        }

        $this->componentResponses[$name] = $response;

        return $this;
    }

    /**
     * @param array<string, mixed> $parameter
     */
    public function componentParameter(string $name, array $parameter): static
    {
        if ($name === '') {
            throw new InvalidArgumentException('Component parameter name must not be empty');
        }

        $this->componentParameters[$name] = $parameter;

        return $this;
    }

    /**
     * @param array<string, mixed> $operation
     */
    public function path(string $path, string $method, array $operation): static
    {
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('OpenAPI path must start with "/"');
        }

        $normalizedMethod = strtolower(trim($method));

        if ($normalizedMethod === '') {
            throw new InvalidArgumentException('Operation method must not be empty');
        }

        if ($normalizedMethod === 'any' || $normalizedMethod === '*') {
            throw new InvalidArgumentException('Operation method must be a concrete HTTP method');
        }

        $this->paths[$path][$normalizedMethod] = $operation;

        return $this;
    }

    /**
     * @param array<string, mixed> $operation
     */
    public function operation(string $method, string $path, array $operation): static
    {
        return $this->path($path, $method, $operation);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function componentSchemas(): array
    {
        return $this->componentSchemas;
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function paths(): array
    {
        return $this->paths;
    }

    public function hasComponentSchema(string $name): bool
    {
        return isset($this->componentSchemas[$name]);
    }

    public function build(): Document
    {
        $root = [
            'openapi' => '3.1.0',
            'info' => $this->info,
        ];

        if ($this->servers !== []) {
            $root['servers'] = $this->servers;
        }

        if ($this->tags !== []) {
            $root['tags'] = $this->tags;
        }

        if ($this->security !== []) {
            $root['security'] = $this->security;
        }

        $components = [];

        if ($this->componentSchemas !== []) {
            $components['schemas'] = $this->componentSchemas;
        }

        if ($this->componentResponses !== []) {
            $components['responses'] = $this->componentResponses;
        }

        if ($this->componentParameters !== []) {
            $components['parameters'] = $this->componentParameters;
        }

        if ($this->securitySchemes !== []) {
            $components['securitySchemes'] = $this->securitySchemes;
        }

        if ($components !== []) {
            $root['components'] = $components;
        }

        $root['paths'] = $this->paths;

        return new Document($root);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->build()->toArray();
    }

    public function toJson(int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): string
    {
        return $this->build()->toJson($flags);
    }
}
