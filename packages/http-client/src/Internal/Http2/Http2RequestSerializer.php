<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Psr\Http\Message\RequestInterface;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\AcceptEncoding;
use Renesans\Http\Client\Internal\Origin;
use Renesans\Http\Message\Request;

final class Http2RequestSerializer
{
    private const string TOKEN_CHARS = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    private const array BODY_METHODS = ['POST' => true, 'PUT' => true, 'PATCH' => true];

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function build(
        RequestInterface $request,
        HttpClientOptions $options,
        ?int $contentLength,
        ?Origin $origin = null,
    ): array {
        $method = $request->getMethod();

        if ($method === '' || strspn($method, self::TOKEN_CHARS) !== strlen($method)) {
            throw new RequestException('Invalid HTTP method', $request);
        }

        $target = $request->getRequestTarget();

        if ($target === '') {
            $target = '/';
        }

        if (strcspn($target, " \t\r\n") !== strlen($target)) {
            throw new RequestException('Invalid request target', $request);
        }

        $uri = $request->getUri();

        if ($uri->getHost() === '') {
            throw new RequestException('Request URI must include a host', $request);
        }

        $origin ??= Origin::fromUri($uri);
        self::validateHeaderValue($origin->getHostHeader(), 'Host', $request);

        $merged = [];

        foreach ($options->getNormalizedDefaultHeaderMap() as $lower => $header) {
            $merged[$lower] = ['name' => $lower, 'values' => $header['values']];
        }

        if ($request instanceof Request && $request::class === Request::class) {
            foreach ($request->getHeaderMap() as $header) {
                $name = $header['name'];
                self::validateHeaderName($name, $request);
                $values = $header['values'];

                foreach ($values as $value) {
                    self::validateHeaderValue($value, $name, $request);
                }

                $lower = strtolower($name);

                if (self::isSkippedHeader($lower)) {
                    continue;
                }

                $merged[$lower] = ['name' => $lower, 'values' => $values];
            }
        } else {
            foreach ($request->getHeaders() as $name => $values) {
                self::validateHeaderName($name, $request);

                foreach ($values as $value) {
                    self::validateHeaderValue($value, $name, $request);
                }

                $lower = strtolower($name);

                if (self::isSkippedHeader($lower)) {
                    continue;
                }

                $merged[$lower] = ['name' => $lower, 'values' => $values];
            }
        }

        unset(
            $merged['host'],
            $merged['content-length'],
            $merged['connection'],
            $merged['keep-alive'],
            $merged['proxy-connection'],
            $merged['transfer-encoding'],
            $merged['upgrade'],
            $merged['te'],
        );

        if ($options->userAgent !== null && !isset($merged['user-agent'])) {
            $merged['user-agent'] = ['name' => 'user-agent', 'values' => [$options->userAgent]];
        }

        $acceptEncoding = AcceptEncoding::resolve($options);

        if ($acceptEncoding !== null && !isset($merged['accept-encoding'])) {
            $merged['accept-encoding'] = ['name' => 'accept-encoding', 'values' => [$acceptEncoding]];
        }

        if (
            $contentLength !== null
            && ($contentLength > 0 || isset(self::BODY_METHODS[strtoupper($method)]))
        ) {
            $merged['content-length'] = [
                'name' => 'content-length',
                'values' => [(string) $contentLength],
            ];
        }

        $headers = [
            [':method', $method],
            [':scheme', $origin->scheme],
            [':authority', $origin->getHostHeader()],
            [':path', $target],
        ];

        foreach ($merged as $header) {
            foreach ($header['values'] as $value) {
                $headers[] = [$header['name'], $value];
            }
        }

        return $headers;
    }

    private static function isSkippedHeader(string $lower): bool
    {
        return $lower === 'host'
            || $lower === 'content-length'
            || $lower === 'connection'
            || $lower === 'keep-alive'
            || $lower === 'proxy-connection'
            || $lower === 'transfer-encoding'
            || $lower === 'upgrade'
            || $lower === 'te';
    }

    private static function validateHeaderName(mixed $name, RequestInterface $request): void
    {
        if (!is_string($name) || $name === '' || strspn($name, self::TOKEN_CHARS) !== strlen($name)) {
            throw new RequestException('Invalid header name', $request);
        }
    }

    private static function validateHeaderValue(string $value, string $name, RequestInterface $request): void
    {
        if (strcspn($value, "\r\n") !== strlen($value)) {
            throw new RequestException('Invalid header value for: ' . $name, $request);
        }
    }
}
