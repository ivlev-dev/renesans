<?php

declare(strict_types=1);

namespace Renesans\Http\Tests\Support;

final class Http2Response
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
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
        return $this->getHeaderValues($name)[0] ?? null;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[\strtolower($name)]);
    }
}
