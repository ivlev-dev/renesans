<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Psr\Http\Message\RequestInterface;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\AcceptEncoding;
use Renesans\Http\Client\Internal\HeaderValidator;
use Renesans\Http\Client\Internal\Origin;
use Renesans\Http\Message\Request;

final class Http2RequestSerializer
{
    private const array BODY_METHODS = ['POST' => true, 'PUT' => true, 'PATCH' => true];

    private const array FORBIDDEN_HEADERS = [
        'connection' => true,
        'keep-alive' => true,
        'proxy-connection' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
    ];

    /**
     * @param list<string> $suppressedHeaders
     * @return list<array{0: string, 1: string}>
     */
    public static function build(
        RequestInterface $request,
        HttpClientOptions $options,
        ?int $contentLength,
        ?Origin $origin = null,
        array $suppressedHeaders = [],
    ): array {
        $method = $request->getMethod();

        if (!HeaderValidator::isToken($method)) {
            throw new RequestException('Invalid HTTP method', $request);
        }

        $target = $request->getRequestTarget();

        if ($target === '') {
            $target = '/';
        }

        if (!HeaderValidator::isValidRequestTarget($target)) {
            throw new RequestException('Invalid request target', $request);
        }

        $uri = $request->getUri();

        if ($uri->getHost() === '') {
            throw new RequestException('Request URI must include a host', $request);
        }

        $origin ??= Origin::fromUri($uri);
        self::validateHeaderValue($origin->getHostHeader(), 'Host', $request);

        $suppressed = [];

        foreach ($suppressedHeaders as $suppressedName) {
            $suppressed[\strtolower($suppressedName)] = true;
        }

        $merged = [];

        foreach ($options->getNormalizedDefaultHeaderMap() as $lower => $header) {
            if (isset($suppressed[$lower])) {
                continue;
            }

            self::validateConnectionHeader($lower, $header['values'], $request);
            $merged[$lower] = ['name' => $lower, 'values' => $header['values']];
        }

        if ($request instanceof Request && $request::class === Request::class) {
            foreach ($request->getHeaderMap() as $lower => $header) {
                if ($lower === 'host' || $lower === 'content-length' || isset($suppressed[$lower])) {
                    continue;
                }

                $values = $header['values'];
                self::validateConnectionHeader($lower, $values, $request);
                $merged[$lower] = ['name' => $lower, 'values' => $values];
            }
        } else {
            foreach ($request->getHeaders() as $name => $values) {
                self::validateHeaderName($name, $request);

                foreach ($values as $value) {
                    self::validateHeaderValue($value, $name, $request);
                }

                $lower = \strtolower($name);

                if ($lower === 'host' || $lower === 'content-length' || isset($suppressed[$lower])) {
                    continue;
                }

                self::validateConnectionHeader($lower, $values, $request);
                $merged[$lower] = ['name' => $lower, 'values' => $values];
            }
        }

        unset($merged['host'], $merged['content-length']);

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

    /**
     * @param array<string> $values
     */
    private static function validateConnectionHeader(string $lower, array $values, RequestInterface $request): void
    {
        if (isset(self::FORBIDDEN_HEADERS[$lower])) {
            throw new RequestException('Connection-specific HTTP/2 header is not allowed: ' . $lower, $request);
        }

        if ($lower !== 'te') {
            return;
        }

        foreach ($values as $value) {
            if (strtolower(trim($value, " \t")) !== 'trailers') {
                throw new RequestException('HTTP/2 TE header is only allowed with trailers value', $request);
            }
        }
    }

    private static function validateHeaderName(mixed $name, RequestInterface $request): void
    {
        if (!is_string($name) || !HeaderValidator::isToken($name)) {
            throw new RequestException('Invalid header name', $request);
        }
    }

    private static function validateHeaderValue(string $value, string $name, RequestInterface $request): void
    {
        if (!HeaderValidator::isValidValue($value)) {
            throw new RequestException('Invalid header value for: ' . $name, $request);
        }
    }
}
