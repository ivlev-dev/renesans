<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3\Internal;

use Renesans\Quic\Http3\Http3ErrorCode;
use Renesans\Quic\Http3\Http3Exception;

final class Http3HeaderValidator
{
    /** @var array<string, true> */
    private const array FORBIDDEN_HEADERS = [
        'connection' => true,
        'keep-alive' => true,
        'proxy-connection' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
    ];

    /** @var array<string, true> */
    private const array PSEUDO_HEADERS = [
        ':method' => true,
        ':scheme' => true,
        ':authority' => true,
        ':path' => true,
        ':status' => true,
        ':protocol' => true,
    ];

    private const string TOKEN_CHARS = "abcdefghijklmnopqrstuvwxyz0123456789!#$%&'*+-.^_`|~";

    private const string INVALID_VALUE_CHARS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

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

        $length = \strlen($name);

        return \strspn($name, self::TOKEN_CHARS) === $length;
    }

    public static function isValidValue(string $value): bool
    {
        $length = \strlen($value);

        if ($length === 0) {
            return true;
        }

        if ($value[0] === ' ' || $value[0] === "\t" || $value[$length - 1] === ' ' || $value[$length - 1] === "\t") {
            return false;
        }

        return \strcspn($value, self::INVALID_VALUE_CHARS) === $length;
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     */
    public static function validateRegularHeaders(array $pairs): void
    {
        foreach ($pairs as $pair) {
            if (!self::isValidPair($pair)) {
                throw new Http3Exception('Invalid HTTP/3 header pair', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR);
            }

            $name = $pair[0];

            if ($name === '' || $name[0] === ':') {
                throw new Http3Exception('Pseudo-header is not allowed in additional HTTP/3 headers', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR);
            }

            self::validateRegularField($name, $pair[1], null);
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array{pseudo: array<string, string>, regular: list<array{0: string, 1: string}>}
     */
    public static function validateRequestHeaders(array $headers, int $streamId): array
    {
        $collected = self::collect($headers, $streamId);
        $pseudo = $collected['pseudo'];
        $regular = $collected['regular'];
        $hasHost = $collected['hasHost'];

        foreach ([':status'] as $forbidden) {
            if (isset($pseudo[$forbidden])) {
                throw new Http3Exception('Response pseudo-header in HTTP/3 request', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }
        }

        $method = $pseudo[':method'] ?? null;

        if ($method === null || $method === '') {
            throw new Http3Exception('Missing HTTP/3 pseudo-header: :method', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        if ($method === 'CONNECT') {
            $authority = $pseudo[':authority'] ?? null;

            if ($authority === null || $authority === '') {
                throw new Http3Exception('Missing HTTP/3 pseudo-header: :authority', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            if (!isset($pseudo[':protocol'])) {
                if (isset($pseudo[':scheme']) || isset($pseudo[':path'])) {
                    throw new Http3Exception('CONNECT request must not include :scheme or :path without :protocol', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
                }

                return ['pseudo' => $pseudo, 'regular' => $regular];
            }

            if ($pseudo[':protocol'] === '') {
                throw new Http3Exception('Empty HTTP/3 :protocol pseudo-header', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            $scheme = $pseudo[':scheme'] ?? null;

            if ($scheme !== 'http' && $scheme !== 'https') {
                throw new Http3Exception('Missing HTTP/3 pseudo-header: :scheme', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            if ($pseudo[':protocol'] === 'webtransport-h3' && $scheme !== 'https') {
                throw new Http3Exception('WebTransport-h3 extended CONNECT requires :scheme=https', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            $path = $pseudo[':path'] ?? null;

            if ($path === null || $path === '' || $path[0] !== '/') {
                throw new Http3Exception('Missing or invalid HTTP/3 pseudo-header: :path', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            return ['pseudo' => $pseudo, 'regular' => $regular];
        }

        if (isset($pseudo[':protocol'])) {
            throw new Http3Exception('Unexpected HTTP/3 :protocol pseudo-header', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        $scheme = $pseudo[':scheme'] ?? null;

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new Http3Exception('Missing HTTP/3 pseudo-header: :scheme', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        $path = $pseudo[':path'] ?? null;

        if ($path === null || $path === '') {
            throw new Http3Exception('Missing HTTP/3 pseudo-header: :path', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        $authority = $pseudo[':authority'] ?? null;

        if (($authority === null || $authority === '') && !$hasHost) {
            throw new Http3Exception('Missing HTTP/3 pseudo-header: :authority', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        return ['pseudo' => $pseudo, 'regular' => $regular];
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array{pseudo: array<string, string>, regular: list<array{0: string, 1: string}>}
     */
    public static function validateResponseHeaders(array $headers, int $streamId): array
    {
        $collected = self::collect($headers, $streamId);
        $pseudo = $collected['pseudo'];

        foreach ([
            ':method',
            ':scheme',
            ':authority',
            ':path',
            ':protocol',
        ] as $forbidden) {
            if (isset($pseudo[$forbidden])) {
                throw new Http3Exception('Request pseudo-header in HTTP/3 response', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }
        }

        $status = $pseudo[':status'] ?? null;

        if ($status === null || \preg_match('/^[1-5][0-9]{2}$/', $status) !== 1) {
            throw new Http3Exception('HTTP/3 response has no valid :status', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        if ($status === '101') {
            throw new Http3Exception('HTTP/3 forbids 101 Switching Protocols', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        return ['pseudo' => $pseudo, 'regular' => $collected['regular']];
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public static function validateTrailers(array $headers, int $streamId): void
    {
        $collected = self::collect($headers, $streamId);

        if ($collected['pseudo'] !== []) {
            throw new Http3Exception('Pseudo-header in HTTP/3 trailers', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array{pseudo: array<string, string>, regular: list<array{0: string, 1: string}>}
     */
    public static function validatePushPromiseHeaders(array $headers, int $streamId): array
    {
        $collected = self::validateRequestHeaders($headers, $streamId);

        if (isset($collected['pseudo'][':protocol'])) {
            throw new Http3Exception('PUSH_PROMISE must not include :protocol', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        return $collected;
    }

    /**
     * @param list<array{0: string, 1: string}> $regular
     * @return int|null
     */
    public static function contentLength(array $regular, int $streamId): ?int
    {
        $value = null;

        foreach ($regular as [$name, $headerValue]) {
            if ($name !== 'content-length') {
                continue;
            }

            if ($value !== null) {
                throw new Http3Exception('Duplicate HTTP/3 content-length header', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            if (\preg_match('/^[0-9]+$/', $headerValue) !== 1) {
                throw new Http3Exception('Invalid HTTP/3 content-length header', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            $parsed = (int) $headerValue;

            if ((string) $parsed !== $headerValue || $parsed < 0) {
                throw new Http3Exception('Invalid HTTP/3 content-length header', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            $value = $parsed;
        }

        return $value;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public static function fieldSectionSize(array $headers): int
    {
        $size = 0;

        foreach ($headers as $header) {
            $size += \strlen($header[0]) + \strlen($header[1]) + 32;
        }

        return $size;
    }

    private static function isValidPair(mixed $pair): bool
    {
        return \is_array($pair)
            && isset($pair[0], $pair[1])
            && \is_string($pair[0])
            && \is_string($pair[1]);
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array{error: ?string, pseudo: array<string, string>, regular: list<array{0: string, 1: string}>, hasHost: bool}
     */
    private static function collect(array $headers, int $streamId): array
    {
        $pseudo = [];
        $regular = [];
        $seenRegular = false;
        $hasHost = false;

        foreach ($headers as $header) {
            if (!self::isValidPair($header)) {
                throw new Http3Exception('Malformed HTTP/3 header entry', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            $name = $header[0];
            $value = $header[1];

            if (!self::isValidName($name) || !self::isValidValue($value)) {
                throw new Http3Exception('Invalid HTTP/3 header name or value', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            if ($name[0] === ':') {
                if ($seenRegular) {
                    throw new Http3Exception('Pseudo-header after regular header', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
                }

                if (!isset(self::PSEUDO_HEADERS[$name])) {
                    throw new Http3Exception('Unknown HTTP/3 pseudo-header: ' . $name, 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
                }

                if (isset($pseudo[$name])) {
                    throw new Http3Exception('Duplicate HTTP/3 pseudo-header: ' . $name, 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
                }

                $pseudo[$name] = $value;

                continue;
            }

            $seenRegular = true;
            self::validateRegularSemantics($name, $value, $streamId);

            if ($name === 'host') {
                $hasHost = true;
            }

            $regular[] = [$name, $value];
        }

        return ['error' => null, 'pseudo' => $pseudo, 'regular' => $regular, 'hasHost' => $hasHost];
    }

    private static function validateRegularField(string $name, string $value, ?int $streamId): void
    {
        if (!self::isValidName($name) || !self::isValidValue($value)) {
            throw new Http3Exception('Invalid HTTP/3 header name or value', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        if ($name[0] === ':') {
            throw new Http3Exception('Unexpected pseudo-header: ' . $name, 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        self::validateRegularSemantics($name, $value, $streamId);
    }

    private static function validateRegularSemantics(string $name, string $value, ?int $streamId): void
    {
        if (isset(self::FORBIDDEN_HEADERS[$name])) {
            throw new Http3Exception('Connection-specific header is forbidden in HTTP/3: ' . $name, 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        if ($name === 'te' && \strtolower(\trim($value)) !== 'trailers') {
            throw new Http3Exception('HTTP/3 TE header may only contain trailers', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }
    }
}
