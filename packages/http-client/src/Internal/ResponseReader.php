<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Http\Client\HttpClientOptions;

final class ResponseReader
{
    private const TOKEN_CHARS = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    public function __construct(
        private readonly HttpClientOptions $options,
    ) {
    }

    public function read(Connection $connection, string $method, ?int $deadline): ParsedResponse
    {
        $headerBytes = 0;
        $maxHeaderBytes = $this->options->maxHeaderBytes;

        while (true) {
            $statusLine = $this->readStatusLine($connection, $deadline, $maxHeaderBytes, $headerBytes);
            $version = $statusLine['version'];
            $status = $statusLine['status'];
            $reason = $statusLine['reason'];
            $parsedHeaders = $this->readHeaders($connection, $deadline, $maxHeaderBytes, $headerBytes);
            $headers = $parsedHeaders['headers'];
            $transferEncoding = $parsedHeaders['transferEncoding'];
            $contentLength = $parsedHeaders['contentLength'];

            if ($transferEncoding !== null && $contentLength !== null) {
                throw new ProtocolException('Response contains both Transfer-Encoding and Content-Length headers');
            }

            if ($status < 200) {
                continue;
            }

            break;
        }

        $hasBody = strtoupper($method) !== 'HEAD' && $status !== 204 && $status !== 304;
        $body = '';
        $bounded = true;
        $extra = false;

        if (!$hasBody) {
            $extra = $connection->hasBufferedData();
        } elseif ($transferEncoding !== null) {
            if (count($transferEncoding) === 1 && strtolower(trim($transferEncoding[0])) === 'chunked') {
                $body = $this->readChunked($connection, $deadline);
                $bounded = true;
            } else {
                $tokens = [];

                foreach ($transferEncoding as $line) {
                    foreach (explode(',', $line) as $part) {
                        $token = strtolower(trim($part));

                        if ($token !== '') {
                            $tokens[] = $token;
                        }
                    }
                }

                if ($tokens !== ['chunked']) {
                    throw new ProtocolException('Unsupported response Transfer-Encoding');
                }

                $body = $this->readChunked($connection, $deadline);
                $bounded = true;
            }
        } elseif ($contentLength !== null) {
            $size = $this->parseContentLength($contentLength);

            if ($size > $this->options->maxResponseBytes) {
                throw new ProtocolException('Response body size limit exceeded');
            }

            $body = $connection->readExact($size, $deadline);

            if ($connection->hasBufferedData()) {
                $extra = true;
            }

            $bounded = true;
        } else {
            $body = $connection->readUntilEof($deadline, $this->options->maxResponseBytes);
            $bounded = false;
        }

        return new ParsedResponse($status, $version, $reason, $headers, $body, $bounded, $extra);
    }

    /**
     * @return array{version: string, status: int, reason: string}
     */
    private function readStatusLine(
        Connection $connection,
        ?int $deadline,
        int $maxHeaderBytes,
        int &$headerBytes,
    ): array {
        $statusLine = $connection->readLine($deadline, $maxHeaderBytes + 1);

        if ($statusLine === null) {
            throw new TransportException('Connection closed before response status line');
        }

        $headerBytes += strlen($statusLine) + 2;

        if ($headerBytes > $maxHeaderBytes) {
            throw new ProtocolException('Response header size limit exceeded');
        }

        $length = strlen($statusLine);

        if (
            $length < 12
            || !str_starts_with($statusLine, 'HTTP/1.')
            || ($statusLine[7] !== '0' && $statusLine[7] !== '1')
            || $statusLine[8] !== ' '
            || ($length > 12 && $statusLine[12] !== ' ')
            || !ctype_digit(substr($statusLine, 9, 3))
        ) {
            throw new ProtocolException('Malformed HTTP status line');
        }

        $version = '1.' . $statusLine[7];
        $status = (int) substr($statusLine, 9, 3);

        if ($status < 100 || $status > 599) {
            throw new ProtocolException('Invalid HTTP status code');
        }

        return [
            'version' => $version,
            'status' => $status,
            'reason' => $length > 13 ? substr($statusLine, 13) : '',
        ];
    }

    /**
     * @return array{
     *     headers: array<string, list<string>>,
     *     transferEncoding: ?list<string>,
     *     contentLength: ?list<string>
     * }
     */
    private function readHeaders(
        Connection $connection,
        ?int $deadline,
        int $maxHeaderBytes,
        int &$headerBytes,
    ): array {
        $headers = [];
        $index = [];
        $transferEncoding = null;
        $contentLength = null;

        while (true) {
            $line = $connection->readLine($deadline, $maxHeaderBytes + 1);

            if ($line === null) {
                throw new TransportException('Connection closed while reading response headers');
            }

            $headerBytes += strlen($line) + 2;

            if ($headerBytes > $maxHeaderBytes) {
                throw new ProtocolException('Response header size limit exceeded');
            }

            if ($line === '') {
                break;
            }

            $first = $line[0];

            if ($first === ' ' || $first === "\t") {
                throw new ProtocolException('Obsolete header folding is not supported');
            }

            $colon = strpos($line, ':');

            if ($colon === false || $colon === 0) {
                throw new ProtocolException('Malformed response header');
            }

            $name = substr($line, 0, $colon);

            if (strspn($name, self::TOKEN_CHARS) !== strlen($name)) {
                throw new ProtocolException('Invalid response header name');
            }

            $value = trim(substr($line, $colon + 1), " \t");
            $lower = strtolower($name);

            if (isset($index[$lower])) {
                $headers[$index[$lower]][] = $value;
            } else {
                $index[$lower] = $name;
                $headers[$name] = [$value];
            }

            if ($lower === 'transfer-encoding') {
                $transferEncoding ??= [];
                $transferEncoding[] = $value;
            } elseif ($lower === 'content-length') {
                $contentLength ??= [];
                $contentLength[] = $value;
            }
        }

        return [
            'headers' => $headers,
            'transferEncoding' => $transferEncoding,
            'contentLength' => $contentLength,
        ];
    }

    /**
     * @param list<string> $lines
     */
    private function parseContentLength(array $lines): int
    {
        if (count($lines) === 1) {
            $value = trim($lines[0]);

            if ($value !== '' && ctype_digit($value)) {
                if (strlen($value) > 15) {
                    throw new ProtocolException('Response body size limit exceeded');
                }

                return (int) $value;
            }
        }

        $values = [];

        foreach ($lines as $line) {
            foreach (explode(',', $line) as $part) {
                $value = trim($part);

                if ($value === '' || !ctype_digit($value)) {
                    throw new ProtocolException('Invalid Content-Length header');
                }

                $values[] = $value;
            }
        }

        $unique = array_values(array_unique($values));

        if (count($unique) !== 1) {
            throw new ProtocolException('Conflicting Content-Length headers');
        }

        $value = $unique[0];

        if (strlen($value) > 15) {
            throw new ProtocolException('Response body size limit exceeded');
        }

        return (int) $value;
    }

    private function readChunked(Connection $connection, ?int $deadline): string
    {
        $body = '';

        while (true) {
            $line = $connection->readLine($deadline, $this->options->maxHeaderBytes + 1);

            if ($line === null) {
                throw new TransportException('Connection closed while reading chunked body');
            }

            $semicolon = strpos($line, ';');
            $sizePart = trim($semicolon === false ? $line : substr($line, 0, $semicolon));

            if ($sizePart === '' || !ctype_xdigit($sizePart)) {
                throw new ProtocolException('Malformed chunk size');
            }

            if (strlen($sizePart) > 12) {
                throw new ProtocolException('Response body size limit exceeded');
            }

            $size = (int) hexdec($sizePart);

            if ($size === 0) {
                $this->skipTrailers($connection, $deadline);
                break;
            }

            if ($size > $this->options->maxResponseBytes - strlen($body)) {
                throw new ProtocolException('Response body size limit exceeded');
            }

            $chunk = $connection->readExact($size, $deadline);
            $terminator = $connection->readExact(2, $deadline);

            if ($terminator !== "\r\n") {
                throw new ProtocolException('Malformed chunk terminator');
            }

            $body .= $chunk;
        }

        return $body;
    }

    private function skipTrailers(Connection $connection, ?int $deadline): void
    {
        $trailerBytes = 0;

        while (true) {
            $line = $connection->readLine($deadline, $this->options->maxHeaderBytes + 1);

            if ($line === null) {
                throw new TransportException('Connection closed while reading chunked trailers');
            }

            if ($line === '') {
                return;
            }

            $trailerBytes += strlen($line) + 2;

            if ($trailerBytes > $this->options->maxHeaderBytes) {
                throw new ProtocolException('Response trailer size limit exceeded');
            }
        }
    }
}
