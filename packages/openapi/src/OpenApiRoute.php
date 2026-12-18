<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use InvalidArgumentException;

final readonly class OpenApiRoute
{
    public string $method;

    public string $path;

    /**
     * @param callable|array<int|string, mixed>|string|null $handler
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        string $method,
        string $path,
        public mixed $handler = null,
        public array $metadata = [],
    ) {
        $normalizedMethod = strtoupper(trim($method));

        if ($normalizedMethod === '') {
            throw new InvalidArgumentException('Route method must not be empty');
        }

        if ($normalizedMethod === 'ANY') {
            $normalizedMethod = '*';
        }

        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('Route path must start with "/"');
        }

        $this->method = $normalizedMethod;
        $this->path = $path;
    }

    public function withMethod(string $method): self
    {
        return new self($method, $this->path, $this->handler, $this->metadata);
    }
}
