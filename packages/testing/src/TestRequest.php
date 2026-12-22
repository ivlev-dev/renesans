<?php

declare(strict_types=1);

namespace Renesans\Testing;

use JsonException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;

final readonly class TestRequest
{
    public function __construct(
        private ServerRequestInterface $request,
    ) {
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    public function toPsr7(): ServerRequestInterface
    {
        return $this->request;
    }

    public function method(): string
    {
        return $this->request->getMethod();
    }

    public function uri(): UriInterface
    {
        return $this->request->getUri();
    }

    public function path(): string
    {
        $path = $this->request->getUri()->getPath();

        return $path === '' ? '/' : $path;
    }

    /**
     * @return array<string, list<string>>
     */
    public function headers(): array
    {
        $headers = [];

        foreach ($this->request->getHeaders() as $name => $values) {
            $list = [];

            foreach ($values as $value) {
                $list[] = (string) $value;
            }

            $headers[$name] = $list;
        }

        return $headers;
    }

    /**
     * @return list<string>
     */
    public function headerValues(string $name): array
    {
        return array_values($this->request->getHeader($name));
    }

    public function header(string $name): ?string
    {
        return $this->headerValues($name)[0] ?? null;
    }

    public function headerLine(string $name): string
    {
        return $this->request->getHeaderLine($name);
    }

    /**
     * @return array<string, mixed>
     */
    public function cookies(): array
    {
        return $this->request->getCookieParams();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function query(): array
    {
        return $this->request->getQueryParams();
    }

    public function body(): string
    {
        return self::readBody($this->request->getBody());
    }

    public function json(?string $key = null, mixed $default = null): mixed
    {
        $body = $this->body();

        if (trim($body) === '') {
            throw new RuntimeException('Request body is empty and cannot be decoded as JSON');
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('Request body is not valid JSON: ' . $error->getMessage(), 0, $error);
        }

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

    public function parsedBody(): mixed
    {
        return $this->request->getParsedBody();
    }

    /**
     * @return array<string|int, mixed>
     */
    public function files(): array
    {
        return $this->request->getUploadedFiles();
    }

    /**
     * @return UploadedFileInterface|array<int|string, mixed>|null
     */
    public function file(string $field): UploadedFileInterface|array|null
    {
        $files = $this->request->getUploadedFiles();
        $file = $files[$field] ?? null;

        if ($file === null) {
            return null;
        }

        if ($file instanceof UploadedFileInterface || is_array($file)) {
            return $file;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function serverParams(): array
    {
        return $this->request->getServerParams();
    }

    public function serverParam(string $name, mixed $default = null): mixed
    {
        $params = $this->request->getServerParams();

        return array_key_exists($name, $params) ? $params[$name] : $default;
    }

    public function attribute(string $name, mixed $default = null): mixed
    {
        return $this->request->getAttribute($name, $default);
    }

    private static function readBody(StreamInterface $stream): string
    {
        if (!$stream->isSeekable()) {
            return $stream->getContents();
        }

        if ($stream->getSize() === 0) {
            return '';
        }

        try {
            $position = $stream->tell();
        } catch (Throwable) {
            $position = null;
        }

        try {
            $stream->rewind();

            return $stream->getContents();
        } finally {
            try {
                if ($position !== null) {
                    $stream->seek($position);
                } else {
                    $stream->rewind();
                }
            } catch (Throwable) {
                // Best-effort stream rewind/seek for readable test body.
            }
        }
    }
}
