<?php

declare(strict_types=1);

namespace Renesans\Http\Message\Internal;

use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\Stream;

trait MessageTrait
{
    /**
     * @var array<string, array{name: string, values: list<string>}>
     */
    protected array $headers = [];

    protected string $protocolVersion = '1.1';

    protected StreamInterface $body;

    /**
     * @param array<string, mixed> $headers
     */
    protected function initializeMessage(array $headers, mixed $body, string $version): void
    {
        foreach ($headers as $name => $value) {
            if (is_string($value)) {
                $key = Header::key($name);
                $valueLength = strlen($value);

                if (strcspn($value, "\r\n") !== $valueLength) {
                    throw new InvalidArgumentException('Header value must not contain CR or LF characters');
                }

                $this->headers[$key] = ['name' => $name, 'values' => [trim($value)]];

                continue;
            }

            $this->setHeaderValues($name, $this->normalizeHeaderValues($value));
        }

        $this->protocolVersion = $version === '' ? '1.1' : $version;
        $this->body = self::coerceBody($body);
    }

    protected static function coerceBody(mixed $body): StreamInterface
    {
        if ($body instanceof StreamInterface) {
            return $body;
        }
        if ($body === null) {
            return new Stream('');
        }
        if (is_string($body)) {
            return new Stream($body);
        }
        if (is_resource($body) && get_resource_type($body) === 'stream') {
            return new Stream($body);
        }
        throw new InvalidArgumentException('Body must be a string, stream resource, StreamInterface or null');
    }

    /**
     * @return list<string>
     */
    private function normalizeHeaderValues(mixed $value): array
    {
        if (is_string($value) || is_int($value) || is_float($value) || $value instanceof \Stringable) {
            $string = (string) $value;
            $length = strlen($string);

            if (strcspn($string, "\r\n") !== $length) {
                throw new InvalidArgumentException('Header value must not contain CR or LF characters');
            }

            return [trim($string)];
        }

        if (!is_array($value)) {
            throw new InvalidArgumentException('Header value must be a string or an array of strings');
        }

        $normalized = [];

        foreach ($value as $item) {
            if (!is_string($item) && !is_int($item) && !is_float($item) && !$item instanceof \Stringable) {
                throw new InvalidArgumentException('Header value must be a string or an array of strings');
            }

            $string = (string) $item;
            $length = strlen($string);

            if (strcspn($string, "\r\n") !== $length) {
                throw new InvalidArgumentException('Header value must not contain CR or LF characters');
            }

            $normalized[] = trim($string);
        }

        return $normalized;
    }

    /**
     * @param list<string> $values
     */
    protected function setHeaderValues(string $name, array $values): void
    {
        $this->headers[Header::key($name)] = ['name' => $name, 'values' => $values];
    }

    public function getProtocolVersion(): string
    {
        return $this->protocolVersion;
    }

    public function withProtocolVersion(string $version): static
    {
        $version = $version === '' ? '1.1' : $version;
        if ($version === $this->protocolVersion) {
            return $this;
        }

        $new = clone $this;
        $new->protocolVersion = $version;
        return $new;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getHeaders(): array
    {
        $result = [];
        foreach ($this->headers as $header) {
            $result[$header['name']] = $header['values'];
        }
        return $result;
    }

    /**
     * @internal
     * @return array<string, array{name: string, values: list<string>}>
     */
    public function getHeaderMap(): array
    {
        return $this->headers;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    /**
     * @return list<string>
     */
    public function getHeader(string $name): array
    {
        $key = strtolower($name);
        return isset($this->headers[$key]) ? $this->headers[$key]['values'] : [];
    }

    public function getHeaderLine(string $name): string
    {
        $header = $this->headers[strtolower($name)] ?? null;

        if ($header === null) {
            return '';
        }

        $values = $header['values'];

        return \count($values) === 1 ? $values[0] : implode(', ', $values);
    }

    /**
     * @param string|list<string> $value
     */
    public function withHeader($name, $value): static
    {
        $key = Header::key($name);
        $values = $this->normalizeHeaderValues($value);

        if (isset($this->headers[$key]) && $this->headers[$key]['values'] === $values) {
            return $this;
        }

        $new = clone $this;
        $new->headers[$key] = ['name' => $name, 'values' => $values];
        return $new;
    }

    /**
     * @param string|list<string> $value
     */
    public function withAddedHeader($name, $value): static
    {
        $key = Header::key($name);
        $values = $this->normalizeHeaderValues($value);

        $existing = $this->headers[$key] ?? ['name' => $name, 'values' => []];
        $merged = array_merge($existing['values'], $values);

        $new = clone $this;
        $new->headers[$key] = ['name' => $existing['name'], 'values' => $merged];
        return $new;
    }

    public function withoutHeader(string $name): static
    {
        $key = strtolower($name);
        if (!isset($this->headers[$key])) {
            return $this;
        }

        $new = clone $this;
        unset($new->headers[$key]);
        return $new;
    }

    public function getBody(): StreamInterface
    {
        return $this->body;
    }

    public function withBody(StreamInterface $body): static
    {
        if ($body === $this->body) {
            return $this;
        }

        $new = clone $this;
        $new->body = $body;
        return $new;
    }
}
