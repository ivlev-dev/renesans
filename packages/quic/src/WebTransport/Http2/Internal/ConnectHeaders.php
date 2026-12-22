<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2\Internal;

use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\WebTransport\Http2\HeaderValidator;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\WebTransportInit;

/**
 * Parsing and validation of HTTP/2 extended CONNECT headers for WebTransport.
 *
 * @internal
 */
final class ConnectHeaders
{
    /**
     * @param array<string|int, mixed> $headers
     * @return list<array{0: string, 1: string}>
     */
    public static function connect(
        string $authority,
        string $path,
        array $headers = [],
        bool $schemeHttps = true,
    ): array {
        $pairs = [
            [':method', 'CONNECT'],
            [':protocol', Http2WebTransportSession::PROTOCOL],
            [':scheme', $schemeHttps ? 'https' : 'http'],
            [':authority', $authority],
            [':path', $path],
        ];

        foreach (self::normalize($headers) as $pair) {
            $pairs[] = $pair;
        }

        return $pairs;
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public static function isWebTransportConnect(array $headers): bool
    {
        try {
            self::validate($headers);

            return true;
        } catch (Http3Exception) {
            return false;
        }
    }

    /**
     * @param array<string|int, mixed> $headers
     * @throws Http3Exception When the request is not a WebTransport extended CONNECT.
     */
    public static function validate(array $headers): void
    {
        $normalized = self::normalize($headers);
        $pseudo = [];
        $seenRegular = false;

        foreach ($normalized as [$name, $value]) {
            if (!HeaderValidator::isValidName($name) || !HeaderValidator::isValidValue($value)) {
                throw new Http3Exception('Invalid HTTP/2 request header');
            }

            if ($name[0] === ':') {
                if ($seenRegular) {
                    throw new Http3Exception('Pseudo-header must precede regular headers');
                }

                if (!\in_array($name, [':method', ':protocol', ':scheme', ':authority', ':path'], true)) {
                    throw new Http3Exception('Unknown or misplaced HTTP/2 request pseudo-header: ' . $name);
                }

                if (isset($pseudo[$name])) {
                    throw new Http3Exception('Duplicate HTTP/2 pseudo-header: ' . $name);
                }

                $pseudo[$name] = $value;

                continue;
            }

            $seenRegular = true;

            if (\preg_match('/^[a-z0-9!#$%&\'*+\-.^_`|~]+$/', $name) !== 1) {
                throw new Http3Exception('Invalid HTTP/2 header name: ' . $name);
            }

            if (\in_array($name, ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'], true)) {
                throw new Http3Exception('Connection-specific HTTP/2 header is forbidden: ' . $name);
            }

            if ($name === 'te' && \strtolower(\trim($value)) !== 'trailers') {
                throw new Http3Exception('TE HTTP/2 header may only contain trailers');
            }
        }

        if (($pseudo[':method'] ?? null) !== 'CONNECT' || ($pseudo[':protocol'] ?? null) !== Http2WebTransportSession::PROTOCOL) {
            throw new Http3Exception('HTTP/2 request is not a WebTransport extended CONNECT');
        }

        $scheme = $pseudo[':scheme'] ?? null;

        if ($scheme !== 'https') {
            throw new Http3Exception('WebTransport extended CONNECT requires :scheme=https');
        }

        $authority = $pseudo[':authority'] ?? null;

        if ($authority === null || $authority === '') {
            throw new Http3Exception('WebTransport extended CONNECT requires :authority');
        }

        $path = $pseudo[':path'] ?? null;

        if ($path === null || $path === '' || $path[0] !== '/') {
            throw new Http3Exception('WebTransport extended CONNECT requires a valid :path');
        }

        WebTransportInit::fromHeaders($normalized);
    }

    /**
     * Returns the response :status, 0 when absent, or null when malformed.
     *
     * @param list<array{0: string, 1: string}> $normalized
     */
    public static function responseStatus(array $normalized): ?int
    {
        foreach ($normalized as [$name, $value]) {
            if (\strtolower($name) === ':status') {
                if (!\ctype_digit($value)) {
                    return null;
                }

                return (int) $value;
            }
        }

        return 0;
    }

    /**
     * @param array<string|int, mixed> $headers
     * @return list<array{0: string, 1: string}>
     */
    public static function normalize(array $headers): array
    {
        $result = [];

        if (\array_is_list($headers)) {
            foreach ($headers as $item) {
                if (!\is_array($item) || !isset($item[0], $item[1]) || !\is_string($item[0]) || !\is_string($item[1])) {
                    throw new Http3Exception('Invalid HTTP/2 header pair');
                }

                $result[] = [$item[0], $item[1]];
            }

            return $result;
        }

        foreach ($headers as $name => $value) {
            if (!\is_string($name)) {
                throw new Http3Exception('HTTP/2 header name must be a string');
            }

            if (\is_array($value)) {
                foreach ($value as $entry) {
                    if (!\is_string($entry)) {
                        throw new Http3Exception('HTTP/2 header value must be a string');
                    }

                    $result[] = [$name, $entry];
                }

                continue;
            }

            if (!\is_string($value)) {
                throw new Http3Exception('HTTP/2 header value must be a string');
            }

            $result[] = [$name, $value];
        }

        return $result;
    }
}
