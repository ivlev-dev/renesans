<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Renesans\Cookie\SameSite;

final readonly class RememberMeOptions
{
    private const string COOKIE_NAME_PATTERN = "/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]+$/";

    private const string DOMAIN_PATTERN = '/^\.?(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/';

    public function __construct(
        public string $cookieName = 'renesans_remember',
        public int $lifetime = 2592000,
        public bool $secure = true,
        public bool $httpOnly = true,
        public SameSite $sameSite = SameSite::Lax,
        public string $path = '/',
        public ?string $domain = null,
        public bool $partitioned = false,
        public int $selectorBytes = 16,
        public int $validatorBytes = 32,
    ) {
        if (preg_match(self::COOKIE_NAME_PATTERN, $cookieName) !== 1) {
            throw new InvalidArgumentException('Invalid remember-me cookie name.');
        }

        if ($lifetime < 1) {
            throw new InvalidArgumentException('Remember-me lifetime must be positive.');
        }

        if ($sameSite === SameSite::None && !$secure) {
            throw new InvalidArgumentException('SameSite=None requires secure cookies.');
        }

        if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x1F\x7F;]/', $path) === 1) {
            throw new InvalidArgumentException('Invalid remember-me cookie path.');
        }

        if ($domain !== null && preg_match(self::DOMAIN_PATTERN, $domain) !== 1) {
            throw new InvalidArgumentException('Invalid remember-me cookie domain.');
        }

        if ($selectorBytes < 8 || $selectorBytes > 64) {
            throw new InvalidArgumentException('Remember-me selector size must be between 8 and 64 bytes.');
        }

        if ($validatorBytes < 16 || $validatorBytes > 64) {
            throw new InvalidArgumentException('Remember-me validator size must be between 16 and 64 bytes.');
        }

        if (str_starts_with($cookieName, '__Host-')) {
            if (!$secure || $path !== '/' || $domain !== null || $partitioned) {
                throw new InvalidArgumentException('__Host- remember-me cookie requires secure, path=/ and no domain.');
            }
        }

        if (str_starts_with($cookieName, '__Secure-') && !$secure) {
            throw new InvalidArgumentException('__Secure- remember-me cookie requires secure.');
        }
    }

    public static function default(): self
    {
        return new self();
    }
}
