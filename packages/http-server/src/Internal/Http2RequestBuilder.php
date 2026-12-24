<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\Uri;
use Renesans\Http\Multipart\MultipartParser;
use Renesans\Http2\Exception\HeaderException;
use Renesans\Http2\Server\RequestHead;
use Renesans\Server\Connection;

final class Http2RequestBuilder
{
    /**
     * @param array{string, int}|null $remote
     * @param array{string, int}|null $local
     */
    public static function build(
        RequestHead $head,
        StreamInterface $body,
        Connection $connection,
        float $requestTime,
        ?array $remote = null,
        ?array $local = null,
        ?int $maxBodyBytes = null,
    ): ServerRequestInterface {
        if (
            $connection->isTls()
            ? $head->scheme !== 'https'
            : $head->scheme !== 'http'
        ) {
            throw new HeaderException('Request :scheme does not match connection TLS state');
        }

        $contentLength = Http2RequestValidator::validate($head);

        if ($maxBodyBytes !== null && $contentLength !== null && $contentLength > $maxBodyBytes) {
            throw new HttpException(413, 'Content-Length exceeds max body bytes');
        }

        $bodySize = $body->getSize();

        if ($contentLength !== null && $bodySize !== null && $bodySize !== $contentLength) {
            throw new HttpException(400, 'Content-Length mismatch');
        }

        $headers = [];

        foreach ($head->headers as [$name, $value]) {
            if (isset($headers[$name])) {
                $headers[$name]['values'][] = $value;
            } else {
                $headers[$name] = ['name' => $name, 'values' => [$value]];
            }
        }

        if (!isset($headers['host'])) {
            $headers['host'] = ['name' => 'host', 'values' => [$head->authority]];
        }

        if ($head->path === '*') {
            $uri = new Uri($head->scheme . '://' . $head->authority);
            $uri = $uri->withPath('*');
            $requestUri = '*';
        } else {
            $questionMark = \strpos($head->path, '?');

            if ($questionMark === false) {
                $path = $head->path;
                $queryPart = '';
            } else {
                $path = \substr($head->path, 0, $questionMark);
                $queryPart = \substr($head->path, $questionMark + 1);
            }

            $uri = Uri::fromTrustedHttpRequest($head->authority, $path, $queryPart);

            if ($head->scheme !== 'http') {
                $uri = $uri->withScheme($head->scheme);
            }

            $requestUri = $head->path;
        }

        [$remoteAddress, $remotePort] = $remote ?? self::splitAddress($connection->getRemoteAddress());
        [$localAddress, $localPort] = $local ?? self::splitAddress($connection->getLocalAddress());

        $serverParams = [
            'REMOTE_ADDR' => $remoteAddress,
            'REMOTE_PORT' => $remotePort,
            'REQUEST_URI' => $requestUri,
            'REQUEST_TIME_FLOAT' => $requestTime,
            'REQUEST_METHOD' => $head->method,
            'SERVER_PROTOCOL' => 'HTTP/2.0',
            'SERVER_ADDR' => $localAddress,
            'SERVER_PORT' => $localPort,
        ];

        $rawFormBody = null;
        $rawMultipartBody = null;
        $multipartContentType = '';

        if (isset($headers['content-type'])) {
            $contentType = $headers['content-type']['values'][0];
            $mediaType = \strtolower(\trim(\explode(';', $contentType, 2)[0]));

            if ($mediaType === 'application/x-www-form-urlencoded') {
                $rawFormBody = self::readBody($body, $contentLength);
                $body = new Stream($rawFormBody);
            } elseif ($mediaType === 'multipart/form-data') {
                $rawMultipartBody = self::readBody($body, $contentLength);
                $multipartContentType = $contentType;
                $body = new Stream($rawMultipartBody);
            }
        }

        $request = ServerRequest::fromTrustedParts(
            $head->method,
            $uri,
            $headers,
            $body,
            '2.0',
            $serverParams,
        );

        if (isset($headers['cookie'])) {
            $cookies = self::parseCookies($headers);

            if ($cookies !== []) {
                $request = $request->withCookieParams($cookies);
            }
        }

        if ($rawFormBody !== null && $rawFormBody !== '') {
            $parsed = [];
            \parse_str($rawFormBody, $parsed);
            $request = $request->withParsedBody($parsed);
        }

        if ($rawMultipartBody !== null && $multipartContentType !== '') {
            $maxFileBytes = $maxBodyBytes !== null && $maxBodyBytes > 0 ? $maxBodyBytes : null;

            try {
                $result = (new MultipartParser(maxFileBytes: $maxFileBytes))->parse($multipartContentType, $rawMultipartBody);
            } catch (\Renesans\Http\Exception\HttpException $error) {
                throw new HttpException($error->getStatusCode(), $error->getMessage());
            }

            $request = $request->withParsedBody($result->getFields());
            $files = $result->getFiles();

            if ($files !== []) {
                $request = $request->withUploadedFiles($files);
            }
        }

        return $request;
    }

    private static function readBody(StreamInterface $body, ?int $contentLength): string
    {
        $rawBody = $body->getContents();

        if ($contentLength !== null && \strlen($rawBody) !== $contentLength) {
            throw new HttpException(400, 'Content-Length mismatch');
        }

        return $rawBody;
    }

    /**
     * @param array<string, array{name: string, values: list<string>}> $headers
     * @return array<string, string>
     */
    private static function parseCookies(array $headers): array
    {
        $cookies = [];

        foreach ($headers['cookie']['values'] ?? [] as $line) {
            foreach (\explode(';', $line) as $pair) {
                $pair = \trim($pair);

                if ($pair === '') {
                    continue;
                }

                $equals = \strpos($pair, '=');

                if ($equals === false) {
                    $name = \trim($pair);
                    $value = '';
                } else {
                    $name = \trim(\substr($pair, 0, $equals));
                    $value = \trim(\substr($pair, $equals + 1));
                }

                if ($name === '') {
                    continue;
                }

                $decodedName = \rawurldecode($name);
                $cookies[$decodedName] = \rawurldecode($value);
            }
        }

        return $cookies;
    }

    /**
     * @return array{string, int}
     */
    public static function splitAddress(string $address): array
    {
        if ($address === '') {
            return ['', 0];
        }

        if (\str_starts_with($address, '[')) {
            $closing = \strrpos($address, ']');

            if ($closing === false) {
                return [$address, 0];
            }

            $host = \substr($address, 1, $closing - 1);
            $rest = \substr($address, $closing + 1);
            $port = \str_starts_with($rest, ':') ? (int) \substr($rest, 1) : 0;

            return [$host, $port];
        }

        $separator = \strrpos($address, ':');

        if ($separator === false) {
            return [$address, 0];
        }

        return [
            \substr($address, 0, $separator),
            (int) \substr($address, $separator + 1),
        ];
    }
}
