<?php

declare(strict_types=1);

namespace Renesans\Http\Compression;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Throwable;

final class ResponseCompressor
{
    private const int BUFFER_LIMIT = 65536;

    public static function transform(
        ResponseInterface $response,
        ?ServerRequestInterface $request,
        string $method,
        CompressionOptions $options,
    ): ResponseInterface {
        if ($request === null || !$options->enabled) {
            return $response;
        }

        $acceptEncoding = self::acceptEncoding($request);

        if ($acceptEncoding === []) {
            return $response;
        }

        $headerMap = $response instanceof Response ? $response->getHeaderMap() : null;

        if (!self::isEligible($response, $headerMap, $method, $options)) {
            return $response;
        }

        $algorithm = AcceptEncoding::negotiate($acceptEncoding, $options);

        if ($algorithm === null) {
            if (!AcceptEncoding::isIdentityAcceptable($acceptEncoding)) {
                return Response::fromTrustedParts(
                    406,
                    ['content-type' => ['name' => 'Content-Type', 'values' => ['text/plain']]],
                    'Not Acceptable',
                );
            }

            return $response;
        }

        $body = $response->getBody();
        $size = $body->getSize();

        if ($size !== null) {
            if ($size === 0 || $size < $options->minSize) {
                return $response;
            }

            if ($body->isSeekable()) {
                try {
                    $body->rewind();
                } catch (Throwable) {
                    return $response;
                }
            }

            if ($size <= self::BUFFER_LIMIT) {
                $raw = $body->getContents();

                if (\strlen($raw) < $options->minSize) {
                    if ($headerMap !== null) {
                        return Response::fromTrustedParts(
                            $response->getStatusCode(),
                            $headerMap,
                            new Stream($raw),
                            $response->getProtocolVersion(),
                            $response->getReasonPhrase(),
                        );
                    }

                    return $response->withBody(new Stream($raw));
                }

                $compressed = CompressionEncoder::encodeAll($algorithm, $options, $raw);

                if ($headerMap !== null) {
                    $headers = self::updatedHeaderMap(
                        $headerMap,
                        $algorithm,
                        $options,
                        (string) \strlen($compressed),
                        true,
                    );

                    return Response::fromTrustedParts(
                        $response->getStatusCode(),
                        $headers,
                        new Stream($compressed),
                        $response->getProtocolVersion(),
                        $response->getReasonPhrase(),
                    );
                }

                $updated = self::withHeaders($response, $algorithm, $options);
                $updated = $updated->withoutHeader('Transfer-Encoding');
                $updated = $updated->withHeader('Content-Length', (string) \strlen($compressed));

                return $updated->withBody(new Stream($compressed));
            }

            $stream = new CompressedStream($body, $algorithm, $options);

            if ($headerMap !== null) {
                $headers = self::updatedHeaderMap($headerMap, $algorithm, $options, null, false);

                return Response::fromTrustedParts(
                    $response->getStatusCode(),
                    $headers,
                    $stream,
                    $response->getProtocolVersion(),
                    $response->getReasonPhrase(),
                );
            }

            $updated = self::withStreamingHeaders($response, $algorithm, $options);

            return $updated->withBody($stream);
        }

        $stream = new CompressedStream($body, $algorithm, $options);

        if ($headerMap !== null) {
            $headers = self::updatedHeaderMap($headerMap, $algorithm, $options, null, false);

            return Response::fromTrustedParts(
                $response->getStatusCode(),
                $headers,
                $stream,
                $response->getProtocolVersion(),
                $response->getReasonPhrase(),
            );
        }

        $updated = self::withStreamingHeaders($response, $algorithm, $options);

        return $updated->withBody($stream);
    }

    /**
     * @return list<string>
     */
    private static function acceptEncoding(ServerRequestInterface $request): array
    {
        if ($request instanceof ServerRequest) {
            $requestHeaders = $request->getHeaderMap();
            /** @var list<string> $acceptEncoding */
            $acceptEncoding = $requestHeaders['accept-encoding']['values'] ?? [];

            return $acceptEncoding;
        }

        /** @var list<string> $acceptEncoding */
        $acceptEncoding = $request->getHeader('Accept-Encoding');

        return $acceptEncoding;
    }

    /**
     * @param array<string, array{name: string, values: list<string>}>|null $headerMap
     */
    private static function isEligible(
        ResponseInterface $response,
        ?array $headerMap,
        string $method,
        CompressionOptions $options,
    ): bool {
        if (\strcasecmp($method, 'HEAD') === 0) {
            return false;
        }

        $status = $response->getStatusCode();

        if (($status >= 100 && $status < 200) || $status === 204 || $status === 205 || $status === 206 || $status === 304) {
            return false;
        }

        if (self::hasNonEmptyHeader($response, $headerMap, 'content-encoding')) {
            return false;
        }

        if ($headerMap !== null ? isset($headerMap['content-range']) : $response->hasHeader('Content-Range')) {
            return false;
        }

        if (self::hasNoTransform($response, $headerMap)) {
            return false;
        }

        $contentType = self::headerLine($response, $headerMap, 'content-type');

        return $contentType !== '' && $options->isCompressibleType($contentType);
    }

    /**
     * @param array<string, array{name: string, values: list<string>}>|null $headerMap
     */
    private static function hasNonEmptyHeader(ResponseInterface $response, ?array $headerMap, string $name): bool
    {
        $values = $headerMap !== null
            ? ($headerMap[$name]['values'] ?? [])
            : $response->getHeader($name);

        foreach ($values as $value) {
            if ($value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array{name: string, values: list<string>}>|null $headerMap
     */
    private static function headerLine(ResponseInterface $response, ?array $headerMap, string $name): string
    {
        if ($headerMap !== null) {
            $values = $headerMap[$name]['values'] ?? [];
        } else {
            $values = $response->getHeader($name);
        }

        $count = \count($values);

        if ($count === 0) {
            return '';
        }

        if ($count === 1) {
            return $values[0];
        }

        return \implode(', ', $values);
    }

    /**
     * @param array<string, array{name: string, values: list<string>}>|null $headerMap
     */
    private static function hasNoTransform(ResponseInterface $response, ?array $headerMap): bool
    {
        $lines = $headerMap !== null
            ? ($headerMap['cache-control']['values'] ?? [])
            : $response->getHeader('Cache-Control');

        foreach ($lines as $line) {
            if (\stripos($line, 'no-transform') === false) {
                continue;
            }

            foreach (\explode(',', $line) as $directive) {
                $equals = \strpos($directive, '=');
                $name = \strtolower(\trim($equals === false ? $directive : \substr($directive, 0, $equals)));

                if ($name === 'no-transform') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, array{name: string, values: list<string>}> $headers
     * @return array<string, array{name: string, values: list<string>}>
     */
    private static function updatedHeaderMap(
        array $headers,
        CompressionAlgorithm $algorithm,
        CompressionOptions $options,
        ?string $contentLength,
        bool $buffered,
    ): array {
        $headers['content-encoding'] = ['name' => 'Content-Encoding', 'values' => [$algorithm->token()]];

        if ($options->addVary) {
            $lines = $headers['vary']['values'] ?? [];

            if ($lines === []) {
                $headers['vary'] = ['name' => 'Vary', 'values' => ['Accept-Encoding']];
            } else {
                $tokens = [];
                $seen = [];

                foreach ($lines as $line) {
                    foreach (\explode(',', $line) as $part) {
                        $token = \trim($part);

                        if ($token === '') {
                            continue;
                        }

                        $lower = \strtolower($token);

                        if (isset($seen[$lower])) {
                            continue;
                        }

                        $seen[$lower] = true;
                        $tokens[] = $token;
                    }
                }

                if (isset($seen['*'])) {
                    $headers['vary'] = ['name' => 'Vary', 'values' => ['*']];
                } else {
                    if (!isset($seen['accept-encoding'])) {
                        $tokens[] = 'Accept-Encoding';
                    }

                    $headers['vary'] = ['name' => 'Vary', 'values' => [\implode(', ', $tokens)]];
                }
            }
        }

        if ($options->weakEtag && isset($headers['etag'])) {
            $values = [];
            $changed = false;

            foreach ($headers['etag']['values'] as $value) {
                $trimmed = \trim($value);

                if ($trimmed !== '' && !\str_starts_with($trimmed, 'W/') && \str_starts_with($trimmed, '"')) {
                    $values[] = 'W/' . $trimmed;
                    $changed = true;
                } else {
                    $values[] = $value;
                }
            }

            if ($changed) {
                $headers['etag'] = ['name' => 'ETag', 'values' => $values];
            }
        }

        if ($buffered) {
            unset($headers['transfer-encoding']);
            $headers['content-length'] = ['name' => 'Content-Length', 'values' => [(string) $contentLength]];
        } else {
            unset($headers['content-length']);
        }

        return $headers;
    }

    private static function withHeaders(
        ResponseInterface $response,
        CompressionAlgorithm $algorithm,
        CompressionOptions $options,
    ): ResponseInterface {
        $updated = $response->withHeader('Content-Encoding', $algorithm->token());

        if ($options->addVary) {
            $updated = self::withVaryAcceptEncoding($updated);
        }

        if ($options->weakEtag) {
            $updated = self::weakenEtag($updated);
        }

        return $updated;
    }

    private static function withStreamingHeaders(
        ResponseInterface $response,
        CompressionAlgorithm $algorithm,
        CompressionOptions $options,
    ): ResponseInterface {
        $updated = self::withHeaders($response, $algorithm, $options);

        return $updated->withoutHeader('Content-Length');
    }

    private static function withVaryAcceptEncoding(ResponseInterface $response): ResponseInterface
    {
        $lines = $response->getHeader('Vary');

        if ($lines === []) {
            return $response->withHeader('Vary', 'Accept-Encoding');
        }

        $tokens = [];
        $seen = [];

        foreach ($lines as $line) {
            foreach (\explode(',', $line) as $part) {
                $token = \trim($part);

                if ($token === '') {
                    continue;
                }

                $lower = \strtolower($token);

                if (isset($seen[$lower])) {
                    continue;
                }

                $seen[$lower] = true;
                $tokens[] = $token;
            }
        }

        if (isset($seen['*'])) {
            return $response->withHeader('Vary', '*');
        }

        if (!isset($seen['accept-encoding'])) {
            $tokens[] = 'Accept-Encoding';
        }

        return $response->withHeader('Vary', \implode(', ', $tokens));
    }

    private static function weakenEtag(ResponseInterface $response): ResponseInterface
    {
        if (!$response->hasHeader('ETag')) {
            return $response;
        }

        $values = [];
        $changed = false;

        foreach ($response->getHeader('ETag') as $value) {
            $trimmed = \trim($value);

            if ($trimmed !== '' && !\str_starts_with($trimmed, 'W/') && \str_starts_with($trimmed, '"')) {
                $values[] = 'W/' . $trimmed;
                $changed = true;
            } else {
                $values[] = $value;
            }
        }

        if (!$changed) {
            return $response;
        }

        return $response->withHeader('ETag', $values);
    }
}
