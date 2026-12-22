<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

/**
 * Shared RFC 9113 header field name/value and header list validation.
 */
final class HeaderValidator
{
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

    public static function isValidName(string $name): bool
    {
        if ($name === '') {
            return false;
        }

        if ($name[0] === ':') {
            $name = \substr($name, 1);

            if ($name === '') {
                return false;
            }
        }

        return \preg_match('/^[a-z0-9!#$%&\'*+\-.^_`|~]+$/', $name) === 1;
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

        return \preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) !== 1;
    }

    public static function isForbiddenConnectionHeader(string $name): bool
    {
        return isset(self::FORBIDDEN_HEADER_MAP[$name]);
    }

    public static function isValidTeValue(string $value): bool
    {
        return \strtolower(\trim($value)) === 'trailers';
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

            return self::validateRequestPseudoHeaders($pseudo, $collected['hasHost'], $allowExtendedConnect);
        }

        if ($isResponse) {
            return self::validateResponsePseudoHeaders($pseudo);
        }

        return null;
    }

    /**
     * @param list<array<int, mixed>> $headers
     * @return array{error: ?string, pseudo: array<string, string>, hasHost: bool}
     */
    private static function collectHeaders(array $headers): array
    {
        $pseudo = [];
        $seenRegular = false;
        $hasHost = false;

        foreach ($headers as $header) {
            if (!isset($header[0], $header[1]) || !\is_string($header[0]) || !\is_string($header[1])) {
                return ['error' => 'Malformed header entry', 'pseudo' => $pseudo, 'hasHost' => $hasHost];
            }

            $name = $header[0];
            $value = $header[1];

            if (!self::isValidName($name)) {
                return ['error' => 'Invalid header name', 'pseudo' => $pseudo, 'hasHost' => $hasHost];
            }

            if (!self::isValidValue($value)) {
                return ['error' => 'Invalid header value', 'pseudo' => $pseudo, 'hasHost' => $hasHost];
            }

            if ($name[0] === ':') {
                if ($seenRegular) {
                    return ['error' => 'Pseudo-header after regular header', 'pseudo' => $pseudo, 'hasHost' => $hasHost];
                }

                if (!\in_array($name, [':method', ':scheme', ':authority', ':path', ':status', ':protocol'], true)) {
                    return ['error' => 'Unknown pseudo-header', 'pseudo' => $pseudo, 'hasHost' => $hasHost];
                }

                if (isset($pseudo[$name])) {
                    return ['error' => 'Duplicate pseudo-header', 'pseudo' => $pseudo, 'hasHost' => $hasHost];
                }

                $pseudo[$name] = $value;

                continue;
            }

            $seenRegular = true;

            if (self::isForbiddenConnectionHeader($name)) {
                return ['error' => 'Connection-specific header is forbidden', 'pseudo' => $pseudo, 'hasHost' => $hasHost];
            }

            if ($name === 'te' && !self::isValidTeValue($value)) {
                return ['error' => 'TE header may only contain trailers', 'pseudo' => $pseudo, 'hasHost' => $hasHost];
            }

            if ($name === 'host') {
                $hasHost = true;
            }
        }

        return ['error' => null, 'pseudo' => $pseudo, 'hasHost' => $hasHost];
    }

    /**
     * @param array<string, string> $pseudo
     */
    private static function validateRequestPseudoHeaders(array $pseudo, bool $hasHost, bool $allowExtendedConnect): ?string
    {
        $method = $pseudo[':method'] ?? null;

        if ($method === null || $method === '') {
            return 'Missing :method pseudo-header';
        }

        if ($method === 'CONNECT') {
            return self::validateConnectPseudoHeaders($pseudo, $allowExtendedConnect);
        }

        if (isset($pseudo[':protocol'])) {
            return 'Unexpected :protocol pseudo-header';
        }

        $scheme = $pseudo[':scheme'] ?? null;
        $path = $pseudo[':path'] ?? null;

        if ($scheme !== 'http' && $scheme !== 'https') {
            return 'Missing or invalid :scheme pseudo-header';
        }

        if ($path === null || $path === '') {
            return 'Missing :path pseudo-header';
        }

        if (!isset($pseudo[':authority']) && !$hasHost) {
            return 'Missing :authority pseudo-header';
        }

        return null;
    }

    /**
     * @param array<string, string> $pseudo
     */
    private static function validateConnectPseudoHeaders(array $pseudo, bool $allowExtendedConnect): ?string
    {
        $authority = $pseudo[':authority'] ?? null;

        if ($authority === null || $authority === '') {
            return 'Missing :authority pseudo-header for CONNECT';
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

        if ($pseudo[':protocol'] === '') {
            return 'Empty :protocol pseudo-header';
        }

        $scheme = $pseudo[':scheme'] ?? null;
        $path = $pseudo[':path'] ?? null;

        if ($scheme !== 'http' && $scheme !== 'https') {
            return 'Missing or invalid :scheme pseudo-header for extended CONNECT';
        }

        if ($path === null || $path === '' || $path[0] !== '/') {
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

        if ($status === null || \preg_match('/^[1-5][0-9]{2}$/', $status) !== 1) {
            return 'Missing or invalid :status pseudo-header';
        }

        if ($status === '101') {
            return 'HTTP/2 forbids 101 Switching Protocols status';
        }

        return null;
    }
}
