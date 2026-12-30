<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Http\Client\HttpClientOptions;

final class Http1ResponseReader
{
    private const string TOKEN_CHARS = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    public function __construct(
        private readonly HttpClientOptions $options,
    ) {
    }

    public function readHead(
        Connection $connection,
        string $method,
        ?int $deadline,
        bool $allow101 = false,
    ): Http1ResponseHead {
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
            $connectionClose = $parsedHeaders['connectionClose'];

            if ($transferEncoding !== null && $contentLength !== null) {
                throw new ProtocolException('Response contains both Transfer-Encoding and Content-Length headers');
            }

            if ($status < 200) {
                if ($allow101 && $status === 101) {
                    return new Http1ResponseHead(
                        101,
                        $version,
                        $reason,
                        $headers,
                        Http1ResponseHead::BODY_NONE,
                        null,
                        $connectionClose,
                    );
                }

                continue;
            }

            break;
        }

        $hasBody = strcasecmp($method, 'HEAD') !== 0 && $status !== 204 && $status !== 304;
        $mode = Http1ResponseHead::BODY_NONE;
        $parsedLength = null;

        if ($hasBody) {
            if ($transferEncoding !== null) {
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

                $mode = Http1ResponseHead::BODY_CHUNKED;
            } elseif ($contentLength !== null) {
                $parsedLength = $this->parseContentLength($contentLength);

                if ($parsedLength > $this->options->maxResponseBytes) {
                    throw new ProtocolException('Response body size limit exceeded');
                }

                $mode = Http1ResponseHead::BODY_LENGTH;
            } else {
                $mode = Http1ResponseHead::BODY_CLOSE;
            }
        }

        return new Http1ResponseHead(
            $status,
            $version,
            $reason,
            $headers,
            $mode,
            $parsedLength,
            $connectionClose,
        );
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
            || $statusLine[0] !== 'H'
            || $statusLine[1] !== 'T'
            || $statusLine[2] !== 'T'
            || $statusLine[3] !== 'P'
            || $statusLine[4] !== '/'
            || $statusLine[5] !== '1'
            || $statusLine[6] !== '.'
            || ($statusLine[7] !== '0' && $statusLine[7] !== '1')
            || $statusLine[8] !== ' '
            || ($length > 12 && $statusLine[12] !== ' ')
            || $statusLine[9] < '0'
            || $statusLine[9] > '9'
            || $statusLine[10] < '0'
            || $statusLine[10] > '9'
            || $statusLine[11] < '0'
            || $statusLine[11] > '9'
        ) {
            throw new ProtocolException('Malformed HTTP status line');
        }

        $version = '1.' . $statusLine[7];
        $status = (int) substr($statusLine, 9, 3);

        if ($status < 100 || $status > 599) {
            throw new ProtocolException('Invalid HTTP status code');
        }

        $reason = $length > 13 ? substr($statusLine, 13) : '';

        if (!HeaderValidator::isValidValue($reason)) {
            throw new ProtocolException('Invalid HTTP reason phrase');
        }

        return [
            'version' => $version,
            'status' => $status,
            'reason' => $reason,
        ];
    }

    /**
     * @return array{
     *     headers: array<string, list<string>>,
     *     transferEncoding: ?list<string>,
     *     contentLength: ?list<string>,
     *     connectionClose: bool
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
        $connectionClose = false;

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

            if (!HeaderValidator::isValidValue($value)) {
                throw new ProtocolException('Invalid response header value');
            }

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
            } elseif ($lower === 'connection' && !$connectionClose) {
                $connectionClose = self::hasToken($value, 'close');
            }
        }

        return [
            'headers' => $headers,
            'transferEncoding' => $transferEncoding,
            'contentLength' => $contentLength,
            'connectionClose' => $connectionClose,
        ];
    }

    private static function hasToken(string $value, string $token): bool
    {
        foreach (explode(',', $value) as $part) {
            if (strtolower(trim($part)) === $token) {
                return true;
            }
        }

        return false;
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
}
