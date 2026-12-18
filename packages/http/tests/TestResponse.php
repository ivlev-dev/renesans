<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

final class TestResponse
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public readonly string $protocolVersion,
        public readonly int $status,
        public readonly string $reason,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[\strtolower($name)]);
    }

    /**
     * @return list<string>
     */
    public function getHeaderValues(string $name): array
    {
        return $this->headers[\strtolower($name)] ?? [];
    }

    public function getHeader(string $name): ?string
    {
        $values = $this->getHeaderValues($name);

        return $values[0] ?? null;
    }

    public function getHeaderLine(string $name): string
    {
        return \implode(', ', $this->getHeaderValues($name));
    }
}
