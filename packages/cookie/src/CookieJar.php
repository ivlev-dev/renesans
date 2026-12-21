<?php

declare(strict_types=1);

namespace Renesans\Cookie;

use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;

final class CookieJar
{
    /**
     * @var array<string, Cookie>
     */
    private array $cookies = [];

    /**
     * @var array<string, Cookie>
     */
    private array $deleted = [];

    private readonly CookieFormatter $formatter;

    public function __construct(?CookieFormatter $formatter = null)
    {
        $this->formatter = $formatter ?? new CookieFormatter();
    }

    public function set(Cookie $cookie): self
    {
        $key = self::key($cookie->name, $cookie->path, $cookie->domain);
        unset($this->cookies[$key], $this->deleted[$key]);
        $this->cookies[$key] = $cookie;

        return $this;
    }

    public function remove(string $name, string $path = '/', ?string $domain = null): self
    {
        if ($name === '') {
            throw new InvalidArgumentException('Cookie name must not be empty');
        }

        $normalizedDomain = $domain === null ? null : ltrim(strtolower($domain), '.');
        $normalizedDomain = $normalizedDomain === '' ? null : $normalizedDomain;
        $key = self::key($name, $path, $normalizedDomain);
        $existing = $this->cookies[$key] ?? null;
        unset($this->cookies[$key], $this->deleted[$key]);

        if ($existing !== null) {
            $secure = $existing->secure;
            $httpOnly = $existing->httpOnly;
            $sameSite = $existing->sameSite;
            $partitioned = $existing->partitioned;
        } else {
            $secure = str_starts_with($name, '__Host-') || str_starts_with($name, '__Secure-');
            $httpOnly = true;
            $sameSite = SameSite::Lax;
            $partitioned = false;
        }

        $this->deleted[$key] = new Cookie(
            $name,
            '',
            new DateTimeImmutable('Thu, 01 Jan 1970 00:00:00 GMT'),
            0,
            $path,
            $normalizedDomain,
            $secure,
            $httpOnly,
            $sameSite,
            $partitioned,
        );

        return $this;
    }

    public function get(string $name, string $path = '/', ?string $domain = null): ?Cookie
    {
        $normalizedDomain = $domain === null ? null : ltrim(strtolower($domain), '.');

        return $this->cookies[self::key($name, $path, $normalizedDomain)] ?? null;
    }

    public function has(string $name, string $path = '/', ?string $domain = null): bool
    {
        return $this->get($name, $path, $domain) !== null;
    }

    /**
     * @return list<Cookie>
     */
    public function all(): array
    {
        return array_values($this->cookies);
    }

    public function count(): int
    {
        return count($this->cookies);
    }

    public function clear(): void
    {
        $this->cookies = [];
        $this->deleted = [];
    }

    public function applyTo(ResponseInterface $response): ResponseInterface
    {
        $existing = $response->getHeader('Set-Cookie');

        foreach ($this->cookies as $cookie) {
            $response = $this->appendHeader($response, $cookie, $existing);
        }

        foreach ($this->deleted as $cookie) {
            $response = $this->appendHeader($response, $cookie, $existing);
        }

        return $response;
    }

    /**
     * @param array<string> $existing
     */
    private function appendHeader(ResponseInterface $response, Cookie $cookie, array &$existing): ResponseInterface
    {
        $header = $this->formatter->build($cookie);

        if (in_array($header, $existing, true)) {
            return $response;
        }

        $existing[] = $header;

        return $response->withAddedHeader('Set-Cookie', $header);
    }

    private static function key(string $name, string $path, ?string $domain): string
    {
        return $name . "\0" . $path . "\0" . ($domain === null ? '' : strtolower(ltrim($domain, '.')));
    }
}
