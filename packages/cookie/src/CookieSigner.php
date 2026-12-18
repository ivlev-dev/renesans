<?php

declare(strict_types=1);

namespace Renesans\Cookie;

use InvalidArgumentException;

final class CookieSigner
{
    private const string VERSION = 'v1';

    private const string B64URL = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    private const string B64URL_REM2 = 'AQgw';

    private const string B64URL_REM3 = 'AEIMQUYcgkosw048';

    private const string DIGITS = '0123456789';

    /**
     * @var list<string>
     */
    private readonly array $keys;

    /**
     * @param string|list<string> $secrets
     */
    public function __construct(string|array $secrets)
    {
        $list = is_array($secrets) ? $secrets : [$secrets];

        if ($list === []) {
            throw new InvalidArgumentException('At least one secret is required');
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

    public function sign(string $value, int $ttlSeconds = 0, ?int $now = null): string
    {
        if ($value === '') {
            throw new InvalidArgumentException('Value to sign must not be empty');
        }

        if ($ttlSeconds < 0) {
            throw new InvalidArgumentException('TTL must not be negative');
        }

        $current = $now ?? time();
        $expires = $ttlSeconds > 0 ? $current + $ttlSeconds : 0;
        $encoded = self::base64UrlEncode($value);
        $payload = self::VERSION . '.' . $encoded . '.' . $expires;
        $signature = self::base64UrlEncode(hash_hmac('sha256', $payload, $this->keys[0], true));

        return $payload . '.' . $signature;
    }

    public function verify(string $signed, ?int $now = null): ?string
    {
        $parts = explode('.', $signed);

        if (count($parts) !== 4) {
            return null;
        }

        [$version, $encoded, $expiresRaw, $signatureRaw] = $parts;

        if ($version !== self::VERSION || $encoded === '' || $expiresRaw === '' || $signatureRaw === '') {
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

        $payload = self::VERSION . '.' . $encoded . '.' . $expiresRaw;
        $matched = false;

        foreach ($this->keys as $key) {
            if (hash_equals(hash_hmac('sha256', $payload, $key, true), $signature)) {
                $matched = true;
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

    public function unsign(string $signed, ?int $now = null): string
    {
        $value = $this->verify($signed, $now);

        if ($value === null) {
            throw new CookieSignatureException('Cookie signature is invalid or expired');
        }

        return $value;
    }

    public function signCookie(Cookie $cookie, int $ttlSeconds = 0, ?int $now = null): Cookie
    {
        return $cookie->withValue($this->sign($cookie->value, $ttlSeconds, $now));
    }

    public function verifyCookie(Cookie $cookie, ?int $now = null): ?string
    {
        return $this->verify($cookie->value, $now);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function decodeBase64UrlUnchecked(string $value): ?string
    {
        $length = strlen($value);

        if ($length === 0) {
            return null;
        }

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

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
