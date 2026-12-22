<?php

declare(strict_types=1);

namespace Renesans\Testing;

use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\UploadedFile;
use Renesans\Http\Message\Uri;
use Renesans\Session\Session;
use Stringable;
use Throwable;

final class RequestBuilder
{
    private const string MODE_RAW = 'raw';
    private const string MODE_JSON = 'json';
    private const string MODE_FORM = 'form';
    private const string MODE_MULTIPART = 'multipart';

    /**
     * @var array<string, array{name: string, values: list<string>}>
     */
    private array $headers = [];

    /**
     * @var array<string, string>
     */
    private array $cookies = [];

    /**
     * @var array<string, mixed>
     */
    private array $query = [];

    /**
     * @var array<string, mixed>
     */
    private array $serverParams = [];

    /**
     * @var array<string, mixed>
     */
    private array $attributes = [];

    /**
     * @var array<string, mixed>
     */
    private array $formFields = [];

    /**
     * @var array<string, UploadedFileInterface|list<UploadedFileInterface>>
     */
    private array $files = [];

    private ?string $mode = null;

    private ?string $rawBody = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $jsonData = null;

    public function __construct(
        private readonly string $method,
        private readonly string $uri,
        private readonly string $baseUri = 'http://localhost',
    ) {
        if (trim($this->method) === '') {
            throw new InvalidArgumentException('Request method must not be empty');
        }
    }

    public static function create(string $method, string $uri, string $baseUri = 'http://localhost'): self
    {
        return new self($method, $uri, $baseUri);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[strtolower($name)] = ['name' => $name, 'values' => [$value]];

        return $this;
    }

    public function withAddedHeader(string $name, string $value): self
    {
        $key = strtolower($name);
        $existing = $this->headers[$key] ?? ['name' => $name, 'values' => []];
        $existing['values'][] = $value;
        $this->headers[$key] = $existing;

        return $this;
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function withHeaders(array $headers): self
    {
        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                $this->headers[strtolower($name)] = [
                    'name' => $name,
                    'values' => array_map(static fn (string $item): string => $item, $value),
                ];

                continue;
            }

            $this->withHeader($name, $value);
        }

        return $this;
    }

    public function withCookie(string $name, string $value): self
    {
        $this->cookies[$name] = $value;

        return $this;
    }

    /**
     * @param array<string, string> $cookies
     */
    public function withCookies(array $cookies): self
    {
        foreach ($cookies as $name => $value) {
            $this->cookies[$name] = $value;
        }

        return $this;
    }

    /**
     * @param array<string, mixed> $query
     */
    public function withQuery(array $query): self
    {
        $this->query = array_replace($this->query, $query);

        return $this;
    }

    public function withQueryParam(string $name, mixed $value): self
    {
        $this->query[$name] = $value;

        return $this;
    }

    public function withServerParam(string $name, mixed $value): self
    {
        $this->serverParams[$name] = $value;

        return $this;
    }

    /**
     * @param array<string, mixed> $serverParams
     */
    public function withServerParams(array $serverParams): self
    {
        $this->serverParams = array_replace($this->serverParams, $serverParams);

        return $this;
    }

    public function withRemoteAddr(string $address): self
    {
        if (trim($address) === '') {
            throw new InvalidArgumentException('Remote address must not be empty');
        }

        $this->serverParams['REMOTE_ADDR'] = $address;

        return $this;
    }

    public function withAttribute(string $name, mixed $value): self
    {
        $this->attributes[$name] = $value;

        return $this;
    }

    public function withSession(Session $session): self
    {
        return $this->withAttribute(Session::class, $session);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function withJson(array $data): self
    {
        $this->mode = self::MODE_JSON;
        $this->jsonData = $data;
        $this->rawBody = null;
        $this->formFields = [];
        $this->files = [];

        return $this;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function withForm(array $fields): self
    {
        $this->mode = self::MODE_FORM;
        $this->formFields = $fields;
        $this->files = [];
        $this->rawBody = null;
        $this->jsonData = null;

        return $this;
    }

    public function withRaw(string $body, ?string $contentType = null): self
    {
        $this->mode = self::MODE_RAW;
        $this->rawBody = $body;
        $this->formFields = [];
        $this->files = [];
        $this->jsonData = null;

        if ($contentType !== null) {
            $this->withHeader('Content-Type', $contentType);
        }

        return $this;
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, UploadedFileInterface|list<UploadedFileInterface>> $files
     */
    public function withMultipart(array $fields = [], array $files = []): self
    {
        $this->mode = self::MODE_MULTIPART;
        $this->formFields = $fields;
        $this->files = [];

        foreach ($files as $field => $file) {
            if (is_array($file)) {
                foreach ($file as $item) {
                    $this->addFile($field, $item);
                }

                continue;
            }

            $this->addFile($field, $file);
        }

        $this->rawBody = null;
        $this->jsonData = null;

        return $this;
    }

    public function withUploadedFile(string $field, UploadedFileInterface $file): self
    {
        if ($this->mode !== null && $this->mode !== self::MODE_FORM && $this->mode !== self::MODE_MULTIPART) {
            throw new InvalidArgumentException('Uploaded files can only be attached to multipart or form requests');
        }

        $this->mode = self::MODE_MULTIPART;
        $this->addFile($field, $file);
        $this->rawBody = null;
        $this->jsonData = null;

        return $this;
    }

    public function withFile(
        string $field,
        string $content,
        string $filename,
        ?string $contentType = null,
    ): self {
        $stream = new Stream($content);
        $file = new UploadedFile(
            $stream,
            strlen($content),
            UPLOAD_ERR_OK,
            $filename,
            $contentType ?? 'application/octet-stream',
        );

        return $this->withUploadedFile($field, $file);
    }

    public function build(): ServerRequest
    {
        [$body, $parsedBody, $uploadedFiles, $defaultContentType] = $this->renderBody();
        $uri = $this->buildUri();
        $headers = [];

        foreach ($this->headers as $entry) {
            $headers[$entry['name']] = $entry['values'];
        }

        if (!$this->hasHeader('content-type') && $defaultContentType !== null) {
            $headers['Content-Type'] = [$defaultContentType];
        }

        if (!$this->hasHeader('cookie') && $this->cookies !== []) {
            $parts = [];

            foreach ($this->cookies as $name => $value) {
                $parts[] = $name . '=' . rawurlencode($value);
            }

            $headers['Cookie'] = [implode('; ', $parts)];
        }

        $request = new ServerRequest(
            strtoupper($this->method),
            $uri,
            $headers,
            $body,
            '1.1',
            $this->buildServerParams($uri),
        );

        if ($this->cookies !== []) {
            $request = $request->withCookieParams($this->cookies);
        }

        if ($parsedBody !== null) {
            $request = $request->withParsedBody($parsedBody);
        }

        if ($uploadedFiles !== []) {
            $request = $request->withUploadedFiles($uploadedFiles);
        }

        if ($this->attributes !== []) {
            $request = $request->withAddedAttributes($this->attributes);
        }

        return $request;
    }

    public function toTestRequest(): TestRequest
    {
        return new TestRequest($this->build());
    }

    /**
     * @return array{0: string, 1: array<string, mixed>|null, 2: array<int|string, mixed>, 3: ?string}
     */
    private function renderBody(): array
    {
        if ($this->mode === self::MODE_JSON) {
            $data = $this->jsonData ?? [];

            try {
                $encoded = json_encode($data, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new InvalidArgumentException('Unable to encode JSON request body: ' . $error->getMessage(), 0, $error);
            }

            return [$encoded, $data, [], 'application/json'];
        }

        if ($this->mode === self::MODE_FORM) {
            return [
                http_build_query($this->formFields, '', '&', PHP_QUERY_RFC3986),
                $this->formFields,
                [],
                'application/x-www-form-urlencoded',
            ];
        }

        if ($this->mode === self::MODE_MULTIPART) {
            return $this->renderMultipart();
        }

        if ($this->mode === self::MODE_RAW) {
            return [$this->rawBody ?? '', null, [], null];
        }

        return ['', null, [], null];
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: array<int|string, mixed>, 3: string}
     */
    private function renderMultipart(): array
    {
        $boundary = '----RenesansTestBoundary' . bin2hex(random_bytes(16));
        $body = '';

        foreach (self::flattenFields($this->formFields) as $field) {
            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Disposition: form-data; name="' . self::escapeParameter($field['name']) . "\"\r\n\r\n";
            $body .= $field['value'] . "\r\n";
        }

        $uploadedFiles = [];

        foreach ($this->files as $field => $file) {
            if (is_array($file)) {
                $uploadedFiles[$field] = $file;

                foreach ($file as $item) {
                    $body .= $this->renderFilePart($boundary, $field . '[]', $item);
                }

                continue;
            }

            $uploadedFiles[$field] = $file;
            $body .= $this->renderFilePart($boundary, $field, $file);
        }

        $body .= '--' . $boundary . "--\r\n";

        return [
            $body,
            $this->formFields,
            $uploadedFiles,
            'multipart/form-data; boundary=' . $boundary,
        ];
    }

    private function renderFilePart(string $boundary, string $field, UploadedFileInterface $file): string
    {
        $filename = $file->getClientFilename() ?? 'file';
        $contentType = $file->getClientMediaType() ?? 'application/octet-stream';

        return '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="' . self::escapeParameter($field)
            . '"; filename="' . self::escapeParameter($filename) . "\"\r\n"
            . 'Content-Type: ' . $contentType . "\r\n\r\n"
            . self::readUploadedFile($file) . "\r\n";
    }

    private function addFile(string $field, UploadedFileInterface $file): void
    {
        $existing = $this->files[$field] ?? null;

        if ($existing === null) {
            $this->files[$field] = $file;

            return;
        }

        if (is_array($existing)) {
            $existing[] = $file;
            $this->files[$field] = $existing;

            return;
        }

        $this->files[$field] = [$existing, $file];
    }

    private function hasHeader(string $name): bool
    {
        return array_key_exists(strtolower($name), $this->headers);
    }

    private function buildUri(): Uri
    {
        $uri = new Uri($this->resolveUriString());

        if ($this->query !== []) {
            $existing = [];

            if ($uri->getQuery() !== '') {
                parse_str($uri->getQuery(), $existing);
            }

            $uri = $uri->withQuery(http_build_query(
                array_replace($existing, $this->query),
                '',
                '&',
                PHP_QUERY_RFC3986,
            ));
        }

        return $uri;
    }

    private function resolveUriString(): string
    {
        if (
            str_contains($this->uri, '://')
            && preg_match('~^[a-z][a-z0-9+.\-]*://~i', $this->uri) === 1
        ) {
            return $this->uri;
        }

        $base = rtrim($this->baseUri, '/');

        if ($this->uri === '') {
            return $base . '/';
        }

        if (str_starts_with($this->uri, '?')) {
            return $base . '/' . $this->uri;
        }

        return $base . '/' . ltrim($this->uri, '/');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildServerParams(UriInterface $uri): array
    {
        $https = $uri->getScheme() === 'https';
        $path = $uri->getPath() === '' ? '/' : $uri->getPath();
        $query = $uri->getQuery();
        $defaults = [
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => strtoupper($this->method),
            'REQUEST_URI' => $path . ($query === '' ? '' : '?' . $query),
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_NAME' => $uri->getHost(),
            'SERVER_PORT' => (string) ($uri->getPort() ?? ($https ? 443 : 80)),
            'HTTPS' => $https ? 'on' : 'off',
        ];

        return array_replace($defaults, $this->serverParams);
    }

    /**
     * @param array<array-key, mixed> $fields
     * @return list<array{name: string, value: string}>
     */
    private static function flattenFields(array $fields, string $prefix = ''): array
    {
        $flattened = [];

        foreach ($fields as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';

            if (is_array($value)) {
                array_push($flattened, ...self::flattenFields($value, $name));

                continue;
            }

            if ($value === null) {
                $string = '';
            } elseif (is_bool($value)) {
                $string = $value ? '1' : '0';
            } elseif (is_string($value) || is_int($value) || is_float($value) || $value instanceof Stringable) {
                $string = (string) $value;
            } else {
                throw new InvalidArgumentException(sprintf('Multipart field "%s" must be a scalar value', $name));
            }

            $flattened[] = ['name' => $name, 'value' => $string];
        }

        return $flattened;
    }

    private static function readUploadedFile(UploadedFileInterface $file): string
    {
        $stream = $file->getStream();

        if (!$stream->isSeekable()) {
            return self::streamContents($stream);
        }

        try {
            $position = $stream->tell();
        } catch (Throwable) {
            $position = null;
        }

        try {
            $stream->rewind();
            $contents = self::streamContents($stream);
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

        return $contents;
    }

    private static function streamContents(StreamInterface $stream): string
    {
        if ($stream->isSeekable()) {
            try {
                $stream->rewind();
            } catch (Throwable) {
                // Best-effort stream rewind/seek for readable test body.
            }
        }

        return $stream->getContents();
    }

    private static function escapeParameter(string $value): string
    {
        return str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $value);
    }
}
