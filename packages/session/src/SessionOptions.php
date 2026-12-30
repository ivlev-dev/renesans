<?php

declare(strict_types=1);

namespace Renesans\Session;

use InvalidArgumentException;
use Renesans\Cookie\CookieSigner;
use Renesans\Cookie\SameSite;

final readonly class SessionOptions
{
    private const string COOKIE_NAME_PATTERN = "/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]+$/";

    private const string DOMAIN_PATTERN = '/^\.?(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/';

    public function __construct(
        public string $cookieName = 'renesans_session',
        public int $cookieLifetime = 0,
        public int $idleTimeout = 1800,
        public int $absoluteTimeout = 86400,
        public bool $secure = true,
        public bool $httpOnly = true,
        public SameSite $sameSite = SameSite::Lax,
        public string $path = '/',
        public ?string $domain = null,
        public bool $partitioned = false,
        public ?CookieSigner $signer = null,
        public int $gcProbability = 2,
        public int $idBytes = 32,
    ) {
        if (preg_match(self::COOKIE_NAME_PATTERN, $cookieName) !== 1) {
            throw new InvalidArgumentException('Invalid session cookie name');
        }

        if ($cookieLifetime < 0) {
            throw new InvalidArgumentException('Session cookie lifetime must not be negative');
        }

        if ($idleTimeout < 1) {
            throw new InvalidArgumentException('Session idle timeout must be positive');
        }

        if ($absoluteTimeout < 1) {
            throw new InvalidArgumentException('Session absolute timeout must be positive');
        }

        if ($idleTimeout > $absoluteTimeout) {
            throw new InvalidArgumentException('Session idle timeout must not exceed absolute timeout');
        }

        if ($sameSite === SameSite::None && !$secure) {
            throw new InvalidArgumentException('SameSite=None requires secure cookies');
        }

        if ($partitioned && !$secure) {
            throw new InvalidArgumentException('Partitioned session cookie requires secure');
        }

        if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x1F\x7F;]/', $path) === 1) {
            throw new InvalidArgumentException('Invalid session cookie path');
        }

        if ($domain !== null && preg_match(self::DOMAIN_PATTERN, $domain) !== 1) {
            throw new InvalidArgumentException('Invalid session cookie domain');
        }

        if ($gcProbability < 0 || $gcProbability > 100) {
            throw new InvalidArgumentException('Session GC probability must be between 0 and 100');
        }

        if ($idBytes < 16 || $idBytes > 64) {
            throw new InvalidArgumentException('Session ID size must be between 16 and 64 bytes');
        }

        if (str_starts_with($cookieName, '__Host-')) {
            if (!$secure || $path !== '/' || $domain !== null || $partitioned) {
                throw new InvalidArgumentException('__Host- session cookie requires secure, path=/ and no domain');
            }
        }

        if (str_starts_with($cookieName, '__Secure-') && !$secure) {
            throw new InvalidArgumentException('__Secure- session cookie requires secure');
        }
    }

    public static function default(): self
    {
        return new self();
    }
}
