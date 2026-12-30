<?php

declare(strict_types=1);

namespace Renesans\Cookie;

use DateTimeImmutable;
use DateTimeZone;

final readonly class Cookie
{
    private const string TOKEN = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";
    private const string DOMAIN_PATTERN = '/^\.?(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/';
    private const string FORBIDDEN_VALUE_CHARS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F;";

    public string $name;

    public string $value;

    public ?DateTimeImmutable $expiresAt;

    public ?int $maxAge;

    public string $path;

    public ?string $domain;

    public bool $secure;

    public bool $httpOnly;

    public SameSite $sameSite;

    public bool $partitioned;

    public function __construct(
        string $name,
        string $value = '',
        ?DateTimeImmutable $expiresAt = null,
        ?int $maxAge = null,
        string $path = '/',
        ?string $domain = null,
        bool $secure = true,
        bool $httpOnly = true,
        SameSite $sameSite = SameSite::Lax,
        bool $partitioned = false,
    ) {
        self::assertValidName($name);
        self::assertValidValue($value);
        self::assertValidPath($path);
        self::assertValidDomain($domain);

        if ($sameSite === SameSite::None && !$secure) {
            throw new InvalidCookieException('SameSite=None requires Secure attribute');
        }

        if ($partitioned && !$secure) {
            throw new InvalidCookieException('Partitioned cookie requires Secure attribute');
        }

        if (str_starts_with($name, '__Host-')) {
            if (!$secure || $path !== '/' || $domain !== null) {
                throw new InvalidCookieException('__Host- cookie requires Secure, Path=/ and no Domain');
            }
            if ($partitioned) {
                throw new InvalidCookieException('__Host- cookie cannot be Partitioned');
            }
        }

        if (str_starts_with($name, '__Secure-') && !$secure) {
            throw new InvalidCookieException('__Secure- cookie requires Secure attribute');
        }

        $this->name = $name;
        $this->value = $value;
        $this->expiresAt = $expiresAt;
        $this->maxAge = $maxAge;
        $this->path = $path;
        $this->domain = $domain;
        $this->secure = $secure;
        $this->httpOnly = $httpOnly;
        $this->sameSite = $sameSite;
        $this->partitioned = $partitioned;
    }

    public function isExpired(?int $now = null): bool
    {
        if ($this->maxAge !== null && $this->maxAge <= 0) {
            return true;
        }

        if ($this->expiresAt !== null) {
            $current = $now ?? time();

            return $this->expiresAt->getTimestamp() <= $current;
        }

        return false;
    }

    public function withValue(string $value): self
    {
        return new self(
            $this->name,
            $value,
            $this->expiresAt,
            $this->maxAge,
            $this->path,
            $this->domain,
            $this->secure,
            $this->httpOnly,
            $this->sameSite,
            $this->partitioned,
        );
    }

    public function withExpiresAt(?DateTimeImmutable $expiresAt): self
    {
        return new self(
            $this->name,
            $this->value,
            $expiresAt,
            $this->maxAge,
            $this->path,
            $this->domain,
            $this->secure,
            $this->httpOnly,
            $this->sameSite,
            $this->partitioned,
        );
    }

    public function withMaxAge(?int $maxAge): self
    {
        return new self(
            $this->name,
            $this->value,
            $this->expiresAt,
            $maxAge,
            $this->path,
            $this->domain,
            $this->secure,
            $this->httpOnly,
            $this->sameSite,
            $this->partitioned,
        );
    }

    public function withPath(string $path): self
    {
        return new self(
            $this->name,
            $this->value,
            $this->expiresAt,
            $this->maxAge,
            $path,
            $this->domain,
            $this->secure,
            $this->httpOnly,
            $this->sameSite,
            $this->partitioned,
        );
    }

    public function withDomain(?string $domain): self
    {
        return new self(
            $this->name,
            $this->value,
            $this->expiresAt,
            $this->maxAge,
            $this->path,
            $domain,
            $this->secure,
            $this->httpOnly,
            $this->sameSite,
            $this->partitioned,
        );
    }

    public function withSecure(bool $secure): self
    {
        return new self(
            $this->name,
            $this->value,
            $this->expiresAt,
            $this->maxAge,
            $this->path,
            $this->domain,
            $secure,
            $this->httpOnly,
            $this->sameSite,
            $this->partitioned,
        );
    }

    public function withHttpOnly(bool $httpOnly): self
    {
        return new self(
            $this->name,
            $this->value,
            $this->expiresAt,
            $this->maxAge,
            $this->path,
            $this->domain,
            $this->secure,
            $httpOnly,
            $this->sameSite,
            $this->partitioned,
        );
    }

    public function withSameSite(SameSite $sameSite): self
    {
        return new self(
            $this->name,
            $this->value,
            $this->expiresAt,
            $this->maxAge,
            $this->path,
            $this->domain,
            $this->secure,
            $this->httpOnly,
            $sameSite,
            $this->partitioned,
        );
    }

    public function withPartitioned(bool $partitioned): self
    {
        return new self(
            $this->name,
            $this->value,
            $this->expiresAt,
            $this->maxAge,
            $this->path,
            $this->domain,
            $this->secure,
            $this->httpOnly,
            $this->sameSite,
            $partitioned,
        );
    }

    public function isDeleted(): bool
    {
        if ($this->maxAge !== null && $this->maxAge <= 0) {
            return true;
        }

        if ($this->expiresAt !== null) {
            return $this->expiresAt->getTimestamp() <= 0;
        }

        return false;
    }

    public function toSetCookieHeader(): string
    {
        return (new CookieFormatter())->build($this);
    }

    private static function assertValidName(string $name): void
    {
        if ($name === '' || strspn($name, self::TOKEN) !== strlen($name)) {
            throw new InvalidCookieException('Invalid cookie name');
        }
    }

    private static function assertValidValue(string $value): void
    {
        if (strpbrk($value, self::FORBIDDEN_VALUE_CHARS) !== false) {
            throw new InvalidCookieException('Cookie value contains forbidden characters');
        }
    }

    private static function assertValidPath(string $path): void
    {
        if ($path === '' || $path[0] !== '/') {
            throw new InvalidCookieException('Cookie path must start with "/"');
        }

        if (strpbrk($path, self::FORBIDDEN_VALUE_CHARS) !== false) {
            throw new InvalidCookieException('Cookie path contains forbidden characters');
        }
    }

    private static function assertValidDomain(?string $domain): void
    {
        if ($domain === null) {
            return;
        }

        if (preg_match(self::DOMAIN_PATTERN, $domain) !== 1) {
            throw new InvalidCookieException('Invalid cookie domain');
        }
    }
}
