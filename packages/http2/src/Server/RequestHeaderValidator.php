<?php

declare(strict_types=1);

namespace Renesans\Http2\Server;

use Renesans\Http2\Connection\HeaderValidator;
use Renesans\Http2\Exception\HeaderException;

final class RequestHeaderValidator
{
    private const string METHOD_CHARS = "!#$%&'*+-.^_`|~0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ";

    private const string HOST_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_~!$&'()*+,;=.%-";

    private const string PATH_FORBIDDEN = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x20\x7F#";

    private const string AUTHORITY_FORBIDDEN = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x20\x7F/@";

    /**
     * @param list<array<int, mixed>> $headers
     */
    public static function validate(array $headers): RequestHead
    {
        $collected = self::collectHeaders($headers);
        $method = $collected['method'];
        $scheme = $collected['scheme'];
        $path = $collected['path'];

        if ($method === null || $method === '') {
            throw new HeaderException('Missing :method pseudo-header');
        }

        if ($method !== 'GET' && $method !== 'POST' && $method !== 'HEAD' && \strspn($method, self::METHOD_CHARS) !== \strlen($method)) {
            throw new HeaderException('Invalid :method pseudo-header');
        }

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new HeaderException('Invalid :scheme pseudo-header');
        }

        if ($path === null || $path === '') {
            throw new HeaderException('Missing :path pseudo-header');
        }

        if ($path === '*') {
            if (\strtoupper($method) !== 'OPTIONS') {
                throw new HeaderException('Asterisk path is only allowed for OPTIONS');
            }
        } elseif ($path !== '/') {
            if (\strcspn($path, self::PATH_FORBIDDEN) !== \strlen($path) || $path[0] !== '/') {
                throw new HeaderException('Invalid :path pseudo-header');
            }
        }

        $authority = self::resolveAuthority($collected['authority'], $collected['hostValues']);

        return new RequestHead(
            $method,
            $scheme,
            $authority,
            $path,
            $collected['regular'],
            $collected['normalizedContentLength'] === null ? null : (int) $collected['normalizedContentLength'],
            true,
        );
    }

    /**
     * @param list<array<int, mixed>> $headers
     * @return array{
     *     method: ?string,
     *     scheme: ?string,
     *     authority: ?string,
     *     path: ?string,
     *     regular: list<array{0: string, 1: string}>,
     *     normalizedContentLength: ?string,
     *     hostValues: ?list<string>
     * }
     */
    private static function collectHeaders(array $headers): array
    {
        $method = null;
        $scheme = null;
        $authority = null;
        $path = null;
        $regular = [];
        $seenRegular = false;
        $normalizedContentLength = null;
        $hostValues = null;

        foreach ($headers as $header) {
            if (!isset($header[0], $header[1]) || !\is_string($header[0]) || !\is_string($header[1])) {
                throw new HeaderException('Malformed header entry');
            }

            $name = $header[0];
            $value = $header[1];

            if ($name === '') {
                throw new HeaderException('Empty header name');
            }

            if (!HeaderValidator::isValidValue($value)) {
                throw new HeaderException('Invalid header value');
            }

            if ($name[0] === ':') {
                if ($seenRegular) {
                    throw new HeaderException('Pseudo-header after regular header');
                }

                if ($name === ':method') {
                    if ($method !== null) {
                        throw new HeaderException('Duplicate pseudo-header: :method');
                    }
                    $method = $value;
                } elseif ($name === ':scheme') {
                    if ($scheme !== null) {
                        throw new HeaderException('Duplicate pseudo-header: :scheme');
                    }
                    $scheme = $value;
                } elseif ($name === ':authority') {
                    if ($authority !== null) {
                        throw new HeaderException('Duplicate pseudo-header: :authority');
                    }
                    $authority = $value;
                } elseif ($name === ':path') {
                    if ($path !== null) {
                        throw new HeaderException('Duplicate pseudo-header: :path');
                    }
                    $path = $value;
                } else {
                    throw new HeaderException('Unknown pseudo-header: ' . $name);
                }
                continue;
            }

            $seenRegular = true;

            if (!HeaderValidator::isValidName($name)) {
                throw new HeaderException('Invalid header name: ' . $name);
            }

            if (HeaderValidator::isForbiddenConnectionHeader($name)) {
                throw new HeaderException('Connection-specific header is forbidden: ' . $name);
            }

            if ($name === 'te' && !HeaderValidator::isValidTeValue($value)) {
                throw new HeaderException('TE header may only contain trailers');
            }

            if ($name === 'host') {
                $hostValues ??= [];
                $hostValues[] = $value;
            } elseif ($name === 'content-length') {
                $normalized = self::validateContentLength($value);

                if ($normalizedContentLength !== null && $normalizedContentLength !== $normalized) {
                    throw new HeaderException('Conflicting content-length headers');
                }

                $normalizedContentLength = $normalized;
            }

            $regular[] = [$name, $value];
        }

        return [
            'method' => $method,
            'scheme' => $scheme,
            'authority' => $authority,
            'path' => $path,
            'regular' => $regular,
            'normalizedContentLength' => $normalizedContentLength,
            'hostValues' => $hostValues,
        ];
    }

    /**
     * @param ?list<string> $hostValues
     */
    private static function resolveAuthority(?string $authority, ?array $hostValues): string
    {
        if ($authority !== null) {
            self::validateAuthority($authority);
        }

        if ($hostValues !== null) {
            foreach ($hostValues as $host) {
                self::validateAuthority($host);

                if ($authority !== null && \strcasecmp($host, $authority) !== 0) {
                    throw new HeaderException('Conflicting :authority and host headers');
                }
            }

            if ($authority === null) {
                $authority = $hostValues[0];
            }
        }

        if ($authority === null || $authority === '') {
            throw new HeaderException('Missing :authority pseudo-header');
        }

        return $authority;
    }

    private static function validateContentLength(string $value): string
    {
        if ($value === '' || !\ctype_digit($value)) {
            throw new HeaderException('Invalid content-length header');
        }

        $digits = \ltrim($value, '0');

        return $digits === '' ? '0' : $digits;
    }

    private static function validateAuthority(string $authority): void
    {
        if ($authority === '' || \strcspn($authority, self::AUTHORITY_FORBIDDEN) !== \strlen($authority)) {
            throw new HeaderException('Invalid authority');
        }

        if ($authority[0] === '[') {
            $closing = \strpos($authority, ']');

            if ($closing === false) {
                throw new HeaderException('Invalid authority');
            }

            $host = \substr($authority, 1, $closing - 1);

            if ($host === '' || \strspn($host, '0123456789ABCDEFabcdef:.') !== \strlen($host)) {
                throw new HeaderException('Invalid authority');
            }

            $rest = \substr($authority, $closing + 1);

            if ($rest === '') {
                return;
            }

            if ($rest[0] !== ':') {
                throw new HeaderException('Invalid authority');
            }

            self::validatePort(\substr($rest, 1));

            return;
        }

        $colon = \strpos($authority, ':');

        if ($colon === false) {
            if (\strspn($authority, self::HOST_CHARS) !== \strlen($authority)) {
                throw new HeaderException('Invalid authority');
            }

            return;
        }

        if (\strpos($authority, ':', $colon + 1) !== false) {
            throw new HeaderException('Invalid authority');
        }

        $host = \substr($authority, 0, $colon);

        if ($host === '' || \strspn($host, self::HOST_CHARS) !== \strlen($host)) {
            throw new HeaderException('Invalid authority');
        }

        self::validatePort(\substr($authority, $colon + 1));
    }

    private static function validatePort(string $port): void
    {
        $length = \strlen($port);

        if ($length === 0 || $length > 5 || \strspn($port, '0123456789') !== $length) {
            throw new HeaderException('Invalid authority port');
        }

        $number = (int) $port;

        if ($number < 1 || $number > 65535) {
            throw new HeaderException('Invalid authority port');
        }
    }
}
