<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Psr\Http\Message\RequestInterface;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;

final class RequestSerializer
{
    private const array BODY_METHODS = ['POST' => true, 'PUT' => true, 'PATCH' => true];

    public static function readBody(RequestInterface $request): string
    {
        $body = $request->getBody();

        if (!$body->isReadable()) {
            throw new RequestException('Request body stream is not readable', $request);
        }

        try {
            return $body->getContents();
        } catch (\Throwable $error) {
            throw new RequestException('Failed to read request body: ' . $error->getMessage(), $request, $error);
        }
    }

    public static function serialize(RequestInterface $request, HttpClientOptions $options, string $body): string
    {
        return self::build($request, $options, $body)->data;
    }

    public static function build(RequestInterface $request, HttpClientOptions $options, string $body): SerializedRequest
    {
        $serialized = self::buildHead($request, $options, strlen($body), false);

        return new SerializedRequest($serialized->data . $body, $serialized->closeRequested);
    }

    /**
     * @param list<string> $suppressedHeaders
     */
    public static function buildHead(
        RequestInterface $request,
        HttpClientOptions $options,
        ?int $contentLength,
        bool $chunked,
        ?string $connectionHeader = null,
        ?string $upgradeHeader = null,
        ?string $http2Settings = null,
        ?Origin $origin = null,
        array $suppressedHeaders = [],
    ): SerializedRequest {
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
        $hostHeader = $origin->getHostHeader();
        self::validateHeaderValue($hostHeader, 'Host', $request);

        $suppressed = [];

        foreach ($suppressedHeaders as $suppressedName) {
            $suppressed[\strtolower($suppressedName)] = true;
        }

        if ($suppressedHeaders === []) {
            $merged = $options->getNormalizedDefaultHeaderMap();
        } else {
            $merged = [];

            foreach ($options->getNormalizedDefaultHeaderMap() as $lower => $header) {
                if (!isset($suppressed[$lower])) {
                    $merged[$lower] = $header;
                }
            }
        }

        if ($request instanceof Request && $request::class === Request::class) {
            foreach ($request->getHeaderMap() as $lower => $header) {
                if (
                    $lower === 'host'
                    || $lower === 'content-length'
                    || $lower === 'transfer-encoding'
                    || isset($suppressed[$lower])
                ) {
                    continue;
                }

                $merged[$lower] = $header;
            }
        } else {
            foreach ($request->getHeaders() as $name => $values) {
                self::validateHeaderName($name, $request);

                foreach ($values as $value) {
                    self::validateHeaderValue($value, $name, $request);
                }

                $lower = \strtolower($name);

                if (
                    $lower === 'host'
                    || $lower === 'content-length'
                    || $lower === 'transfer-encoding'
                    || isset($suppressed[$lower])
                ) {
                    continue;
                }

                $merged[$lower] = ['name' => $name, 'values' => $values];
            }
        }

        if ($connectionHeader !== null) {
            $merged['connection'] = ['name' => 'Connection', 'values' => [$connectionHeader]];
        }

        if ($upgradeHeader !== null) {
            $merged['upgrade'] = ['name' => 'Upgrade', 'values' => [$upgradeHeader]];
        }

        if ($http2Settings !== null) {
            $merged['http2-settings'] = ['name' => 'HTTP2-Settings', 'values' => [$http2Settings]];
        }

        $closeRequested = !$options->keepAlive;

        if ($connectionHeader !== null) {
            $closeRequested = !$options->keepAlive;
        } elseif (!$options->keepAlive) {
            $merged['connection'] = ['name' => 'Connection', 'values' => ['close']];
        } elseif (isset($merged['connection'])) {
            if (self::hasConnectionToken($merged['connection']['values'], 'close')) {
                $closeRequested = true;
            }
        } else {
            $merged['connection'] = ['name' => 'Connection', 'values' => ['keep-alive']];
        }

        if ($options->userAgent !== null && !isset($merged['user-agent'])) {
            $merged['user-agent'] = ['name' => 'User-Agent', 'values' => [$options->userAgent]];
        }

        $acceptEncoding = AcceptEncoding::resolve($options);

        if ($acceptEncoding !== null && !isset($merged['accept-encoding'])) {
            $merged['accept-encoding'] = ['name' => 'Accept-Encoding', 'values' => [$acceptEncoding]];
        }

        unset($merged['host'], $merged['content-length'], $merged['transfer-encoding']);

        $head = $method . ' ' . $target . " HTTP/1.1\r\n";
        $head .= 'Host: ' . $hostHeader . "\r\n";

        foreach ($merged as $header) {
            foreach ($header['values'] as $value) {
                $head .= $header['name'] . ': ' . $value . "\r\n";
            }
        }

        if ($chunked) {
            $head .= "Transfer-Encoding: chunked\r\n";
        } elseif ($contentLength !== null && ($contentLength > 0 || isset(self::BODY_METHODS[strtoupper($method)]))) {
            $head .= 'Content-Length: ' . $contentLength . "\r\n";
        }

        $head .= "\r\n";

        return new SerializedRequest($head, $closeRequested);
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

    /**
     * @param array<array-key, string> $values
     */
    private static function hasConnectionToken(array $values, string $token): bool
    {
        foreach ($values as $value) {
            foreach (explode(',', $value) as $part) {
                if (strtolower(trim($part)) === $token) {
                    return true;
                }
            }
        }

        return false;
    }
}
