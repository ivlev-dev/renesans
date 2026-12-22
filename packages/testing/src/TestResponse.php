<?php

declare(strict_types=1);

namespace Renesans\Testing;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieParser;
use RuntimeException;

final class TestResponse
{
    private readonly int $status;

    /**
     * @var array<string, list<string>>
     */
    private readonly array $headers;

    private readonly string $body;

    private bool $jsonDecoded = false;

    private mixed $jsonValue = null;

    public function __construct(
        private readonly ResponseInterface $response,
    ) {
        $this->status = $response->getStatusCode();
        $this->body = self::snapshotBody($response);
        $headers = [];

        foreach ($response->getHeaders() as $name => $values) {
            $list = [];

            foreach ($values as $value) {
                $list[] = (string) $value;
            }

            $headers[strtolower($name)] = $list;
        }

        $this->headers = $headers;
    }

    public function getResponse(): ResponseInterface
    {
        return $this->response;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function statusCode(): int
    {
        return $this->status;
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function isSuccessful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function isOk(): bool
    {
        return $this->status === 200;
    }

    public function isCreated(): bool
    {
        return $this->status === 201;
    }

    public function isNoContent(): bool
    {
        return $this->status === 204;
    }

    public function isRedirect(): bool
    {
        return $this->status >= 300 && $this->status < 400;
    }

    public function isClientError(): bool
    {
        return $this->status >= 400 && $this->status < 500;
    }

    public function isServerError(): bool
    {
        return $this->status >= 500 && $this->status < 600;
    }

    /**
     * @return array<string, list<string>>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function hasHeader(string $name): bool
    {
        return array_key_exists(strtolower($name), $this->headers);
    }

    /**
     * @return list<string>
     */
    public function headerValues(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    public function header(string $name): ?string
    {
        return $this->headerValues($name)[0] ?? null;
    }

    public function headerLine(string $name): string
    {
        return implode(', ', $this->headerValues($name));
    }

    public function body(): string
    {
        return $this->body;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function text(): string
    {
        return $this->body;
    }

    /**
     * @return list<string>
     */
    public function setCookieHeaders(): array
    {
        return $this->headerValues('Set-Cookie');
    }

    /**
     * @return list<Cookie>
     */
    public function cookies(): array
    {
        $parser = new CookieParser();
        $cookies = [];

        foreach ($this->setCookieHeaders() as $header) {
            $cookie = $parser->parseSetCookieHeader($header);

            if ($cookie !== null) {
                $cookies[] = $cookie;
            }
        }

        return $cookies;
    }

    public function cookie(string $name): ?Cookie
    {
        $found = null;

        foreach ($this->cookies() as $cookie) {
            if ($cookie->name === $name) {
                $found = $cookie;
            }
        }

        return $found;
    }

    public function json(?string $key = null, mixed $default = null): mixed
    {
        if (!$this->jsonDecoded) {
            if (trim($this->body) === '') {
                throw new RuntimeException('Response body is empty and cannot be decoded as JSON');
            }

            try {
                $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new RuntimeException(
                    sprintf(
                        'Response body is not valid JSON: %s. Body: %s',
                        $error->getMessage(),
                        self::snippet($this->body),
                    ),
                    0,
                    $error,
                );
            }

            $this->jsonValue = $decoded;
            $this->jsonDecoded = true;
        }

        $decoded = $this->jsonValue;

        if ($key === null) {
            return $decoded;
        }

        if (!is_array($decoded)) {
            return $default;
        }

        if (!str_contains($key, '.')) {
            return array_key_exists($key, $decoded) ? $decoded[$key] : $default;
        }

        $current = $decoded;
        $offset = 0;

        while (true) {
            $dot = strpos($key, '.', $offset);

            if ($dot === false) {
                $segment = substr($key, $offset);
            } else {
                $segment = substr($key, $offset, $dot - $offset);
            }

            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }

            $current = $current[$segment];

            if ($dot === false) {
                return $current;
            }

            $offset = $dot + 1;
        }
    }

    private static function snapshotBody(ResponseInterface $response): string
    {
        $stream = $response->getBody();

        if (!$stream->isSeekable()) {
            return $stream->getContents();
        }

        if ($stream->getSize() === 0) {
            try {
                $stream->rewind();
            } catch (\Throwable) {
                // Best-effort stream rewind for readable test body.
            }

            return '';
        }

        try {
            if ($stream->tell() !== 0) {
                $stream->rewind();
            }
        } catch (\Throwable) {
            try {
                $stream->rewind();
            } catch (\Throwable) {
                // Best-effort stream rewind for readable test body.
            }
        }

        $contents = $stream->getContents();

        try {
            $stream->rewind();
        } catch (\Throwable) {
            // Best-effort stream rewind for readable test body.
        }

        return $contents;
    }

    private static function snippet(string $body, int $limit = 200): string
    {
        $normalized = preg_replace('/\s+/', ' ', trim($body)) ?? trim($body);

        if (strlen($normalized) <= $limit) {
            return $normalized;
        }

        return substr($normalized, 0, $limit) . '...';
    }
}
