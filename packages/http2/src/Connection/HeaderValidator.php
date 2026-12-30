<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

final class HeaderValidator
{
    private const string TOKEN_CHARS = "!#$%&'*+-.^_`|~0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ";

    private const string LOWER_TOKEN_CHARS = "!#$%&'*+-.^_`|~0123456789abcdefghijklmnopqrstuvwxyz";

    private const string VALUE_FORBIDDEN = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    private const string HOST_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_~!$&'()*+,;=.%-";

    private const string PATH_FORBIDDEN = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x20\x7F#";

    private const string AUTHORITY_FORBIDDEN = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x20\x7F/@";

    /**
     * @var array<string, true>
     */
    private const array FORBIDDEN_HEADER_MAP = [
        'connection' => true,
        'keep-alive' => true,
        'proxy-connection' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const array PSEUDO_HEADER_MAP = [
        ':method' => true,
        ':scheme' => true,
        ':authority' => true,
        ':path' => true,
        ':status' => true,
        ':protocol' => true,
    ];

    public static function isValidName(string $name): bool
    {
        $length = \strlen($name);

        if ($length === 0) {
            return false;
        }

        if ($name[0] === ':') {
            if ($length === 1) {
                return false;
            }

            return \strspn($name, self::LOWER_TOKEN_CHARS, 1) === $length - 1;
        }

        return \strspn($name, self::LOWER_TOKEN_CHARS) === $length;
    }

    public static function isValidValue(string $value): bool
    {
        $length = \strlen($value);

        if ($length === 0) {
            return true;
        }

        $first = $value[0];
        $last = $value[$length - 1];

        if ($first === ' ' || $first === "\t" || $last === ' ' || $last === "\t") {
            return false;
        }

        return \strcspn($value, self::VALUE_FORBIDDEN) === $length;
    }

    public static function isForbiddenConnectionHeader(string $name): bool
    {
        return isset(self::FORBIDDEN_HEADER_MAP[$name]);
    }

    public static function isValidTeValue(string $value): bool
    {
        if ($value === 'trailers') {
            return true;
        }

        return \strtolower(\trim($value)) === 'trailers';
    }

    public static function isValidToken(string $value): bool
    {
        return $value !== '' && \strspn($value, self::TOKEN_CHARS) === \strlen($value);
    }

    public static function isValidMethod(string $method): bool
    {
        return self::isValidToken($method);
    }

    public static function isValidProtocol(string $protocol): bool
    {
        return self::isValidToken($protocol);
    }

    public static function isValidPath(string $path, string $method = ''): bool
    {
        if ($path === '') {
            return false;
        }

        if ($path === '*') {
            return \strcasecmp($method, 'OPTIONS') === 0;
        }

        return $path[0] === '/' && \strcspn($path, self::PATH_FORBIDDEN) === \strlen($path);
    }

    public static function isValidAuthority(string $authority): bool
    {
        if ($authority === '' || \strcspn($authority, self::AUTHORITY_FORBIDDEN) !== \strlen($authority)) {
            return false;
        }

        if ($authority[0] === '[') {
            $closing = \strpos($authority, ']');

            if ($closing === false) {
                return false;
            }

            $host = \substr($authority, 1, $closing - 1);

            if ($host === '' || \strspn($host, '0123456789ABCDEFabcdef:.') !== \strlen($host)) {
                return false;
            }

            $rest = \substr($authority, $closing + 1);

            if ($rest === '') {
                return true;
            }

            if ($rest[0] !== ':') {
                return false;
            }

            return self::isValidPort(\substr($rest, 1));
        }

        $colon = \strpos($authority, ':');

        if ($colon === false) {
            return \strspn($authority, self::HOST_CHARS) === \strlen($authority);
        }

        if (\strpos($authority, ':', $colon + 1) !== false) {
            return false;
        }

        $host = \substr($authority, 0, $colon);

        if ($host === '' || \strspn($host, self::HOST_CHARS) !== \strlen($host)) {
            return false;
        }

        return self::isValidPort(\substr($authority, $colon + 1));
    }

    public static function normalizeAuthority(string $authority, ?string $scheme = null): string
    {
        if ($authority !== '' && $authority[0] === '[') {
            $closing = \strpos($authority, ']');

            if ($closing === false) {
                return \strtolower($authority);
            }

            $host = '[' . \strtolower(\substr($authority, 1, $closing - 1)) . ']';
            $rest = \substr($authority, $closing + 1);
            $port = $rest !== '' ? (int) \substr($rest, 1) : null;
        } else {
            $colon = \strpos($authority, ':');

            if ($colon === false) {
                $host = \strtolower($authority);
                $port = null;
            } else {
                $host = \strtolower(\substr($authority, 0, $colon));
                $port = (int) \substr($authority, $colon + 1);
            }
        }

        if ($port !== null && $scheme !== null) {
            $scheme = \strtolower($scheme);
            $defaultPort = $scheme === 'http' ? 80 : ($scheme === 'https' ? 443 : null);

            if ($port === $defaultPort) {
                $port = null;
            }
        }

        return $port === null ? $host : $host . ':' . $port;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public static function headerListSize(array $headers): int
    {
        $size = 0;

        foreach ($headers as $header) {
            $size += \strlen($header[0]) + \strlen($header[1]) + 32;
        }

        return $size;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public static function fitsHeaderListLimits(array $headers, int $maxCount, int $maxBytes): bool
    {
        if (\count($headers) > $maxCount) {
            return false;
        }

        $size = 0;

        foreach ($headers as $header) {
            $size += \strlen($header[0]) + \strlen($header[1]) + 32;

            if ($size > $maxBytes) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<int, mixed>> $headers
     * @param bool $allowExtendedConnect RFC 8441 extended CONNECT (:protocol)
     */
    public static function validateHeaderList(
        array $headers,
        bool $isRequest,
        bool $isResponse,
        bool $isTrailers,
        bool $allowExtendedConnect = true,
    ): ?string {
        $collected = self::collectHeaders($headers);

        if ($collected['error'] !== null) {
            return $collected['error'];
        }

        $pseudo = $collected['pseudo'];

        if ($isTrailers) {
            return $pseudo === [] ? null : 'Pseudo-header in trailing headers';
        }

        if ($isRequest) {
            if (isset($pseudo[':status'])) {
                return 'Response pseudo-header in request';
            }

            return self::validateRequestPseudoHeaders($pseudo, $collected['hostValues'], $allowExtendedConnect);
        }

        if ($isResponse) {
            return self::validateResponsePseudoHeaders($pseudo);
        }

        return null;
    }

    private static function isValidPort(string $port): bool
    {
        $length = \strlen($port);

        if ($length === 0 || $length > 5 || \strspn($port, '0123456789') !== $length) {
            return false;
        }

        $number = (int) $port;

        return $number >= 1 && $number <= 65535;
    }

    /**
     * @param list<array<int, mixed>> $headers
     * @return array{error: ?string, pseudo: array<string, string>, hostValues: list<string>}
     */
    private static function collectHeaders(array $headers): array
    {
        $pseudo = [];
        $seenRegular = false;
        $hostValues = [];

        foreach ($headers as $header) {
            if (!isset($header[0], $header[1]) || !\is_string($header[0]) || !\is_string($header[1])) {
                return ['error' => 'Malformed header entry', 'pseudo' => $pseudo, 'hostValues' => $hostValues];
            }

            $name = $header[0];
            $value = $header[1];

            if (!self::isValidName($name)) {
                return ['error' => 'Invalid header name', 'pseudo' => $pseudo, 'hostValues' => $hostValues];
            }

            if (!self::isValidValue($value)) {
                return ['error' => 'Invalid header value', 'pseudo' => $pseudo, 'hostValues' => $hostValues];
            }

            if ($name[0] === ':') {
                if ($seenRegular) {
                    return ['error' => 'Pseudo-header after regular header', 'pseudo' => $pseudo, 'hostValues' => $hostValues];
                }

                if (!isset(self::PSEUDO_HEADER_MAP[$name])) {
                    return ['error' => 'Unknown pseudo-header', 'pseudo' => $pseudo, 'hostValues' => $hostValues];
                }

                if (isset($pseudo[$name])) {
                    return ['error' => 'Duplicate pseudo-header', 'pseudo' => $pseudo, 'hostValues' => $hostValues];
                }

                $pseudo[$name] = $value;

                continue;
            }

            $seenRegular = true;

            if (self::isForbiddenConnectionHeader($name)) {
                return ['error' => 'Connection-specific header is forbidden', 'pseudo' => $pseudo, 'hostValues' => $hostValues];
            }

            if ($name === 'te' && !self::isValidTeValue($value)) {
                return ['error' => 'TE header may only contain trailers', 'pseudo' => $pseudo, 'hostValues' => $hostValues];
            }

            if ($name === 'host') {
                $hostValues[] = $value;
            }
        }

        return ['error' => null, 'pseudo' => $pseudo, 'hostValues' => $hostValues];
    }

    /**
     * @param array<string, string> $pseudo
     * @param list<string> $hostValues
     */
    private static function validateRequestPseudoHeaders(array $pseudo, array $hostValues, bool $allowExtendedConnect): ?string
    {
        $method = $pseudo[':method'] ?? null;

        if ($method === null || $method === '') {
            return 'Missing :method pseudo-header';
        }

        if (!self::isValidMethod($method)) {
            return 'Invalid :method pseudo-header';
        }

        if ($method === 'CONNECT') {
            return self::validateConnectPseudoHeaders($pseudo, $hostValues, $allowExtendedConnect);
        }

        if (isset($pseudo[':protocol'])) {
            return 'Unexpected :protocol pseudo-header';
        }

        $scheme = $pseudo[':scheme'] ?? null;

        if ($scheme !== 'http' && $scheme !== 'https') {
            return 'Missing or invalid :scheme pseudo-header';
        }

        $path = $pseudo[':path'] ?? null;

        if ($path === null || $path === '') {
            return 'Missing :path pseudo-header';
        }

        if (!self::isValidPath($path, $method)) {
            return 'Invalid :path pseudo-header';
        }

        $authority = $pseudo[':authority'] ?? null;

        if ($authority !== null && !self::isValidAuthority($authority)) {
            return 'Invalid :authority pseudo-header';
        }

        if (\count($hostValues) > 1) {
            return 'Duplicate host header';
        }

        if ($hostValues !== []) {
            $host = $hostValues[0];

            if (!self::isValidAuthority($host)) {
                return 'Invalid host header';
            }

            if (
                $authority !== null
                && self::normalizeAuthority($host, $scheme) !== self::normalizeAuthority($authority, $scheme)
            ) {
                return 'Conflicting :authority and host headers';
            }
        }

        if ($authority === null && $hostValues === []) {
            return 'Missing :authority pseudo-header';
        }

        return null;
    }

    /**
     * @param array<string, string> $pseudo
     * @param list<string> $hostValues
     */
    private static function validateConnectPseudoHeaders(
        array $pseudo,
        array $hostValues,
        bool $allowExtendedConnect,
    ): ?string {
        $authority = $pseudo[':authority'] ?? null;

        if (($authority === null || $authority === '') && $hostValues === []) {
            return 'Missing :authority pseudo-header for CONNECT';
        }

        if ($authority !== null && !self::isValidAuthority($authority)) {
            return 'Invalid :authority pseudo-header';
        }

        if (\count($hostValues) > 1) {
            return 'Duplicate host header';
        }

        if ($hostValues !== []) {
            $host = $hostValues[0];

            if (!self::isValidAuthority($host)) {
                return 'Invalid host header';
            }

            if ($authority !== null && self::normalizeAuthority($host) !== self::normalizeAuthority($authority)) {
                return 'Conflicting :authority and host headers';
            }
        }

        if (!isset($pseudo[':protocol'])) {
            if (isset($pseudo[':scheme']) || isset($pseudo[':path'])) {
                return 'CONNECT request must not include :scheme or :path without :protocol';
            }

            return null;
        }

        if (!$allowExtendedConnect) {
            return 'Extended CONNECT is not supported';
        }

        if (!self::isValidProtocol($pseudo[':protocol'])) {
            return 'Invalid :protocol pseudo-header';
        }

        $scheme = $pseudo[':scheme'] ?? null;

        if ($scheme !== 'http' && $scheme !== 'https') {
            return 'Missing or invalid :scheme pseudo-header for extended CONNECT';
        }

        $path = $pseudo[':path'] ?? null;

        if ($path === null || $path === '' || !self::isValidPath($path, 'CONNECT')) {
            return 'Missing or invalid :path pseudo-header for extended CONNECT';
        }

        return null;
    }

    /**
     * @param array<string, string> $pseudo
     */
    private static function validateResponsePseudoHeaders(array $pseudo): ?string
    {
        if (
            isset($pseudo[':method'])
            || isset($pseudo[':scheme'])
            || isset($pseudo[':authority'])
            || isset($pseudo[':path'])
            || isset($pseudo[':protocol'])
        ) {
            return 'Request pseudo-header in response';
        }

        $status = $pseudo[':status'] ?? null;

        if (
            $status === null
            || \strlen($status) !== 3
            || $status[0] < '1'
            || $status[0] > '5'
            || \strspn($status, '0123456789') !== 3
        ) {
            return 'Missing or invalid :status pseudo-header';
        }

        if ($status === '101') {
            return 'HTTP/2 forbids 101 Switching Protocols status';
        }

        return null;
    }
}
