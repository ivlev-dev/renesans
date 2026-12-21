<?php

declare(strict_types=1);

namespace Renesans\Http\Message;

use InvalidArgumentException;
use Psr\Http\Message\UriInterface;

final class Uri implements UriInterface
{
    private const STANDARD_PORTS = [
        'http' => 80,
        'https' => 443,
        'ftp' => 21,
        'ws' => 80,
        'wss' => 443,
    ];

    private string $scheme = '';

    private string $user = '';

    private string $password = '';

    private bool $hasPassword = false;

    private string $host = '';

    private ?int $port = null;

    private string $path = '';

    private string $query = '';

    private string $fragment = '';

    public function __construct(string $uri = '')
    {
        if ($uri !== '') {
            $this->parse($uri);
        }
    }

    /**
     * @internal
     */
    public static function fromTrustedHttpRequest(
        string $authority,
        string $path,
        string $query,
        string $scheme = 'http',
    ): self {
        $scheme = \strtolower($scheme);

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidArgumentException('Unsupported HTTP scheme: ' . $scheme);
        }

        $uri = new self();
        $uri->scheme = $scheme;

        if ($authority !== '' && $authority[0] !== '[' && \strpos($authority, '@') === false) {
            $colon = \strpos($authority, ':');

            if ($colon === false) {
                $uri->host = \strtolower($authority);
            } else {
                $uri->host = \strtolower(\substr($authority, 0, $colon));
                $uri->port = self::validatePort((int) \substr($authority, $colon + 1));
            }
        } else {
            $uri->parseAuthority($authority);
        }

        $uri->path = self::filterPath($path);
        $uri->query = self::filterQueryAndFragment($query);

        return $uri;
    }

    private function parse(string $uri): void
    {
        $pattern = '~^(?:([a-z][a-z0-9+.\-]*):)?(?://([^/?#]*))?([^?#]*)(?:\?([^#]*))?(?:#(.*))?$~isD';
        if (preg_match($pattern, $uri, $matches) !== 1) {
            throw new InvalidArgumentException('Unable to parse URI: ' . $uri);
        }

        $this->scheme = strtolower($matches[1]);

        if ($matches[2] !== '') {
            $this->parseAuthority($matches[2]);
        }

        $this->path = self::filterPath($matches[3]);
        $this->query = self::filterQueryAndFragment($matches[4] ?? '');
        $this->fragment = self::filterQueryAndFragment($matches[5] ?? '');
    }

    private function parseAuthority(string $authority): void
    {
        $hostPart = $authority;

        $atPos = strrpos($hostPart, '@');
        if ($atPos !== false) {
            $userInfo = substr($hostPart, 0, $atPos);
            $hostPart = substr($hostPart, $atPos + 1);

            $colonPos = strpos($userInfo, ':');
            if ($colonPos === false) {
                $this->user = str_contains($userInfo, '%') ? rawurldecode($userInfo) : $userInfo;
            } else {
                $user = substr($userInfo, 0, $colonPos);
                $password = substr($userInfo, $colonPos + 1);
                $this->user = str_contains($user, '%') ? rawurldecode($user) : $user;
                $this->password = str_contains($password, '%') ? rawurldecode($password) : $password;
                $this->hasPassword = true;
            }
        }

        if ($hostPart === '') {
            return;
        }

        if ($hostPart[0] === '[') {
            $end = strpos($hostPart, ']');
            if ($end === false) {
                throw new InvalidArgumentException('Invalid IPv6 host in URI');
            }
            $this->host = strtolower(substr($hostPart, 0, $end + 1));
            $rest = substr($hostPart, $end + 1);
            if ($rest !== '') {
                if ($rest[0] !== ':') {
                    throw new InvalidArgumentException('Invalid authority in URI');
                }
                $port = substr($rest, 1);
                if ($port !== '') {
                    $this->port = self::validatePort((int) $port);
                }
            }
            return;
        }

        $colonPos = strrpos($hostPart, ':');
        if ($colonPos !== false) {
            $port = substr($hostPart, $colonPos + 1);
            $host = substr($hostPart, 0, $colonPos);
            if ($port !== '') {
                if (!ctype_digit($port)) {
                    throw new InvalidArgumentException('Invalid port in URI');
                }
                $this->port = self::validatePort((int) $port);
            }
            $this->host = strtolower($host);
        } else {
            $this->host = strtolower($hostPart);
        }
    }

    private static function validatePort(int $port): int
    {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Port must be between 1 and 65535');
        }
        return $port;
    }

    private const PATH_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-.*!$&\'()+,;=:@/%~';

    private const QUERY_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-.*!$&\'()+,;=:@/?%~';

    private const USERINFO_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-.*!$&\'()+,;=%~';

    private static function filterPath(string $path): string
    {
        if ($path === '') {
            return '';
        }

        if (
            \strspn($path, self::PATH_CHARS) === \strlen($path)
            && (\strpos($path, '%') === false || \preg_match('/%(?![A-Fa-f0-9]{2})/', $path) !== 1)
        ) {
            return $path;
        }

        return (string) preg_replace_callback(
            '/(?:[^a-zA-Z0-9_\-\.~!\$&\'\(\)\*\+,;=%:@\/]+|%(?![A-Fa-f0-9]{2}))/',
            static fn (array $match): string => rawurlencode($match[0]),
            $path
        );
    }

    private static function filterQueryAndFragment(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (
            \strspn($value, self::QUERY_CHARS) === \strlen($value)
            && (\strpos($value, '%') === false || \preg_match('/%(?![A-Fa-f0-9]{2})/', $value) !== 1)
        ) {
            return $value;
        }

        return (string) preg_replace_callback(
            '/(?:[^a-zA-Z0-9_\-\.~!\$&\'\(\)\*\+,;=%:@\/\?]+|%(?![A-Fa-f0-9]{2}))/',
            static fn (array $match): string => rawurlencode($match[0]),
            $value
        );
    }

    private static function filterUserInfo(string $value): string
    {
        if (
            \strspn($value, self::USERINFO_CHARS) === \strlen($value)
            && (\strpos($value, '%') === false || \preg_match('/%(?![A-Fa-f0-9]{2})/', $value) !== 1)
        ) {
            return $value;
        }

        return (string) preg_replace_callback(
            '/(?:[^a-zA-Z0-9_\-\.~!\$&\'\(\)\*\+,;=%]+|%(?![A-Fa-f0-9]{2}))/',
            static fn (array $match): string => rawurlencode($match[0]),
            $value
        );
    }

    public function getScheme(): string
    {
        return $this->scheme;
    }

    public function getAuthority(): string
    {
        if ($this->host === '') {
            return '';
        }

        $authority = $this->host;
        if ($this->user !== '' || $this->hasPassword) {
            $userInfo = self::filterUserInfo($this->user);
            if ($this->hasPassword) {
                $userInfo .= ':' . self::filterUserInfo($this->password);
            }
            $authority = $userInfo . '@' . $authority;
        }

        $port = $this->getPort();
        if ($port !== null) {
            $authority .= ':' . $port;
        }

        return $authority;
    }

    public function getUserInfo(): string
    {
        if ($this->user === '' && !$this->hasPassword) {
            return '';
        }

        if ($this->hasPassword) {
            return $this->user . ':' . $this->password;
        }

        return $this->user;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): ?int
    {
        if ($this->port === null) {
            return null;
        }

        $standard = self::STANDARD_PORTS[$this->scheme] ?? null;
        if ($standard !== null && $standard === $this->port) {
            return null;
        }

        return $this->port;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getQuery(): string
    {
        return $this->query;
    }

    public function getFragment(): string
    {
        return $this->fragment;
    }

    public function withScheme(string $scheme): UriInterface
    {
        $scheme = strtolower($scheme);
        if ($scheme !== '' && preg_match('/^[a-z][a-z0-9+.\-]*$/', $scheme) !== 1) {
            throw new InvalidArgumentException('Invalid URI scheme: ' . $scheme);
        }

        if ($scheme === $this->scheme) {
            return $this;
        }

        $new = clone $this;
        $new->scheme = $scheme;
        return $new;
    }

    public function withUserInfo(string $user, ?string $password = null): UriInterface
    {
        $newUser = $user;
        $newPassword = $password ?? '';
        $newHasPassword = $password !== null;

        if ($newUser === $this->user && $newPassword === $this->password && $newHasPassword === $this->hasPassword) {
            return $this;
        }

        $new = clone $this;
        $new->user = $newUser;
        $new->password = $newPassword;
        $new->hasPassword = $newHasPassword;
        return $new;
    }

    public function withHost(string $host): UriInterface
    {
        $normalized = strtolower($host);
        if ($normalized !== '' && str_contains($normalized, ':') && $normalized[0] !== '[') {
            $normalized = '[' . $normalized . ']';
        }

        if ($normalized === $this->host) {
            return $this;
        }

        $new = clone $this;
        $new->host = $normalized;
        return $new;
    }

    public function withPort(?int $port): UriInterface
    {
        if ($port !== null) {
            self::validatePort($port);
        }

        if ($port === $this->port) {
            return $this;
        }

        $new = clone $this;
        $new->port = $port;
        return $new;
    }

    public function withPath(string $path): UriInterface
    {
        $filtered = self::filterPath($path);
        if ($filtered === $this->path) {
            return $this;
        }

        $new = clone $this;
        $new->path = $filtered;
        return $new;
    }

    public function withQuery(string $query): UriInterface
    {
        if (str_starts_with($query, '?')) {
            $query = substr($query, 1);
        }

        $filtered = self::filterQueryAndFragment($query);
        if ($filtered === $this->query) {
            return $this;
        }

        $new = clone $this;
        $new->query = $filtered;
        return $new;
    }

    public function withFragment(string $fragment): UriInterface
    {
        if (str_starts_with($fragment, '#')) {
            $fragment = substr($fragment, 1);
        }

        $filtered = self::filterQueryAndFragment($fragment);
        if ($filtered === $this->fragment) {
            return $this;
        }

        $new = clone $this;
        $new->fragment = $filtered;
        return $new;
    }

    public function __toString(): string
    {
        $uri = '';

        if ($this->scheme !== '') {
            $uri .= $this->scheme . ':';
        }

        $authority = $this->getAuthority();
        if ($authority !== '') {
            $uri .= '//' . $authority;
        }

        $path = $this->path;
        if ($path !== '') {
            if ($authority !== '' && $path[0] !== '/') {
                $path = '/' . $path;
            }
            $uri .= $path;
        }

        if ($this->query !== '') {
            $uri .= '?' . $this->query;
        }

        if ($this->fragment !== '') {
            $uri .= '#' . $this->fragment;
        }

        return $uri;
    }
}
