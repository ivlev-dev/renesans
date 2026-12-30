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
        ?int $maxFieldBytes = null,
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

        $request = self::skeleton($head, $connection, $requestTime, $remote, $local, $body);
        $rawFormBody = null;
        $multipartContentType = '';
        $multipartBody = false;
        $contentTypes = $head->getHeaderValues('content-type');

        if ($contentTypes !== []) {
            $contentType = $contentTypes[0];
            $mediaType = \strtolower(\trim(\explode(';', $contentType, 2)[0]));

            if ($mediaType === 'application/x-www-form-urlencoded') {
                $rawFormBody = self::readBody($body, $contentLength);
                $request = $request->withBody(new Stream($rawFormBody));
            } elseif ($mediaType === 'multipart/form-data') {
                $multipartContentType = $contentType;
                $multipartBody = true;
                $request = $request->withBody(self::spoolBody($body, $contentLength));
            }
        }

        if ($rawFormBody !== null && $rawFormBody !== '') {
            $parsed = [];
            \parse_str($rawFormBody, $parsed);
            $request = $request->withParsedBody($parsed);
        }

        if ($multipartBody && $multipartContentType !== '') {
            $maxFileBytes = $maxBodyBytes !== null && $maxBodyBytes > 0 ? $maxBodyBytes : null;

            try {
                $result = (new MultipartParser(maxFileBytes: $maxFileBytes, maxFieldBytes: $maxFieldBytes))
                    ->parseFromStream($multipartContentType, $request->getBody());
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

    /**
     * @param array{string, int}|null $remote
     * @param array{string, int}|null $local
     */
    public static function skeleton(
        RequestHead $head,
        Connection $connection,
        float $requestTime,
        ?array $remote = null,
        ?array $local = null,
        ?StreamInterface $body = null,
    ): ServerRequestInterface {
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

        $request = ServerRequest::fromTrustedParts(
            $head->method,
            $uri,
            $headers,
            $body ?? new Stream(''),
            '2.0',
            $serverParams,
        );

        if (isset($headers['cookie'])) {
            $cookies = self::parseCookies($headers);

            if ($cookies !== []) {
                $request = $request->withCookieParams($cookies);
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

    private static function spoolBody(StreamInterface $body, ?int $contentLength): StreamInterface
    {
        $resource = \fopen('php://temp/maxmemory:1048576', 'w+b');

        if ($resource === false) {
            throw new HttpException(500, 'Unable to buffer request body');
        }

        $total = 0;

        while (!$body->eof()) {
            $chunk = $body->read(65536);

            if ($chunk === '') {
                break;
            }

            $offset = 0;
            $length = \strlen($chunk);

            while ($offset < $length) {
                $written = \fwrite($resource, $offset === 0 ? $chunk : \substr($chunk, $offset));

                if ($written === false || $written === 0) {
                    \fclose($resource);
                    throw new HttpException(500, 'Unable to buffer request body');
                }

                $offset += $written;
            }

            $total += $length;
        }

        if ($contentLength !== null && $total !== $contentLength) {
            \fclose($resource);
            throw new HttpException(400, 'Content-Length mismatch');
        }

        \rewind($resource);

        return new Stream($resource);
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
