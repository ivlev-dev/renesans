<?php

declare(strict_types=1);

namespace Renesans\Http;

use InvalidArgumentException;

final class PushRequest
{
    private const string TOKEN_CHARS = "!#$%&'*+-.^_`|~0123456789abcdefghijklmnopqrstuvwxyz";

    /** @var array<string, list<string>> */
    public readonly array $headers;

    public readonly string $method;

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        public readonly string $path,
        string $method = 'GET',
        array $headers = [],
    ) {
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidArgumentException('Push request path must start with "/"');
        }

        if (\strcspn($path, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x20\x7F#") !== \strlen($path)) {
            throw new InvalidArgumentException('Push request path contains invalid characters');
        }

        $normalizedMethod = \strtoupper($method);

        if ($normalizedMethod !== 'GET' && $normalizedMethod !== 'HEAD') {
            throw new InvalidArgumentException('Push request method must be GET or HEAD');
        }

        $this->method = $normalizedMethod;

        $normalizedHeaders = [];

        foreach ($headers as $name => $values) {
            $normalized = self::normalizeHeaderName($name);
            $list = self::normalizeHeaderValues($values);
            $normalizedHeaders[$normalized] = \array_merge($normalizedHeaders[$normalized] ?? [], $list);
        }

        $this->headers = $normalizedHeaders;
    }

    private static function normalizeHeaderName(mixed $name): string
    {
        if (!\is_string($name)) {
            throw new InvalidArgumentException('Push request header name must be a string');
        }

        $normalized = \strtolower($name);

        if ($normalized === '' || \strspn($normalized, self::TOKEN_CHARS) !== \strlen($normalized)) {
            throw new InvalidArgumentException('Invalid push request header name: ' . $name);
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private static function normalizeHeaderValues(mixed $values): array
    {
        if (\is_string($values)) {
            $values = [$values];
        }

        if (!\is_array($values)) {
            throw new InvalidArgumentException('Push request header values must be a string or a list of strings');
        }

        $list = [];

        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new InvalidArgumentException('Push request header values must be strings');
            }

            if (\str_contains($value, "\0") || \str_contains($value, "\r") || \str_contains($value, "\n")) {
                throw new InvalidArgumentException('Invalid push request header value');
            }

            $list[] = $value;
        }

        return $list;
    }
}
