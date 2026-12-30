<?php

declare(strict_types=1);

namespace Renesans\Cookie;

use InvalidArgumentException;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\InvalidTokenException;

final class CookieSigner
{
    private const string VERSION = 'v1';

    private const string CONTEXT_VERSION = 'v2';

    private const string B64URL = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    private const string B64URL_REM2 = 'AQgw';

    private const string B64URL_REM3 = 'AEIMQUYcgkosw048';

    private const string DIGITS = '0123456789';

    /**
     * @var list<string>
     */
    private readonly array $keys;

    private bool $legacyV1WarningLogged = false;

    /**
     * @param string|list<string> $secrets
     */
    public function __construct(
        string|array $secrets,
        private readonly bool $allowLegacyV1 = false,
        private readonly ?int $legacyV1Until = null,
    ) {
        $list = is_array($secrets) ? $secrets : [$secrets];

        if ($list === []) {
            throw new InvalidArgumentException('At least one secret is required');
        }

        if ($legacyV1Until !== null && $legacyV1Until < 0) {
            throw new InvalidArgumentException('Legacy v1 deadline must not be negative');
        }

        $keys = [];

        foreach ($list as $secret) {
            if ($secret === '') {
                throw new InvalidArgumentException('Secret must be a non-empty string');
            }

            $keys[] = hash('sha256', $secret, true);
        }

        $this->keys = $keys;
    }

    public function sign(string $value, int $ttlSeconds = 0, ?int $now = null, string $context = ''): string
    {
        if ($value === '') {
            throw new InvalidArgumentException('Value to sign must not be empty');
        }

        if ($ttlSeconds < 0) {
            throw new InvalidArgumentException('TTL must not be negative');
        }

        $current = $now ?? time();
        $expires = (string) ($ttlSeconds > 0 ? $current + $ttlSeconds : 0);
        $encoded = Base64Url::encode($value);
        $version = $context === '' ? self::VERSION : self::CONTEXT_VERSION;
        $payload = $version . '.' . $encoded . '.' . $expires;
        $signature = Base64Url::encode(hash_hmac('sha256', self::signingInput($version, $encoded, $expires, $context), $this->keys[0], true));

        return $payload . '.' . $signature;
    }

    public function verify(string $signed, ?int $now = null, string $context = ''): ?string
    {
        $parts = explode('.', $signed);

        if (count($parts) !== 4) {
            return null;
        }

        [$version, $encoded, $expiresRaw, $signatureRaw] = $parts;

        if (($version !== self::VERSION && $version !== self::CONTEXT_VERSION)
            || $encoded === ''
            || $expiresRaw === ''
            || $signatureRaw === ''
        ) {
            return null;
        }

        if ($version === self::VERSION && $context !== '') {
            return null;
        }

        if ($version === self::CONTEXT_VERSION && $context === '') {
            return null;
        }

        if (strspn($expiresRaw, self::DIGITS) !== strlen($expiresRaw)
            || ($expiresRaw[0] === '0' && strlen($expiresRaw) > 1)
        ) {
            return null;
        }

        if (strspn($encoded, self::B64URL) !== strlen($encoded)
            || strspn($signatureRaw, self::B64URL) !== strlen($signatureRaw)
        ) {
            return null;
        }

        $signature = self::decodeBase64UrlUnchecked($signatureRaw);

        if ($signature === null) {
            return null;
        }

        $signingInput = $version === self::VERSION
            ? self::VERSION . '.' . $encoded . '.' . $expiresRaw
            : self::signingInput(self::CONTEXT_VERSION, $encoded, $expiresRaw, $context);
        $matched = false;

        foreach ($this->keys as $key) {
            if (hash_equals(hash_hmac('sha256', $signingInput, $key, true), $signature)) {
                $matched = true;
                break;
            }
        }

        if (!$matched) {
            return null;
        }

        $expires = (int) $expiresRaw;

        if ($expires !== 0 && ($now ?? time()) >= $expires) {
            return null;
        }

        return self::decodeBase64UrlUnchecked($encoded);
    }

    public function unsign(string $signed, ?int $now = null, string $context = ''): string
    {
        $value = $this->verify($signed, $now, $context);

        if ($value === null) {
            throw new CookieSignatureException('Cookie signature is invalid or expired');
        }

        return $value;
    }

    public function signCookie(Cookie $cookie, int $ttlSeconds = 0, ?int $now = null, string $purpose = ''): Cookie
    {
        return $cookie->withValue($this->sign(
            $cookie->value,
            $ttlSeconds,
            $now,
            self::cookieContext($cookie, $purpose),
        ));
    }

    public function verifyCookie(Cookie $cookie, ?int $now = null, string $purpose = ''): ?string
    {
        $value = $this->verify($cookie->value, $now, self::cookieContext($cookie, $purpose));

        if ($value !== null) {
            return $value;
        }

        if ($purpose !== '' || !$this->legacyV1Allowed($now ?? time())) {
            return null;
        }

        $legacy = $this->verify($cookie->value, $now);

        if ($legacy !== null && !$this->legacyV1WarningLogged) {
            $this->legacyV1WarningLogged = true;
            error_log('CookieSigner accepted a legacy v1 cookie signature; migrate the cookie to v2 context binding.');
        }

        return $legacy;
    }

    private function legacyV1Allowed(int $now): bool
    {
        if (!$this->allowLegacyV1) {
            return false;
        }

        return $this->legacyV1Until === null || $now < $this->legacyV1Until;
    }

    private static function signingInput(string $version, string $encoded, string $expires, string $context): string
    {
        if ($context === '') {
            return $version . '.' . $encoded . '.' . $expires;
        }

        return $version . "\0" . hash('sha256', $context) . "\0" . $encoded . "\0" . $expires;
    }

    private static function cookieContext(Cookie $cookie, string $purpose): string
    {
        return 'cookie' . "\0" . $cookie->name . "\0" . $cookie->path . "\0" . ($cookie->domain ?? '') . "\0" . $purpose;
    }

    private static function decodeBase64UrlUnchecked(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        $length = strlen($value);
        $remainder = $length % 4;

        if ($remainder === 1) {
            return null;
        }

        if ($remainder === 2
            ? strpos(self::B64URL_REM2, $value[$length - 1]) === false
            : ($remainder === 3 && strpos(self::B64URL_REM3, $value[$length - 1]) === false)
        ) {
            return null;
        }

        try {
            $decoded = Base64Url::decode($value);
        } catch (InvalidTokenException) {
            return null;
        }

        return Base64Url::encode($decoded) === $value ? $decoded : null;
    }
}
