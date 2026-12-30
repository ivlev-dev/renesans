<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\Uri;
use Renesans\Http\Multipart\MultipartParser;
use Renesans\Server\Connection;
use Renesans\Server\Exception\TimeoutException;

final class HttpRequestParser
{
    private const TOKEN_CHARS = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    private const HEADER_VALUE_FORBIDDEN = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    private const TARGET_FORBIDDEN = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x20\x7F#";

    private const HOST_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_~!$&'()*+,;=.%-";

    private readonly string $maxBodyBytes;

    public function __construct(
        private readonly HttpServerOptions $options,
    ) {
        $this->maxBodyBytes = (string) $this->options->maxBodyBytes;
    }

    /** @var array{string, int}|null */
    private ?array $remoteParts = null;

    /** @var array{string, int}|null */
    private ?array $localParts = null;

    public function parse(ConnectionReader $reader, Connection $connection): ?ServerRequestInterface
    {
        $requestTime = \microtime(true);

        if ($reader->bufferedLength() === 0) {
            try {
                if (!$reader->waitForData($this->options->keepAliveTimeout)) {
                    return null;
                }
            } catch (TimeoutException) {
                return null;
            }
        }

        $requestDeadline = self::deadlineAfter($this->options->requestBodyTimeout);
        $headerDeadline = self::earlierDeadline(
            self::deadlineAfter($this->options->requestHeaderTimeout),
            $requestDeadline,
        );
        $requestLine = $this->readRequestLine($reader, $headerDeadline);

        if ($requestLine === null) {
            return null;
        }

        $line = $this->parseRequestLine($requestLine);
        $method = $line['method'];
        $target = $line['target'];
        $protocolVersion = $line['protocolVersion'];
        $headerBlock = $reader->readHeaderBlock(
            $this->options->maxHeaderBytes,
            431,
            0.0,
            $headerDeadline,
        );
        $headers = $this->parseHeaderBlock($headerBlock);
        $hostAuthority = $this->resolveHost($headers, $protocolVersion, $connection->getLocalAddress());
        // HTTP/1 URI scheme is derived from the actual TLS state of the connection.
        // HTTP/2 :scheme validation lives in Http2RequestBuilder and is intentionally not handled here.
        $requestScheme = $connection->isTls() ? 'https' : 'http';
        [$uri, $requestUri] = $this->buildUri($method, $target, $hostAuthority, $requestScheme);
        $contentTypeHeader = $headers['content-type']['values'][0] ?? '';
        $isFormContentType = $this->isFormContentType($contentTypeHeader);
        $isMultipart = MultipartParser::isMultipartFormData($contentTypeHeader);
        $body = $this->readRequestBody(
            $reader,
            $connection,
            $headers,
            $protocolVersion,
            $requestDeadline,
            $isFormContentType,
            $isMultipart,
        );
        [$remoteAddress, $remotePort] = $this->remoteParts ??= self::splitAddress($connection->getRemoteAddress());
        [$localAddress, $localPort] = $this->localParts ??= self::splitAddress($connection->getLocalAddress());

        $serverParams = [
            'REMOTE_ADDR' => $remoteAddress,
            'REMOTE_PORT' => $remotePort,
            'REQUEST_URI' => $requestUri,
            'REQUEST_TIME_FLOAT' => $requestTime,
            'REQUEST_METHOD' => $method,
            'SERVER_PROTOCOL' => $protocolVersion === '1.1' ? 'HTTP/1.1' : 'HTTP/1.0',
            'SERVER_ADDR' => $localAddress,
            'SERVER_PORT' => $localPort,
            'HTTPS' => $connection->isTls() ? 'on' : 'off',
        ];

        $request = ServerRequest::fromTrustedParts(
            $method,
            $uri,
            $headers,
            $body,
            $protocolVersion,
            $serverParams,
        );

        if (isset($headers['cookie'])) {
            $cookies = $this->parseCookies($headers);

            if ($cookies !== []) {
                $request = $request->withCookieParams($cookies);
            }
        }

        if ($isFormContentType) {
            $request = $this->applyParsedBody($request, $body);
        } elseif ($isMultipart) {
            $request = $this->applyMultipart($request, $body, $contentTypeHeader);
        }

        return $request;
    }

    private function readRequestLine(ConnectionReader $reader, ?int $headerDeadline): ?string
    {
        try {
            $emptyLines = 0;

            while (true) {
                $requestLine = $reader->readLine(
                    $this->options->maxRequestLineBytes,
                    414,
                    0.0,
                    $headerDeadline,
                );

                if ($requestLine === null) {
                    return null;
                }

                if ($requestLine !== '') {
                    return $requestLine;
                }

                $emptyLines++;

                if ($emptyLines > $this->options->maxLeadingEmptyLines) {
                    throw new HttpException(400, 'Too many empty lines before request line');
                }
            }
        } catch (TimeoutException) {
            return null;
        }
    }

    /**
     * @return array{method: string, target: string, protocolVersion: string}
     */
    private function parseRequestLine(string $requestLine): array
    {
        $parts = \explode(' ', $requestLine);

        if (\count($parts) !== 3 || $parts[0] === '' || $parts[1] === '') {
            throw new HttpException(400, 'Malformed request line');
        }

        $method = $parts[0];
        $target = $parts[1];
        $versionToken = $parts[2];

        if (\strspn($method, self::TOKEN_CHARS) !== \strlen($method)) {
            throw new HttpException(400, 'Malformed request line');
        }

        if ($versionToken === 'HTTP/1.1') {
            return ['method' => $method, 'target' => $target, 'protocolVersion' => '1.1'];
        }

        if ($versionToken === 'HTTP/1.0') {
            return ['method' => $method, 'target' => $target, 'protocolVersion' => '1.0'];
        }

        if (!\str_starts_with($versionToken, 'HTTP/')) {
            throw new HttpException(400, 'Malformed request line');
        }

        $version = \substr($versionToken, 5);
        $dot = \strpos($version, '.');
        $versionLength = \strlen($version);

        if (
            $dot === false
            || $dot === 0
            || $dot === $versionLength - 1
            || \strspn($version, '0123456789.', 0, $dot) !== $dot
            || \strspn($version, '0123456789', $dot + 1) !== $versionLength - $dot - 1
        ) {
            throw new HttpException(400, 'Malformed HTTP version');
        }

        if ($version !== '1.1' && $version !== '1.0') {
            throw new HttpException(505, 'HTTP version not supported');
        }

        return ['method' => $method, 'target' => $target, 'protocolVersion' => $version];
    }

    /**
     * @param array<string, array{name: string, values: list<string>}> $headers
     */
    private function readRequestBody(
        ConnectionReader $reader,
        Connection $connection,
        array $headers,
        string $protocolVersion,
        ?int $requestDeadline,
        bool $isFormContentType,
        bool $isMultipart,
    ): StreamInterface {
        if (!isset($headers['transfer-encoding']) && !isset($headers['content-length'])) {
            return new EmptyStream();
        }

        [$chunked, $contentLength] = $this->resolveBodyFraming($headers, $protocolVersion);
        $hasBody = $chunked || ($contentLength !== null && $contentLength > 0);

        if (
            $hasBody
            && $protocolVersion === '1.1'
            && isset($headers['expect'])
            && $this->expectsContinue($headers)
        ) {
            $connection->write("HTTP/1.1 100 Continue\r\n\r\n");
        }

        if (!$hasBody) {
            return new EmptyStream();
        }

        $streamingBody = new Http1BodyStream(
            $reader,
            $chunked,
            $contentLength,
            $this->options->maxBodyBytes,
            $requestDeadline,
        );

        if ($isMultipart) {
            return self::spoolStream($streamingBody);
        }

        if ($isFormContentType) {
            return new Stream($streamingBody->getContents());
        }

        return $streamingBody;
    }

    private function isFormContentType(string $contentType): bool
    {
        if ($contentType === '') {
            return false;
        }

        $semicolon = \strpos($contentType, ';');
        $mediaType = \strtolower(\trim($semicolon === false ? $contentType : \substr($contentType, 0, $semicolon)));

        return $mediaType === 'application/x-www-form-urlencoded';
    }

    /**
     * @return array<string, array{name: string, values: list<string>}>
     */
    private function parseHeaderBlock(string $block): array
    {
        $length = \strlen($block);

        if ($length === 0) {
            return [];
        }

        $headers = [];
        $offset = 0;
        $headerCount = 0;

        while (true) {
            $headerCount++;

            if ($headerCount > $this->options->maxHeaderCount) {
                throw new HttpException(431);
            }

            $lineEnd = \strpos($block, "\r\n", $offset);
            $hasNext = $lineEnd !== false;

            if (!$hasNext) {
                $lineEnd = $length;
            }

            $first = $block[$offset];

            if ($first === ' ' || $first === "\t") {
                throw new HttpException(400, 'Obsolete header folding is not supported');
            }

            $colon = \strpos($block, ':', $offset);

            if ($colon === false || $colon >= $lineEnd) {
                throw new HttpException(400, 'Missing colon in header line');
            }

            $nameLength = $colon - $offset;

            if ($nameLength === 0 || \strspn($block, self::TOKEN_CHARS, $offset, $nameLength) !== $nameLength) {
                throw new HttpException(400, 'Invalid header name');
            }

            $name = \substr($block, $offset, $nameLength);
            $value = \trim(\substr($block, $colon + 1, $lineEnd - $colon - 1), " \t");

            if (\strcspn($value, self::HEADER_VALUE_FORBIDDEN) !== \strlen($value)) {
                throw new HttpException(400, 'Invalid header value');
            }

            $key = \strtolower($name);

            if (isset($headers[$key])) {
                $headers[$key]['values'][] = $value;
            } else {
                $headers[$key] = ['name' => $name, 'values' => [$value]];
            }

            if (!$hasNext) {
                break;
            }

            $offset = $lineEnd + 2;
        }

        return $headers;
    }

    /**
     * @param array<string, array{name: string, values: list<string>}> $headers
     */
    private function resolveHost(array $headers, string $protocolVersion, string $localAddress): string
    {
        $hostValues = $headers['host']['values'] ?? [];

        if ($hostValues === []) {
            if ($protocolVersion === '1.1') {
                throw new HttpException(400, 'Host header is required');
            }

            if ($localAddress === '') {
                throw new HttpException(400, 'Unable to determine request host');
            }

            $this->validateAuthority($localAddress);

            return $localAddress;
        }

        $host = $hostValues[0];

        if (\count($hostValues) > 1) {
            foreach ($hostValues as $value) {
                if (\strcasecmp($value, $host) !== 0) {
                    throw new HttpException(400, 'Conflicting Host headers');
                }
            }
        }

        if ($host === '') {
            throw new HttpException(400, 'Empty Host header');
        }

        $length = \strlen($host);

        if ($host[0] !== '[') {
            $colon = \strpos($host, ':');

            if ($colon === false) {
                if (\strspn($host, self::HOST_CHARS) === $length) {
                    return $host;
                }
            } elseif (
                \strspn($host, self::HOST_CHARS, 0, $colon) === $colon
                && \strpos($host, ':', $colon + 1) === false
            ) {
                $port = \substr($host, $colon + 1);
                $portLength = \strlen($port);

                if ($portLength > 0 && $portLength <= 5 && \strspn($port, '0123456789') === $portLength) {
                    $portNumber = (int) $port;

                    if ($portNumber >= 1 && $portNumber <= 65535) {
                        return $host;
                    }
                }
            }
        }

        $this->validateAuthority($host);

        return $host;
    }

    private function validateAuthority(string $authority): void
    {
        $length = \strlen($authority);

        if ($length === 0) {
            throw new HttpException(400, 'Invalid host');
        }

        if ($authority[0] !== '[') {
            $colon = \strpos($authority, ':');

            if ($colon === false) {
                if (\strspn($authority, self::HOST_CHARS) === $length) {
                    return;
                }

                throw new HttpException(400, 'Invalid host');
            }

            if (\strspn($authority, self::HOST_CHARS, 0, $colon) !== $colon || \strpos($authority, ':', $colon + 1) !== false) {
                throw new HttpException(400, 'Invalid host');
            }

            $port = \substr($authority, $colon + 1);
        } else {
            $closing = \strpos($authority, ']');

            if ($closing === false) {
                throw new HttpException(400, 'Invalid host');
            }

            $host = \substr($authority, 1, $closing - 1);

            if ($host === '' || \strspn($host, '0123456789ABCDEFabcdef:.') !== \strlen($host)) {
                throw new HttpException(400, 'Invalid host');
            }

            $rest = \substr($authority, $closing + 1);

            if ($rest === '') {
                return;
            }

            if ($rest[0] !== ':') {
                throw new HttpException(400, 'Invalid host');
            }

            $port = \substr($rest, 1);
        }

        $portLength = \strlen($port);

        if ($portLength === 0 || $portLength > 5 || \strspn($port, '0123456789') !== $portLength) {
            throw new HttpException(400, 'Invalid port');
        }

        $portNumber = (int) $port;

        if ($portNumber < 1 || $portNumber > 65535) {
            throw new HttpException(400, 'Invalid port');
        }
    }

    /**
     * @return array{Uri, string}
     */
    private function buildUri(string $method, string $target, string $hostAuthority, string $scheme): array
    {
        if ($target === '' || \strcspn($target, self::TARGET_FORBIDDEN) !== \strlen($target)) {
            throw new HttpException(400, 'Invalid request target');
        }

        if ($target === '/') {
            return [Uri::fromTrustedHttpRequest($hostAuthority, '/', '', $scheme), '/'];
        }

        if ($target === '*') {
            if (\strtoupper($method) !== 'OPTIONS') {
                throw new HttpException(400, 'Asterisk target is only allowed for OPTIONS');
            }

            $uri = new Uri($scheme . '://' . $hostAuthority);
            $uri = $uri->withPath('*');

            return [$uri, '*'];
        }

        if ($target[0] === '/') {
            $questionMark = \strpos($target, '?');

            if ($questionMark === false) {
                $path = $target;
                $queryPart = '';
            } else {
                $path = \substr($target, 0, $questionMark);
                $queryPart = \substr($target, $questionMark + 1);
            }

            try {
                $uri = Uri::fromTrustedHttpRequest($hostAuthority, $path, $queryPart, $scheme);
            } catch (InvalidArgumentException) {
                throw new HttpException(400, 'Invalid request target');
            }

            $requestUri = $path;
            $query = $uri->getQuery();

            if ($query !== '') {
                $requestUri .= '?' . $query;
            }

            return [$uri, $requestUri];
        }

        if (
            \strncasecmp($target, 'http://', 7) !== 0
            && \strncasecmp($target, 'https://', 8) !== 0
        ) {
            throw new HttpException(400, 'Unsupported request target');
        }

        $schemeSeparator = \strpos($target, '://');
        $authorityStart = $schemeSeparator === false ? 0 : $schemeSeparator + 3;
        $authorityEnd = \strcspn($target, '/?', $authorityStart);
        $targetAuthority = \substr($target, $authorityStart, $authorityEnd);

        if ($targetAuthority === '' || \str_contains($targetAuthority, '@') || \str_contains($targetAuthority, '#')) {
            throw new HttpException(400, 'Invalid absolute request target');
        }

        $this->validateAuthority($targetAuthority);

        if (self::canonicalAuthority($targetAuthority, $scheme) !== self::canonicalAuthority($hostAuthority, $scheme)) {
            throw new HttpException(400, 'Host does not match request target');
        }

        try {
            $uri = new Uri($target);
        } catch (InvalidArgumentException) {
            throw new HttpException(400, 'Invalid absolute request target');
        }

        $targetScheme = $uri->getScheme();

        if (($targetScheme !== 'http' && $targetScheme !== 'https') || $uri->getHost() === '') {
            throw new HttpException(400, 'Invalid absolute request target');
        }

        if ($targetScheme !== $scheme) {
            $uri = $uri->withScheme($scheme);
        }

        if ($uri->getPath() === '') {
            $uri = $uri->withPath('/');
        }

        $requestUri = $uri->getPath();
        $query = $uri->getQuery();

        if ($query !== '') {
            $requestUri .= '?' . $query;
        }

        return [$uri, $requestUri];
    }

    private static function canonicalAuthority(string $authority, string $scheme): string
    {
        $defaultPort = $scheme === 'https' ? '443' : '80';

        if ($authority[0] === '[') {
            $closing = \strpos($authority, ']');
            $host = \strtolower(\substr($authority, 0, $closing + 1));
            $port = \substr($authority, $closing + 1);
            $port = \str_starts_with($port, ':') ? \substr($port, 1) : '';
        } else {
            $colon = \strpos($authority, ':');
            $host = \strtolower($colon === false ? $authority : \substr($authority, 0, $colon));
            $port = $colon === false ? '' : \substr($authority, $colon + 1);
        }

        if ($port === '' || $port === $defaultPort) {
            return $host;
        }

        return $host . ':' . $port;
    }

    private static function spoolStream(StreamInterface $source): StreamInterface
    {
        $resource = \fopen('php://temp/maxmemory:1048576', 'w+b');

        if ($resource === false) {
            throw new HttpException(500, 'Unable to buffer request body');
        }

        while (!$source->eof()) {
            $chunk = $source->read(65536);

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
        }

        \rewind($resource);

        return new Stream($resource);
    }

    private static function deadlineAfter(float $seconds): ?int
    {
        if ($seconds === 0.0) {
            return null;
        }

        return \hrtime(true) + (int) ($seconds * 1_000_000_000);
    }

    private static function earlierDeadline(?int $first, ?int $second): ?int
    {
        if ($first === null) {
            return $second;
        }

        if ($second === null) {
            return $first;
        }

        return \min($first, $second);
    }

    /**
     * @param array<string, array{name: string, values: list<string>}> $headers
     * @return array{bool, ?int}
     */
    private function resolveBodyFraming(array $headers, string $protocolVersion): array
    {
        $teHeaders = $headers['transfer-encoding']['values'] ?? [];
        $clHeaders = $headers['content-length']['values'] ?? [];

        if ($teHeaders !== []) {
            if ($protocolVersion !== '1.1') {
                throw new HttpException(400, 'Transfer-Encoding is not allowed before HTTP/1.1');
            }

            if ($clHeaders !== []) {
                throw new HttpException(400, 'Both Transfer-Encoding and Content-Length are present');
            }

            $codings = [];

            foreach ($teHeaders as $value) {
                foreach (\explode(',', $value) as $part) {
                    $coding = \strtolower(\trim($part));

                    if ($coding !== '') {
                        $codings[] = $coding;
                    }
                }
            }

            if ($codings === []) {
                throw new HttpException(400, 'Empty Transfer-Encoding');
            }

            if ($codings !== ['chunked']) {
                throw new HttpException(501, 'Unsupported Transfer-Encoding');
            }

            return [true, null];
        }

        if ($clHeaders === []) {
            return [false, null];
        }

        $normalized = null;

        foreach ($clHeaders as $value) {
            if (!\str_contains($value, ',')) {
                $token = \trim($value);

                if ($token === '' || \ctype_digit($token) !== true) {
                    throw new HttpException(400, 'Invalid Content-Length');
                }

                $digits = \ltrim($token, '0');

                if ($digits === '') {
                    $digits = '0';
                }

                if ($normalized !== null && $digits !== $normalized) {
                    throw new HttpException(400, 'Conflicting Content-Length headers');
                }

                $normalized = $digits;

                continue;
            }

            foreach (\explode(',', $value) as $part) {
                $token = \trim($part);

                if ($token === '' || \ctype_digit($token) !== true) {
                    throw new HttpException(400, 'Invalid Content-Length');
                }

                $digits = \ltrim($token, '0');

                if ($digits === '') {
                    $digits = '0';
                }

                if ($normalized !== null && $digits !== $normalized) {
                    throw new HttpException(400, 'Conflicting Content-Length headers');
                }

                $normalized = $digits;
            }
        }

        if (self::exceedsMaximum((string) $normalized, $this->maxBodyBytes)) {
            throw new HttpException(413);
        }

        return [false, (int) $normalized];
    }

    /**
     * @param array<string, array{name: string, values: list<string>}> $headers
     */
    private function expectsContinue(array $headers): bool
    {
        $values = $headers['expect']['values'] ?? [];

        foreach ($values as $value) {
            foreach (\explode(',', $value) as $part) {
                if (\strtolower(\trim($part)) === '100-continue') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, array{name: string, values: list<string>}> $headers
     * @return array<string, string>
     */
    private function parseCookies(array $headers): array
    {
        if (!isset($headers['cookie'])) {
            return [];
        }

        $cookies = [];

        foreach ($headers['cookie']['values'] as $line) {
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

                $decodedName = \str_contains($name, '%') ? \rawurldecode($name) : $name;
                $cookies[$decodedName] = \str_contains($value, '%') ? \rawurldecode($value) : $value;
            }
        }

        return $cookies;
    }

    private function applyParsedBody(
        ServerRequestInterface $request,
        StreamInterface $body,
    ): ServerRequestInterface {
        $size = $body->getSize();

        if ($size === null || $size === 0) {
            return $request;
        }

        $parsed = [];
        \parse_str((string) $body, $parsed);

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $request->withParsedBody($parsed);
    }

    private function applyMultipart(
        ServerRequestInterface $request,
        StreamInterface $body,
        string $contentType,
    ): ServerRequestInterface {
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $maxFileBytes = $this->options->maxBodyBytes > 0 ? $this->options->maxBodyBytes : null;
        $maxFieldBytes = $this->options->maxMultipartFieldBytes;

        try {
            $result = (new MultipartParser(maxFileBytes: $maxFileBytes, maxFieldBytes: $maxFieldBytes))
                ->parseFromStream($contentType, $body);
        } catch (\Renesans\Http\Exception\HttpException $error) {
            throw new HttpException($error->getStatusCode(), $error->getMessage());
        }

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $request = $request->withParsedBody($result->getFields());
        $files = $result->getFiles();

        if ($files !== []) {
            $request = $request->withUploadedFiles($files);
        }

        return $request;
    }

    private static function exceedsMaximum(string $digits, string $maximum): bool
    {
        $digitsLength = \strlen($digits);
        $maximumLength = \strlen($maximum);

        if ($digitsLength !== $maximumLength) {
            return $digitsLength > $maximumLength;
        }

        return \strcmp($digits, $maximum) > 0;
    }

    /**
     * @return array{string, int}
     */
    private static function splitAddress(string $address): array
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
