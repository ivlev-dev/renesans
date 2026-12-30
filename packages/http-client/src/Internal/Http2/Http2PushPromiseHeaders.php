<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Renesans\Http\Client\Internal\HeaderValidator;
use Renesans\Http\Client\Internal\ProtocolException;

final class Http2PushPromiseHeaders
{
    private const string NAME_PATTERN = '/^[a-z0-9!#$%&\'*+\-.^_`|~]+$/';

    private const string AUTHORITY_PATTERN = '/^(?:\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._-]+)(?::([0-9]{1,5}))?$/D';

    private const array ALLOWED_METHODS = [
        'GET' => true,
        'HEAD' => true,
    ];

    private const array FORBIDDEN_HEADERS = [
        'connection' => true,
        'keep-alive' => true,
        'proxy-connection' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
    ];

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array{
     *     method: string,
     *     scheme: string,
     *     authority: string,
     *     path: string,
     *     headers: array<string, list<string>>,
     * }
     */
    public static function parse(array $headers): array
    {
        $pseudo = [];
        $regular = [];
        $pseudoSeen = false;
        $regularSeen = false;

        foreach ($headers as $header) {
            $name = $header[0];
            $value = $header[1];

            if ($name === '') {
                throw new ProtocolException('Empty HTTP/2 pushed request header name');
            }

            if ($name[0] === ':') {
                if ($regularSeen) {
                    throw new ProtocolException('HTTP/2 pseudo-header after regular header in PUSH_PROMISE');
                }

                if (!in_array($name, [':method', ':scheme', ':authority', ':path'], true)) {
                    throw new ProtocolException('Unexpected HTTP/2 pseudo-header in PUSH_PROMISE: ' . $name);
                }

                if (isset($pseudo[$name])) {
                    throw new ProtocolException('Duplicate HTTP/2 pseudo-header in PUSH_PROMISE: ' . $name);
                }

                $pseudo[$name] = $value;
                $pseudoSeen = true;

                continue;
            }

            $regularSeen = true;
            self::validateRegular($name, $value);

            if (!isset($regular[$name])) {
                $regular[$name] = [];
            }

            $regular[$name][] = $value;
        }

        if (!$pseudoSeen) {
            throw new ProtocolException('Missing HTTP/2 pseudo-headers in PUSH_PROMISE');
        }

        foreach ([':method', ':scheme', ':authority', ':path'] as $required) {
            if (!isset($pseudo[$required]) || $pseudo[$required] === '') {
                throw new ProtocolException('Missing HTTP/2 pseudo-header in PUSH_PROMISE: ' . $required);
            }
        }

        $method = $pseudo[':method'];
        $scheme = $pseudo[':scheme'];
        $authority = $pseudo[':authority'];
        $path = $pseudo[':path'];

        if (!isset(self::ALLOWED_METHODS[$method])) {
            throw new ProtocolException('Invalid HTTP/2 pushed request method: ' . $method);
        }

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new ProtocolException('Invalid HTTP/2 pushed request scheme: ' . $scheme);
        }

        self::validateAuthority($authority);
        self::validatePath($path);

        return [
            'method' => $method,
            'scheme' => $scheme,
            'authority' => $authority,
            'path' => $path,
            'headers' => $regular,
        ];
    }

    private static function validateRegular(string $name, string $value): void
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new ProtocolException('Invalid HTTP/2 pushed request header name: ' . $name);
        }

        if (isset(self::FORBIDDEN_HEADERS[$name])) {
            throw new ProtocolException('Connection-specific HTTP/2 header is not allowed: ' . $name);
        }

        if ($name === 'te' && strtolower(trim($value)) !== 'trailers') {
            throw new ProtocolException('Connection-specific HTTP/2 header is not allowed: te');
        }

        if (!HeaderValidator::isValidValue($value)) {
            throw new ProtocolException('Invalid HTTP/2 pushed request header value for: ' . $name);
        }
    }

    private static function validateAuthority(string $authority): void
    {
        if (strcspn($authority, " \t\r\n") !== strlen($authority) || !HeaderValidator::isValidValue($authority)) {
            throw new ProtocolException('Invalid HTTP/2 :authority value');
        }

        if (preg_match(self::AUTHORITY_PATTERN, $authority, $matches) !== 1) {
            throw new ProtocolException('Invalid HTTP/2 :authority value');
        }

        if (!isset($matches[1])) {
            return;
        }

        $port = (int) $matches[1];

        if ($port < 1 || $port > 65535) {
            throw new ProtocolException('Invalid HTTP/2 :authority port');
        }
    }

    private static function validatePath(string $path): void
    {
        if ($path === '' || $path[0] !== '/') {
            throw new ProtocolException('Invalid HTTP/2 :path value');
        }

        if (!HeaderValidator::isValidRequestTarget($path) || str_contains($path, '#')) {
            throw new ProtocolException('Invalid HTTP/2 :path value');
        }
    }
}
