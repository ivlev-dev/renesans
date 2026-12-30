<?php

declare(strict_types=1);

namespace Renesans\Http2\Server;

use Renesans\Http2\Connection\HeaderValidator;
use Renesans\Http2\Exception\HeaderException;

final class RequestHeaderValidator
{
    /**
     * @param list<array<int, mixed>> $headers
     */
    public static function validate(array $headers): RequestHead
    {
        $collected = self::collectHeaders($headers);
        $method = $collected['method'];
        $scheme = $collected['scheme'];
        $path = $collected['path'];
        $protocol = $collected['protocol'];

        if ($method === null || $method === '') {
            throw new HeaderException('Missing :method pseudo-header');
        }

        if (!HeaderValidator::isValidMethod($method)) {
            throw new HeaderException('Invalid :method pseudo-header');
        }

        if ($method === 'CONNECT') {
            if ($protocol === null) {
                if ($scheme !== null || $path !== null) {
                    throw new HeaderException('CONNECT request must not include :scheme or :path without :protocol');
                }

                $authority = self::resolveAuthority($collected['authority'], $collected['hostValues'], null);

                return new RequestHead(
                    'CONNECT',
                    '',
                    $authority,
                    '',
                    $collected['regular'],
                    $collected['normalizedContentLength'] === null ? null : (int) $collected['normalizedContentLength'],
                    true,
                );
            }

            if (!HeaderValidator::isValidProtocol($protocol)) {
                throw new HeaderException('Invalid :protocol pseudo-header');
            }

            if ($scheme !== 'http' && $scheme !== 'https') {
                throw new HeaderException('Invalid :scheme pseudo-header');
            }

            if ($path === null || $path === '' || !HeaderValidator::isValidPath($path, $method)) {
                throw new HeaderException('Invalid :path pseudo-header');
            }

            $authority = self::resolveAuthority($collected['authority'], $collected['hostValues'], $scheme);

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

        if ($protocol !== null) {
            throw new HeaderException('Unexpected :protocol pseudo-header');
        }

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new HeaderException('Invalid :scheme pseudo-header');
        }

        if ($path === null || $path === '') {
            throw new HeaderException('Missing :path pseudo-header');
        }

        if (!HeaderValidator::isValidPath($path, $method)) {
            throw new HeaderException('Invalid :path pseudo-header');
        }

        $authority = self::resolveAuthority($collected['authority'], $collected['hostValues'], $scheme);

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
     *     protocol: ?string,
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
        $protocol = null;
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
                } elseif ($name === ':protocol') {
                    if ($protocol !== null) {
                        throw new HeaderException('Duplicate pseudo-header: :protocol');
                    }
                    $protocol = $value;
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
            'protocol' => $protocol,
            'regular' => $regular,
            'normalizedContentLength' => $normalizedContentLength,
            'hostValues' => $hostValues,
        ];
    }

    /**
     * @param ?list<string> $hostValues
     */
    private static function resolveAuthority(?string $authority, ?array $hostValues, ?string $scheme): string
    {
        if ($authority !== null && !HeaderValidator::isValidAuthority($authority)) {
            throw new HeaderException('Invalid authority');
        }

        if ($hostValues !== null) {
            if (\count($hostValues) > 1) {
                throw new HeaderException('Duplicate host header');
            }

            $host = $hostValues[0];

            if (!HeaderValidator::isValidAuthority($host)) {
                throw new HeaderException('Invalid authority');
            }

            if (
                $authority !== null
                && HeaderValidator::normalizeAuthority($host, $scheme) !== HeaderValidator::normalizeAuthority($authority, $scheme)
            ) {
                throw new HeaderException('Conflicting :authority and host headers');
            }

            if ($authority === null) {
                $authority = $host;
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

        if ($digits === '') {
            return '0';
        }

        $length = \strlen($digits);

        if ($length > 19 || ($length === 19 && \strcmp($digits, (string) \PHP_INT_MAX) > 0)) {
            throw new HeaderException('Content-length header overflows integer range');
        }

        return $digits;
    }
}
