<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriInterface;

class ServerRequest extends Request implements ServerRequestInterface
{
    /**
     * @var array<string, mixed>
     */
    protected array $serverParams;

    /**
     * @var array<string, mixed>
     */
    protected array $cookieParams = [];

    /**
     * @var array<array-key, mixed>|null
     */
    protected ?array $queryParams = null;

    protected bool $queryParamsExplicit = false;

    /**
     * @var array<string|int, mixed>
     */
    protected array $uploadedFiles = [];

    protected mixed $parsedBody = null;

    /**
     * @var array<string, mixed>
     */
    protected array $attributes = [];

    /**
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $serverParams
     */
    public function __construct(
        string $method,
        UriInterface|string $uri,
        array $headers = [],
        mixed $body = null,
        string $version = '1.1',
        array $serverParams = [],
    ) {
        parent::__construct($method, $uri, $headers, $body, $version);
        $this->serverParams = $serverParams;
    }

    /**
     * @internal
     * @param array<string, array{name: string, values: list<string>}> $normalizedHeaders
     * @param array<string, mixed> $serverParams
     */
    public static function fromTrustedParts(
        string $method,
        UriInterface $uri,
        array $normalizedHeaders,
        StreamInterface $body,
        string $version,
        array $serverParams = [],
    ): self {
        $request = new self($method, $uri, [], $body, $version, $serverParams);
        $request->headers = $normalizedHeaders;

        return $request;
    }

    /**
     * @internal
     * @param array<string, mixed> $attributes
     */
    public function withAddedAttributes(array $attributes): static
    {
        if ($attributes === []) {
            return $this;
        }

        $new = clone $this;

        foreach ($attributes as $name => $value) {
            $new->attributes[$name] = $value;
        }

        return $new;
    }

    /**
     * @return array<string, mixed>
     */
    public function getServerParams(): array
    {
        return $this->serverParams;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCookieParams(): array
    {
        return $this->cookieParams;
    }

    /**
     * @param array<string, mixed> $cookies
     */
    public function withCookieParams(array $cookies): static
    {
        if ($cookies === $this->cookieParams) {
            return $this;
        }

        $new = clone $this;
        $new->cookieParams = $cookies;
        return $new;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getQueryParams(): array
    {
        if ($this->queryParams === null) {
            $params = [];
            $query = $this->uri->getQuery();
            if ($query !== '') {
                parse_str($query, $params);
            }
            $this->queryParams = $params;
        }

        return $this->queryParams;
    }

    /**
     * @param array<array-key, mixed> $query
     */
    public function withQueryParams(array $query): static
    {
        if ($this->queryParamsExplicit && $query === $this->queryParams) {
            return $this;
        }

        $new = clone $this;
        $new->queryParams = $query;
        $new->queryParamsExplicit = true;
        return $new;
    }

    /**
     * @return array<string|int, mixed>
     */
    public function getUploadedFiles(): array
    {
        return $this->uploadedFiles;
    }

    /**
     * @param array<string|int, mixed> $uploadedFiles
     */
    public function withUploadedFiles(array $uploadedFiles): static
    {
        self::validateUploadedFiles($uploadedFiles);

        if ($uploadedFiles === $this->uploadedFiles) {
            return $this;
        }

        $new = clone $this;
        $new->uploadedFiles = $uploadedFiles;
        return $new;
    }

    /**
     * @param array<string|int, mixed> $files
     */
    private static function validateUploadedFiles(array $files): void
    {
        foreach ($files as $file) {
            if (is_array($file)) {
                self::validateUploadedFiles($file);
                continue;
            }
            if (!$file instanceof UploadedFileInterface) {
                throw new InvalidArgumentException('Uploaded files must be UploadedFileInterface instances or nested arrays of them');
            }
        }
    }

    /**
     * @return array<string, mixed>|object|null
     */
    public function getParsedBody()
    {
        return $this->parsedBody;
    }

    /**
     * @param mixed $data
     */
    public function withParsedBody($data): static
    {
        if ($data !== null && !is_array($data) && !is_object($data)) {
            throw new InvalidArgumentException('Parsed body must be an array, an object or null');
        }

        if ($data === $this->parsedBody) {
            return $this;
        }

        $new = clone $this;
        $new->parsedBody = $data;
        return $new;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /**
     * @param mixed $name
     */
    public function getAttribute($name, $default = null)
    {
        if (!is_string($name)) {
            throw new InvalidArgumentException('Attribute name must be a string');
        }

        return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    }

    /**
     * @param mixed $name
     */
    public function withAttribute($name, $value): static
    {
        if (!is_string($name)) {
            throw new InvalidArgumentException('Attribute name must be a string');
        }

        if (array_key_exists($name, $this->attributes) && $this->attributes[$name] === $value) {
            return $this;
        }

        $new = clone $this;
        $new->attributes[$name] = $value;
        return $new;
    }

    /**
     * @param mixed $name
     */
    public function withoutAttribute($name): static
    {
        if (!is_string($name)) {
            throw new InvalidArgumentException('Attribute name must be a string');
        }

        if (!array_key_exists($name, $this->attributes)) {
            return $this;
        }

        $new = clone $this;
        unset($new->attributes[$name]);
        return $new;
    }

    public function withUri(UriInterface $uri, bool $preserveHost = false): static
    {
        if ($uri === $this->uri) {
            return $this;
        }

        $new = parent::withUri($uri, $preserveHost);
        if (!$new->queryParamsExplicit) {
            $new->queryParams = null;
        }
        return $new;
    }
}
