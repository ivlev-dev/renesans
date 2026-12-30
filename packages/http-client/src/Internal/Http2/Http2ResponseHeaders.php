<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Renesans\Http\Client\Internal\HeaderValidator;
use Renesans\Http\Client\Internal\ProtocolException;

final class Http2ResponseHeaders
{
    private const string NAME_CHARS = "abcdefghijklmnopqrstuvwxyz0123456789!#\$%&'*+-.^_`|~";

    private const array FORBIDDEN_HEADERS = [
        'connection' => true,
        'keep-alive' => true,
        'proxy-connection' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
        'te' => true,
    ];

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array{status: int, headers: array<string, list<string>>, contentLength: ?int}
     */
    public static function parse(array $headers): array
    {
        $status = null;
        $regular = [];
        $pseudoSeen = false;
        $regularSeen = false;
        $contentLength = null;

        foreach ($headers as $header) {
            $name = $header[0];
            $value = $header[1];

            if ($name === '') {
                throw new ProtocolException('Empty HTTP/2 header name');
            }

            if ($name[0] === ':') {
                if ($regularSeen) {
                    throw new ProtocolException('HTTP/2 pseudo-header after regular header');
                }

                if ($name !== ':status') {
                    throw new ProtocolException('Unexpected HTTP/2 pseudo-header: ' . $name);
                }

                if ($status !== null) {
                    throw new ProtocolException('Duplicate HTTP/2 :status pseudo-header');
                }

                if (
                    strlen($value) !== 3
                    || $value[0] < '1'
                    || $value[0] > '9'
                    || !ctype_digit($value)
                ) {
                    throw new ProtocolException('Invalid HTTP/2 :status value');
                }

                $status = (int) $value;

                if ($status < 100 || $status > 599) {
                    throw new ProtocolException('Invalid HTTP/2 status code');
                }

                $pseudoSeen = true;

                continue;
            }

            $regularSeen = true;

            if (strspn($name, self::NAME_CHARS) !== strlen($name)) {
                throw new ProtocolException('Invalid HTTP/2 header name: ' . $name);
            }

            if (isset(self::FORBIDDEN_HEADERS[$name])) {
                throw new ProtocolException('Connection-specific HTTP/2 header is not allowed: ' . $name);
            }

            if (!HeaderValidator::isValidValue($value)) {
                throw new ProtocolException('Invalid HTTP/2 header value for: ' . $name);
            }

            $regular[$name][] = $value;

            if ($name === 'content-length') {
                if ($contentLength === null) {
                    $contentLength = $value;
                } elseif (is_string($contentLength)) {
                    $contentLength = [$contentLength, $value];
                } else {
                    $contentLength[] = $value;
                }
            }
        }

        if (!$pseudoSeen) {
            throw new ProtocolException('Missing HTTP/2 :status pseudo-header');
        }

        if ($contentLength !== null) {
            $contentLength = is_string($contentLength)
                ? self::parseContentLengthValue($contentLength)
                : self::parseContentLength($contentLength);
        }

        return [
            'status' => $status,
            'headers' => $regular,
            'contentLength' => $contentLength,
        ];
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array<string, list<string>>
     */
    public static function parseTrailers(array $headers): array
    {
        $result = [];

        foreach ($headers as $header) {
            $name = $header[0];
            $value = $header[1];

            if ($name === '' || $name[0] === ':') {
                throw new ProtocolException('HTTP/2 trailers must not contain pseudo-headers');
            }

            self::validateRegular($name, $value);

            if (!isset($result[$name])) {
                $result[$name] = [];
            }

            $result[$name][] = $value;
        }

        return $result;
    }

    private static function validateRegular(string $name, string $value): void
    {
        if ($name === '' || strspn($name, self::NAME_CHARS) !== strlen($name)) {
            throw new ProtocolException('Invalid HTTP/2 header name: ' . $name);
        }

        if (isset(self::FORBIDDEN_HEADERS[$name])) {
            throw new ProtocolException('Connection-specific HTTP/2 header is not allowed: ' . $name);
        }

        if (!HeaderValidator::isValidValue($value)) {
            throw new ProtocolException('Invalid HTTP/2 header value for: ' . $name);
        }
    }

    private static function parseContentLengthValue(string $value): int
    {
        $trimmed = trim($value);

        if ($trimmed === '' || !ctype_digit($trimmed)) {
            throw new ProtocolException('Invalid HTTP/2 Content-Length header');
        }

        if (strlen($trimmed) > 15) {
            throw new ProtocolException('Response body size limit exceeded');
        }

        return (int) $trimmed;
    }

    /**
     * @param list<string> $values
     */
    private static function parseContentLength(array $values): int
    {
        $unique = null;

        foreach ($values as $value) {
            $trimmed = trim($value);

            if ($trimmed === '' || !ctype_digit($trimmed)) {
                throw new ProtocolException('Invalid HTTP/2 Content-Length header');
            }

            if (strlen($trimmed) > 15) {
                throw new ProtocolException('Response body size limit exceeded');
            }

            if ($unique !== null && $unique !== $trimmed) {
                throw new ProtocolException('Conflicting HTTP/2 Content-Length headers');
            }

            $unique = $trimmed;
        }

        return $unique === null ? 0 : (int) $unique;
    }
}
