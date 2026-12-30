<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Internal;

/**
 * @internal
 */
final class Handshake
{
    public const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    public static function acceptKey(string $key): string
    {
        return \base64_encode(\sha1($key . self::GUID, true));
    }

    public static function isValidKey(string $key): bool
    {
        $key = \trim($key);

        if ($key === '' || \strlen($key) > 64) {
            return false;
        }

        $decoded = \base64_decode($key, true);

        if ($decoded === false || \strlen($decoded) !== 16) {
            return false;
        }

        return \base64_encode($decoded) === $key;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    public static function tokens(array $values): array
    {
        $tokens = [];

        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new \InvalidArgumentException('Header values must be strings');
            }

            foreach (\explode(',', $value) as $part) {
                $token = \strtolower(\trim($part));

                if ($token !== '' && !\in_array($token, $tokens, true)) {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    public static function hasToken(array $values, string $token): bool
    {
        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new \InvalidArgumentException('Header values must be strings');
            }
        }

        $needle = \strtolower($token);

        foreach ($values as $value) {
            foreach (\explode(',', $value) as $part) {
                if (\strtolower(\trim($part)) === $needle) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    public static function protocols(array $values): array
    {
        $protocols = [];

        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new \InvalidArgumentException('Header values must be strings');
            }

            foreach (\explode(',', $value) as $part) {
                $protocol = \trim($part);

                if ($protocol !== '' && !\in_array($protocol, $protocols, true)) {
                    $protocols[] = $protocol;
                }
            }
        }

        return $protocols;
    }

    /**
     * @param list<string> $offered
     * @param list<string> $supported
     */
    public static function selectProtocol(array $offered, array $supported): ?string
    {
        if ($offered === [] || $supported === []) {
            return null;
        }

        foreach ($offered as $protocol) {
            if (\in_array($protocol, $supported, true)) {
                return $protocol;
            }
        }

        return null;
    }

    public static function normalizeOrigin(string $origin): ?string
    {
        $origin = \trim($origin);

        if ($origin === '' || $origin === 'null' || \preg_match('/[\x00-\x20\x7F]/', $origin) === 1) {
            return null;
        }

        $parts = \parse_url($origin);

        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (\array_key_exists('user', $parts)
            || \array_key_exists('pass', $parts)
            || \array_key_exists('query', $parts)
            || \array_key_exists('fragment', $parts)
        ) {
            return null;
        }

        if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            return null;
        }

        $scheme = \strtolower((string) $parts['scheme']);
        $host = \strtolower((string) $parts['host']);

        if (!\in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        if (\preg_match('/[\x00-\x20\x7F\/]/', $host) === 1) {
            return null;
        }

        if (\str_contains($host, ':') && !\str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if ($port !== null) {
            if ($port < 1) {
                return null;
            }

            $defaultPort = $scheme === 'http' ? 80 : 443;

            if ($port === $defaultPort) {
                $port = null;
            }
        }

        return $scheme . '://' . $host . ($port !== null ? ':' . $port : '');
    }

    public static function originMatchesHost(
        string $normalizedOrigin,
        string $hostHeader,
        ?string $requestScheme = null,
    ): bool {
        $hostHeader = \trim($hostHeader);

        if ($hostHeader === '' || \strcspn($hostHeader, ' \t\r\n\/?#@') !== \strlen($hostHeader)) {
            return false;
        }

        $parts = \parse_url('http://' . $hostHeader);

        if (!\is_array($parts) || !isset($parts['host'])) {
            return false;
        }

        $originParts = \parse_url($normalizedOrigin);

        if (!\is_array($originParts) || !isset($originParts['scheme'], $originParts['host'])) {
            return false;
        }

        $originScheme = \strtolower((string) $originParts['scheme']);

        if ($requestScheme !== null && $originScheme !== \strtolower($requestScheme)) {
            return false;
        }

        $host = \strtolower((string) $parts['host']);

        if (\str_contains($host, ':') && !\str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        if ($host !== \strtolower((string) $originParts['host'])) {
            return false;
        }

        $originPort = isset($originParts['port']) ? (int) $originParts['port'] : null;
        $hostPort = isset($parts['port']) ? (int) $parts['port'] : null;

        if ($hostPort === null) {
            return $originPort === null;
        }

        if ($originPort === null) {
            $originPort = $originScheme === 'http' ? 80 : 443;
        }

        return $hostPort === $originPort;
    }
}
