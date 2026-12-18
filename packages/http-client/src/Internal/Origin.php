<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Psr\Http\Message\UriInterface;

final class Origin
{
    private ?string $key = null;

    private ?string $hostHeader = null;

    public function __construct(
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
    ) {
    }

    public static function fromUri(UriInterface $uri): self
    {
        $scheme = strtolower($uri->getScheme());
        $host = strtolower($uri->getHost());

        if ($host !== '' && str_contains($host, ':') && $host[0] !== '[') {
            $host = '[' . $host . ']';
        }

        $port = $uri->getPort();

        if ($port === null) {
            $port = self::defaultPort($scheme);
        }

        return new self($scheme, $host, $port);
    }

    public function getKey(): string
    {
        return $this->key ??= $this->scheme . '://' . $this->host . ':' . $this->port;
    }

    public function equals(self $other): bool
    {
        return $this->scheme === $other->scheme
            && $this->host === $other->host
            && $this->port === $other->port;
    }

    public function getConnectHost(): string
    {
        if ($this->host !== '' && str_contains($this->host, ':') && $this->host[0] !== '[') {
            return '[' . $this->host . ']';
        }

        return $this->host;
    }

    public function getPeerName(): string
    {
        return trim($this->host, '[]');
    }

    public function getHostHeader(): string
    {
        if ($this->hostHeader !== null) {
            return $this->hostHeader;
        }

        $host = $this->getConnectHost();

        if ($this->port !== self::defaultPort($this->scheme)) {
            $host .= ':' . $this->port;
        }

        return $this->hostHeader = $host;
    }

    private static function defaultPort(string $scheme): int
    {
        return $scheme === 'https' ? 443 : 80;
    }
}
