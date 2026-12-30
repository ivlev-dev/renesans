<?php

declare(strict_types=1);

namespace Renesans\Http\Tests\Support;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\Stream;

final class ForeignResponse implements ResponseInterface
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        private int $status = 200,
        private array $headers = [],
        private mixed $body = '',
        private string $reason = '',
        private string $version = '1.1',
    ) {
        if (!$body instanceof StreamInterface) {
            $this->body = new Stream((string) $body);
        }
    }

    public function getProtocolVersion(): string
    {
        return $this->version;
    }

    public function withProtocolVersion(string $version): static
    {
        $new = clone $this;
        $new->version = $version;

        return $new;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[$name]) || isset($this->headers[\strtolower($name)]);
    }

    /**
     * @return list<string>
     */
    public function getHeader(string $name): array
    {
        return $this->headers[$name] ?? $this->headers[\strtolower($name)] ?? [];
    }

    public function getHeaderLine(string $name): string
    {
        return \implode(', ', $this->getHeader($name));
    }

    public function withHeader(string $name, mixed $value): static
    {
        $new = clone $this;
        $new->headers[$name] = self::normalizeHeaderValues($value);

        return $new;
    }

    public function withAddedHeader(string $name, mixed $value): static
    {
        $new = clone $this;
        $values = [...$this->getHeader($name), ...self::normalizeHeaderValues($value)];
        $new->headers[$name] = $values;

        return $new;
    }

    /**
     * @return list<string>
     */
    private static function normalizeHeaderValues(mixed $value): array
    {
        if (!\is_array($value)) {
            return [(string) $value];
        }

        $values = [];

        foreach ($value as $item) {
            $values[] = (string) $item;
        }

        return $values;
    }

    public function withoutHeader(string $name): static
    {
        $new = clone $this;
        unset($new->headers[$name], $new->headers[\strtolower($name)]);

        return $new;
    }

    public function getBody(): StreamInterface
    {
        return $this->body;
    }

    public function withBody(StreamInterface $body): static
    {
        $new = clone $this;
        $new->body = $body;

        return $new;
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function withStatus(int $code, string $reasonPhrase = ''): static
    {
        $new = clone $this;
        $new->status = $code;
        $new->reason = $reasonPhrase;

        return $new;
    }

    public function getReasonPhrase(): string
    {
        return $this->reason;
    }
}
