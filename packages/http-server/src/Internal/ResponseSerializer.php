<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Compression\ResponseCompressor;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\ReasonPhrases;
use Renesans\Http\Message\Response;
use Renesans\Server\Connection;

final class ResponseSerializer
{
    private const CHUNK_SIZE = 65536;

    private static int $dateSecond = -1;

    private static string $dateHeader = '';

    /**
     * @param list<string> $requestConnectionTokens
     */
    public static function send(
        ResponseInterface $response,
        HttpServerOptions $options,
        Connection $connection,
        string $requestMethod,
        string $requestProtocolVersion,
        array $requestConnectionTokens,
        ?ServerRequestInterface $request = null,
    ): bool {
        if ($request !== null && $options->compression->enabled) {
            $response = ResponseCompressor::transform($response, $request, $requestMethod, $options->compression);
        }

        $status = $response->getStatusCode();
        $reason = $response->getReasonPhrase();

        if ($reason === '') {
            $reason = ReasonPhrases::get($status);
        }

        $reason = self::sanitizeReasonPhrase($reason);
        $responseVersion = $response->getProtocolVersion() === '1.0' ? '1.0' : '1.1';
        $requestIsHttp10 = $requestProtocolVersion === '1.0';
        $isHead = \strcasecmp($requestMethod, 'HEAD') === 0;
        $bodyAllowed = !($status >= 100 && $status < 200) && $status !== 204 && $status !== 304;
        $requestClose = \in_array('close', $requestConnectionTokens, true);
        $headerMap = self::headerMap($response);
        $hasContentLength = isset($headerMap['content-length']);
        $hasTransferEncoding = isset($headerMap['transfer-encoding']);
        $body = $response->getBody();
        $bodySize = $body->getSize();
        $buffer = null;

        if ($bodyAllowed && !$isHead && $bodySize !== null && $bodySize <= self::CHUNK_SIZE) {
            $buffer = self::bodyContents($body);
            $bodySize = \strlen($buffer);
        }

        if (
            $buffer !== null
            && $bodySize <= self::CHUNK_SIZE
            && self::isSmallResponseEligible(
                $bodyAllowed,
                $isHead,
                $hasTransferEncoding,
                $requestIsHttp10,
                $responseVersion,
                $requestClose,
                $headerMap,
                $bodySize,
            )
        ) {
            $head = self::smallResponseHead(
                $responseVersion,
                $status,
                $reason,
                $headerMap,
                $hasContentLength,
                $bodySize,
                $options,
            );
            $connection->write($head . $buffer);

            return false;
        }

        $headers = self::flattenHeaders($headerMap);
        $forceClose = false;
        $mode = self::resolveFramingMode(
            $bodyAllowed,
            $response,
            $hasTransferEncoding,
            $hasContentLength,
            $bodySize,
            $isHead,
            $requestIsHttp10,
            $headerMap,
            $headers,
            $forceClose,
        );

        if ($requestIsHttp10 && $bodyAllowed) {
            $headers = self::withoutHeader($headers, 'transfer-encoding');
        }

        $buffer = null;

        if ($bodyAllowed && !$isHead && $mode === 'fixed' && $bodySize !== null && $bodySize <= self::CHUNK_SIZE) {
            $buffer = self::bodyContents($body);

            if (\strlen($buffer) !== $bodySize) {
                $headers = self::withoutHeader($headers, 'content-length');

                if ($requestIsHttp10) {
                    $mode = 'raw';
                } else {
                    $headers[] = ['Transfer-Encoding', 'chunked'];
                    $mode = 'chunked';
                }

                $forceClose = true;
            }
        }

        $requestKeepAlive = \in_array('keep-alive', $requestConnectionTokens, true);
        $responseConnectionTokens = self::connectionTokens($response);
        $close = self::shouldCloseConnection(
            $requestIsHttp10,
            $requestClose,
            $requestKeepAlive,
            $responseConnectionTokens,
            $forceClose,
            $mode,
        );
        $hasResponseConnection = \count($responseConnectionTokens) > 0;

        if ($close) {
            $headers = self::withoutHeader($headers, 'connection');
            $headers[] = ['Connection', 'close'];
        } elseif ($requestIsHttp10 && !$hasResponseConnection) {
            $headers[] = ['Connection', 'keep-alive'];
        }

        if ($options->includeDateHeader && !isset($headerMap['date'])) {
            $headers[] = ['Date', self::currentDateHeader()];
        }

        $head = self::buildHead($responseVersion, $status, $reason, $headers);

        if (!$bodyAllowed || $isHead || $mode === 'none') {
            $connection->write($head);

            return $close;
        }

        return self::writeBody($body, $connection, $head, $mode, $bodySize, $close, $buffer);
    }

    /**
     * @return array<string, array{name: string, values: array<string>}>
     */
    private static function headerMap(ResponseInterface $response): array
    {
        if ($response instanceof Response) {
            return $response->getHeaderMap();
        }

        if (\method_exists($response, 'getHeaderMap')) {
            /** @var array<string, array{name: string, values: array<string>}> $headerMap */
            $headerMap = $response->getHeaderMap();

            return $headerMap;
        }

        $headerMap = [];

        foreach ($response->getHeaders() as $name => $values) {
            $headerMap[\strtolower($name)] = ['name' => $name, 'values' => $values];
        }

        return $headerMap;
    }

    /**
     * @param array<string, array{name: string, values: array<string>}> $headerMap
     */
    private static function isSmallResponseEligible(
        bool $bodyAllowed,
        bool $isHead,
        bool $hasTransferEncoding,
        bool $requestIsHttp10,
        string $responseVersion,
        bool $requestClose,
        array $headerMap,
        int $bodySize,
    ): bool {
        return $bodyAllowed
            && !$isHead
            && !$hasTransferEncoding
            && !$requestIsHttp10
            && $responseVersion === '1.1'
            && !$requestClose
            && !isset($headerMap['connection'])
            && self::declaredLengthMatches($headerMap, $bodySize);
    }

    /**
     * @param array<string, array{name: string, values: array<string>}> $headerMap
     */
    private static function declaredLengthMatches(array $headerMap, int $bodySize): bool
    {
        if (!isset($headerMap['content-length'])) {
            return true;
        }

        return self::declaredContentLength($headerMap) === $bodySize;
    }

    /**
     * @param array<string, array{name: string, values: array<string>}> $headerMap
     */
    private static function declaredContentLength(array $headerMap): ?int
    {
        $values = $headerMap['content-length']['values'] ?? [];

        if (\count($values) !== 1) {
            return null;
        }

        $token = \trim($values[0]);

        if ($token === '' || \ctype_digit($token) === false) {
            return null;
        }

        return (int) $token;
    }

    /**
     * @param array<string, array{name: string, values: array<string>}> $headerMap
     */
    private static function smallResponseHead(
        string $responseVersion,
        int $status,
        string $reason,
        array $headerMap,
        bool $hasContentLength,
        int $bodySize,
        HttpServerOptions $options,
    ): string {
        $head = self::statusLine($responseVersion, $status, $reason);
        $hasDate = isset($headerMap['date']);

        foreach ($headerMap as $header) {
            foreach ($header['values'] as $value) {
                $head .= $header['name'] . ': ' . $value . "\r\n";
            }
        }

        if (!$hasContentLength) {
            $head .= 'Content-Length: ' . $bodySize . "\r\n";
        }

        if ($options->includeDateHeader && !$hasDate) {
            $head .= 'Date: ' . self::currentDateHeader() . "\r\n";
        }

        return $head . "\r\n";
    }

    private static function bodyContents(StreamInterface $body): string
    {
        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $body->getContents();
    }

    /**
     * @param array<string, array{name: string, values: array<string>}> $headerMap
     * @return list<array{string, string}>
     */
    private static function flattenHeaders(array $headerMap): array
    {
        $headers = [];

        foreach ($headerMap as $header) {
            foreach ($header['values'] as $value) {
                $headers[] = [$header['name'], $value];
            }
        }

        return $headers;
    }

    /**
     * @param array<string, array{name: string, values: array<string>}> $headerMap
     * @param list<array{string, string}> $headers
     */
    private static function resolveFramingMode(
        bool $bodyAllowed,
        ResponseInterface $response,
        bool $hasTransferEncoding,
        bool $hasContentLength,
        ?int $bodySize,
        bool $isHead,
        bool $requestIsHttp10,
        array $headerMap,
        array &$headers,
        bool &$forceClose,
    ): string {
        $forceClose = false;

        if (!$bodyAllowed) {
            return 'none';
        }

        if ($hasTransferEncoding) {
            $headers = self::withoutHeader($headers, 'content-length');
            $transferEncoding = \strtolower($response->getHeaderLine('Transfer-Encoding'));

            if (!$requestIsHttp10 && \str_contains($transferEncoding, 'chunked')) {
                return 'chunked';
            }

            $forceClose = true;

            return 'raw';
        }

        if ($hasContentLength) {
            $declared = self::declaredContentLength($headerMap);

            if ($declared !== null && $bodySize !== null && $declared === $bodySize) {
                return 'fixed';
            }

            $headers = self::withoutHeader($headers, 'content-length');

            if ($isHead) {
                return 'none';
            }

            if (!$requestIsHttp10) {
                $headers[] = ['Transfer-Encoding', 'chunked'];

                return 'chunked';
            }

            $forceClose = true;

            return 'raw';
        }

        if ($bodySize !== null) {
            $headers[] = ['Content-Length', (string) $bodySize];

            return 'fixed';
        }

        if ($isHead) {
            return 'none';
        }

        if (!$requestIsHttp10) {
            $headers[] = ['Transfer-Encoding', 'chunked'];

            return 'chunked';
        }

        $forceClose = true;

        return 'raw';
    }

    /**
     * @param list<array{string, string}> $headers
     * @return list<array{string, string}>
     */
    private static function withoutHeader(array $headers, string $lowerName): array
    {
        $filtered = [];

        foreach ($headers as $header) {
            if (\strtolower($header[0]) !== $lowerName) {
                $filtered[] = $header;
            }
        }

        return $filtered;
    }

    /**
     * @param list<string> $responseConnectionTokens
     */
    private static function shouldCloseConnection(
        bool $requestIsHttp10,
        bool $requestClose,
        bool $requestKeepAlive,
        array $responseConnectionTokens,
        bool $forceClose,
        string $mode,
    ): bool {
        $responseClose = \in_array('close', $responseConnectionTokens, true);
        $close = $requestClose || $responseClose || $forceClose;

        if ($requestIsHttp10) {
            $canKeepAlive = $requestKeepAlive
                && !$responseClose
                && !$forceClose
                && $mode !== 'chunked';

            if (!$canKeepAlive) {
                $close = true;
            }
        }

        return $close;
    }

    /**
     * @param list<array{string, string}> $headers
     */
    private static function buildHead(string $version, int $status, string $reason, array $headers): string
    {
        $head = self::statusLine($version, $status, $reason);

        foreach ($headers as [$name, $value]) {
            $head .= $name . ': ' . $value . "\r\n";
        }

        return $head . "\r\n";
    }

    private static function writeBody(
        StreamInterface $body,
        Connection $connection,
        string $head,
        string $mode,
        ?int $bodySize,
        bool $close,
        ?string $buffer,
    ): bool {
        if ($mode === 'fixed' && $buffer !== null) {
            $connection->write($head . $buffer);

            return $close;
        }

        if ($body->isSeekable()) {
            $body->rewind();
        }

        if ($mode === 'fixed') {
            if ($bodySize === null) {
                $connection->write($head);
                self::writeRawBody($body, $connection);

                return true;
            }

            if ($bodySize <= self::CHUNK_SIZE) {
                $connection->write($head . $body->getContents());

                return $close;
            }

            return $close || !self::writeBoundedBody($body, $connection, $head, $bodySize);
        }

        $connection->write($head);

        if ($mode === 'chunked') {
            if ($buffer !== null) {
                if ($buffer !== '') {
                    $connection->write(\dechex(\strlen($buffer)) . "\r\n" . $buffer . "\r\n");
                }

                $connection->write("0\r\n\r\n");

                return $close;
            }

            self::writeChunkedBody($body, $connection);

            return $close;
        }

        if ($buffer !== null) {
            $connection->write($buffer);

            return $close;
        }

        self::writeRawBody($body, $connection);

        return $close;
    }

    private static function writeBoundedBody(
        StreamInterface $body,
        Connection $connection,
        string $head,
        int $declaredLength,
    ): bool {
        $connection->write($head);
        $remaining = $declaredLength;

        while ($remaining > 0) {
            $chunk = $body->read(\min($remaining, self::CHUNK_SIZE));

            if ($chunk === '') {
                return false;
            }

            $connection->write($chunk);
            $remaining -= \strlen($chunk);
        }

        return true;
    }

    /**
     * @param array<string, string|list<string>> $extraHeaders
     */
    public static function sendError(
        int $status,
        array $extraHeaders,
        Connection $connection,
        HttpServerOptions $options,
        ?string $body = null,
    ): void {
        $body ??= ReasonPhrases::get($status);
        $reason = ReasonPhrases::get($status);
        $headers = [];
        $hasContentType = false;
        $hasConnection = false;

        foreach ($extraHeaders as $name => $value) {
            $lower = \strtolower($name);

            if ($lower === 'content-type') {
                $hasContentType = true;
            }

            if ($lower === 'connection') {
                $hasConnection = true;
            }

            if (\is_array($value)) {
                foreach ($value as $item) {
                    $headers[] = [$name, $item];
                }
            } else {
                $headers[] = [$name, $value];
            }
        }

        if (!$hasContentType) {
            $headers[] = ['Content-Type', 'text/plain'];
        }

        $headers[] = ['Content-Length', (string) \strlen($body)];

        if (!$hasConnection) {
            $headers[] = ['Connection', 'close'];
        }

        if ($options->includeDateHeader) {
            $hasDate = false;

            foreach ($headers as [$name]) {
                if (\strtolower($name) === 'date') {
                    $hasDate = true;
                    break;
                }
            }

            if (!$hasDate) {
                $headers[] = ['Date', self::currentDateHeader()];
            }
        }

        $response = self::statusLine('1.1', $status, $reason);

        foreach ($headers as [$name, $value]) {
            $response .= $name . ': ' . $value . "\r\n";
        }

        $response .= "\r\n" . $body;
        $connection->write($response);
    }

    private static function statusLine(string $version, int $status, string $reason): string
    {
        $reason = self::sanitizeReasonPhrase($reason);

        if ($status === 200 && $reason === 'OK') {
            return $version === '1.1' ? "HTTP/1.1 200 OK\r\n" : "HTTP/1.0 200 OK\r\n";
        }

        return 'HTTP/' . $version . ' ' . $status . ' ' . $reason . "\r\n";
    }

    private static function sanitizeReasonPhrase(string $reason): string
    {
        if (\strcspn($reason, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F") === \strlen($reason)) {
            return $reason;
        }

        return \preg_replace('/[\x00-\x1F\x7F]+/', ' ', $reason) ?? '';
    }

    private static function currentDateHeader(): string
    {
        $now = \time();

        if ($now !== self::$dateSecond) {
            self::$dateSecond = $now;
            self::$dateHeader = \gmdate('D, d M Y H:i:s', $now) . ' GMT';
        }

        return self::$dateHeader;
    }

    private static function writeChunkedBody(StreamInterface $body, Connection $connection): void
    {
        while (true) {
            $chunk = $body->read(self::CHUNK_SIZE);

            if ($chunk === '') {
                break;
            }

            $connection->write(\dechex(\strlen($chunk)) . "\r\n" . $chunk . "\r\n");
        }

        $connection->write("0\r\n\r\n");
    }

    private static function writeRawBody(StreamInterface $body, Connection $connection, ?string $prefix = null): void
    {
        $chunk = $body->read(self::CHUNK_SIZE);

        if ($chunk === '') {
            if ($prefix !== null) {
                $connection->write($prefix);
            }

            return;
        }

        $connection->write(($prefix ?? '') . $chunk);

        while (true) {
            $chunk = $body->read(self::CHUNK_SIZE);

            if ($chunk === '') {
                break;
            }

            $connection->write($chunk);
        }
    }

    /**
     * @return list<string>
     */
    private static function connectionTokens(ResponseInterface $response): array
    {
        $tokens = [];

        foreach ($response->getHeader('Connection') as $value) {
            foreach (\explode(',', $value) as $part) {
                $token = \strtolower(\trim($part));

                if ($token !== '') {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }
}
