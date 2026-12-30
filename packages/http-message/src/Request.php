<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use Renesans\Http\Message\Internal\MessageTrait;

class Request implements RequestInterface
{
    use MessageTrait;

    protected string $method;

    protected UriInterface $uri;

    protected ?string $requestTarget = null;

    /**
     * @param array<string, mixed> $headers
     */
    public function __construct(
        string $method,
        UriInterface|string $uri,
        array $headers = [],
        mixed $body = null,
        string $version = '1.1',
    ) {
        $this->method = $method;
        $this->uri = is_string($uri) ? new Uri($uri) : $uri;
        $this->initializeMessage($headers, $body, $version);
    }

    public function getRequestTarget(): string
    {
        if ($this->requestTarget !== null) {
            return $this->requestTarget;
        }

        $target = $this->uri->getPath();
        if ($target === '') {
            $target = '/';
        }

        $query = $this->uri->getQuery();
        if ($query !== '') {
            $target .= '?' . $query;
        }

        return $target;
    }

    public function withRequestTarget(string $requestTarget): static
    {
        if ($requestTarget === '') {
            throw new InvalidArgumentException('Request target must not be empty');
        }

        if ($requestTarget === $this->requestTarget) {
            return $this;
        }

        $new = clone $this;
        $new->requestTarget = $requestTarget;
        return $new;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function withMethod(string $method): static
    {
        if ($method === $this->method) {
            return $this;
        }

        $new = clone $this;
        $new->method = $method;
        return $new;
    }

    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    public function withUri(UriInterface $uri, bool $preserveHost = false): static
    {
        if ($uri === $this->uri) {
            return $this;
        }

        $new = clone $this;
        $new->uri = $uri;

        if (!$preserveHost) {
            if ($uri->getHost() !== '') {
                unset($new->headers['host']);
            } elseif (!isset($this->headers['host'])) {
                $previousHost = $this->deriveHostHeader();

                if ($previousHost !== null) {
                    $new->headers['host'] = ['name' => 'Host', 'values' => [$previousHost]];
                }
            }
        }

        return $new;
    }

    public function hasHeader(string $name): bool
    {
        $key = strtolower($name);
        if (isset($this->headers[$key])) {
            return true;
        }
        if ($key === 'host') {
            return $this->deriveHostHeader() !== null;
        }
        return false;
    }

    /**
     * @return list<string>
     */
    public function getHeader(string $name): array
    {
        $key = strtolower($name);
        if (isset($this->headers[$key])) {
            return $this->headers[$key]['values'];
        }
        if ($key === 'host') {
            $host = $this->deriveHostHeader();
            return $host === null ? [] : [$host];
        }
        return [];
    }

    public function getHeaderLine(string $name): string
    {
        $key = strtolower($name);
        $header = $this->headers[$key] ?? null;

        if ($header !== null) {
            $values = $header['values'];

            return count($values) === 1 ? $values[0] : implode(', ', $values);
        }

        if ($key === 'host') {
            return $this->deriveHostHeader() ?? '';
        }

        return '';
    }

    /**
     * @return array<string, list<string>>
     */
    public function getHeaders(): array
    {
        $headers = [];
        if (!isset($this->headers['host'])) {
            $host = $this->deriveHostHeader();
            if ($host !== null) {
                $headers['Host'] = [$host];
            }
        }
        foreach ($this->headers as $header) {
            $headers[$header['name']] = $header['values'];
        }
        return $headers;
    }

    private function deriveHostHeader(): ?string
    {
        $host = $this->uri->getHost();
        if ($host === '') {
            return null;
        }

        $port = $this->uri->getPort();
        if ($port !== null) {
            $host .= ':' . $port;
        }

        return $host;
    }
}
