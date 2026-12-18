<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Internal;

use InvalidArgumentException;

final class Origin
{
    private const HOST_CHARACTERS = 'abcdefghijklmnopqrstuvwxyz0123456789.-:[]';

    private const MAX_CACHED_ORIGINS = 128;

    /**
     * @var array<string, string>
     */
    private static array $normalizedOrigins = [];

    public static function normalize(string $origin): string
    {
        $cached = self::$normalizedOrigins[$origin] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        if ($origin === '' || strpbrk($origin, " \t\n\r\x0b\x0c") !== false) {
            throw new InvalidArgumentException('Origin must be a non-empty serialized origin without whitespace.');
        }

        $parts = parse_url($origin);

        if (!is_array($parts)) {
            throw new InvalidArgumentException('Origin is malformed.');
        }

        if (
            isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('Origin must not contain userinfo, query, or fragment.');
        }

        if (isset($parts['path']) && $parts['path'] !== '') {
            throw new InvalidArgumentException('Origin must not contain a path.');
        }

        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        $port = $parts['port'] ?? null;

        if (!is_string($scheme) || !is_string($host) || $host === '') {
            throw new InvalidArgumentException('Origin must contain a scheme and a host.');
        }

        if ($port !== null && $port < 1) {
            throw new InvalidArgumentException('Origin port is invalid.');
        }

        $scheme = strtolower($scheme);
        $host = strtolower($host);

        if ($scheme !== 'https' && $scheme !== 'http') {
            throw new InvalidArgumentException('Origin scheme must be https or http.');
        }

        if ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true)) {
            throw new InvalidArgumentException('Insecure http origins are allowed only for loopback hosts.');
        }

        if (strspn($host, self::HOST_CHARACTERS) !== strlen($host)) {
            throw new InvalidArgumentException('Origin host contains unsupported characters.');
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;

        if ($port === $defaultPort) {
            $port = null;
        }

        $normalized = $scheme . '://' . $host . ($port === null ? '' : ':' . $port);

        if (count(self::$normalizedOrigins) >= self::MAX_CACHED_ORIGINS) {
            unset(self::$normalizedOrigins[array_key_first(self::$normalizedOrigins)]);
        }

        self::$normalizedOrigins[$origin] = $normalized;

        return $normalized;
    }
}
