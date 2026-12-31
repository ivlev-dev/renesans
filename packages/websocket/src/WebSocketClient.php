<?php

declare(strict_types=1);

namespace Renesans\WebSocket;

use Renesans\Coroutine\Coroutine;
use Renesans\WebSocket\Exception\HandshakeException;
use Renesans\WebSocket\Exception\TimeoutException;
use Renesans\WebSocket\Internal\Handshake;
use Renesans\WebSocket\Internal\Io;
use Renesans\WebSocket\Internal\StreamTransport;

use function Renesans\Coroutine\streamIsEof;

final class WebSocketClient
{
    private const MAX_HEADER_BYTES = 65536;
    private const TOKEN_PATTERN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/';

    /**
     * @param array<string, string|list<string>> $headers
     * @throws HandshakeException
     */
    public static function connect(
        string $url,
        array $headers = [],
        ?WebSocketOptions $options = null,
        ?float $timeout = null,
    ): WebSocketConnection {
        if (Coroutine::getCurrent() === null) {
            throw new \LogicException('WebSocketClient::connect() must be called inside a coroutine');
        }

        if ($timeout !== null && (!\is_finite($timeout) || $timeout < 0.0)) {
            throw new \InvalidArgumentException('Timeout must be a finite non-negative number');
        }

        $options ??= new WebSocketOptions();
        $parts = \parse_url($url);

        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new HandshakeException('Invalid WebSocket URL: ' . $url);
        }

        $scheme = \strtolower($parts['scheme']);

        if ($scheme !== 'ws' && $scheme !== 'wss') {
            throw new HandshakeException('Unsupported WebSocket URL scheme: ' . $scheme);
        }

        $isTls = $scheme === 'wss';
        $host = $parts['host'];
        $defaultPort = $isTls ? 443 : 80;
        $port = isset($parts['port']) ? (int) $parts['port'] : $defaultPort;

        if ($port < 1) {
            throw new HandshakeException('Invalid WebSocket port: ' . $port);
        }

        $connectHost = \str_contains($host, ':') && !\str_starts_with($host, '[')
            ? '[' . $host . ']'
            : $host;

        $path = $parts['path'] ?? '/';

        if ($path === '') {
            $path = '/';
        }

        if (isset($parts['query']) && $parts['query'] !== '') {
            $path .= '?' . $parts['query'];
        }

        if ($path[0] !== '/' || \preg_match('/[\x00-\x20\x7F#]/', $path) === 1) {
            throw new HandshakeException('Invalid WebSocket URL path');
        }

        $hostHeader = $host . ($port === $defaultPort ? '' : ':' . $port);
        $key = \base64_encode(\random_bytes(16));
        [$request, $offeredProtocols] = self::buildRequest($hostHeader, $path, $key, $headers, $options);

        $deadline = $timeout === null || $timeout === 0.0
            ? null
            : (int) (\hrtime(true) + (int) ($timeout * 1_000_000_000));

        $errno = 0;
        $errstr = '';
        $context = \stream_context_create($isTls ? ['ssl' => self::sslOptions($host, $options)] : []);
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $stream = @\stream_socket_client(
            'tcp://' . $connectHost . ':' . $port,
            $errno,
            $errstr,
            0.0,
            \STREAM_CLIENT_CONNECT | \STREAM_CLIENT_ASYNC_CONNECT,
            $context,
        );

        if ($stream === false) {
            throw new HandshakeException(
                \sprintf('Failed to connect to %s:%d: [%d] %s', $host, $port, $errno, $errstr),
            );
        }

        \stream_set_blocking($stream, false);

        try {
            self::awaitWritable($stream, $deadline);

            if ($isTls) {
                self::enableTls($stream, $deadline);
            }

            self::writeAll($stream, $request, $deadline);

            [$headerBlock, $remainder] = self::readResponseHeaders($stream, $deadline);
            $responseHeaders = self::parseResponseHeaders($headerBlock);
            $selected = self::validateResponse($responseHeaders, $key, $offeredProtocols);

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $peerName = @\stream_socket_get_name($stream, true);
            $remoteAddress = \is_string($peerName) && $peerName !== '' ? $peerName : $hostHeader;
            $transport = new StreamTransport($stream, $remoteAddress);
            $stream = null;

            return new WebSocketConnection(
                $transport,
                true,
                $options,
                $remainder,
                null,
                $selected,
            );
        } catch (HandshakeException $error) {
            if (\is_resource($stream)) {
                \fclose($stream);
            }

            throw $error;
        } catch (\Throwable $error) {
            if (\is_resource($stream)) {
                \fclose($stream);
            }

            throw new HandshakeException('WebSocket handshake failed: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @return array{string, list<string>}
     */
    private static function buildRequest(
        string $hostHeader,
        string $path,
        string $key,
        array $headers,
        WebSocketOptions $options,
    ): array {
        $ordered = [
            'host' => ['Host', [$hostHeader]],
            'upgrade' => ['Upgrade', ['websocket']],
            'connection' => ['Connection', ['Upgrade']],
            'sec-websocket-key' => ['Sec-WebSocket-Key', [$key]],
            'sec-websocket-version' => ['Sec-WebSocket-Version', ['13']],
        ];

        foreach ($headers as $name => $value) {
            if (\preg_match(self::TOKEN_PATTERN, $name) !== 1) {
                throw new HandshakeException('Invalid HTTP header name');
            }

            if (\is_array($value)) {
                $values = [];

                foreach ($value as $item) {
                    if (!self::isString($item)) {
                        throw new HandshakeException('HTTP header value must be a string or list of strings');
                    }

                    self::assertValidHeaderValue($item);
                    $values[] = $item;
                }
            } elseif (\is_string($value)) {
                self::assertValidHeaderValue($value);
                $values = [$value];
            } else {
                throw new HandshakeException('HTTP header value must be a string or list of strings');
            }

            $ordered[\strtolower($name)] = [$name, $values];
        }

        if (!isset($ordered['sec-websocket-protocol']) && $options->subprotocols !== []) {
            $ordered['sec-websocket-protocol'] = [
                'Sec-WebSocket-Protocol',
                [\implode(', ', $options->subprotocols)],
            ];
        }

        $offered = isset($ordered['sec-websocket-protocol'])
            ? Handshake::protocols($ordered['sec-websocket-protocol'][1])
            : [];

        $request = 'GET ' . $path . " HTTP/1.1\r\n";

        foreach ($ordered as [$name, $values]) {
            foreach ($values as $value) {
                $request .= $name . ': ' . $value . "\r\n";
            }
        }

        return [$request . "\r\n", $offered];
    }

    private static function isString(mixed $value): bool
    {
        return \is_string($value);
    }

    private static function assertValidHeaderValue(string $value): void
    {
        if (\str_contains($value, "\r") || \str_contains($value, "\n")) {
            throw new HandshakeException('HTTP header value must not contain CR or LF');
        }

        $length = \strlen($value);

        if ($length > 0) {
            $first = $value[0];
            $last = $value[$length - 1];

            if ($first === ' ' || $first === "\t" || $last === ' ' || $last === "\t") {
                throw new HandshakeException('HTTP header value must not have leading or trailing whitespace');
            }
        }

        if (\preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
            throw new HandshakeException('HTTP header value must not contain control characters');
        }
    }


    /**
     * @return array<string, mixed>
     */
    private static function sslOptions(string $host, WebSocketOptions $options): array
    {
        $peerName = $options->tlsPeerName ?? \trim($host, '[]');
        $verifyPeer = $options->tlsVerifyPeer;
        $ssl = [
            'verify_peer' => $verifyPeer,
            'verify_peer_name' => $verifyPeer && $options->tlsVerifyPeerName,
            'allow_self_signed' => $options->tlsAllowSelfSigned,
            'peer_name' => $peerName,
            'SNI_enabled' => true,
            'capture_peer_cert' => true,
        ];

        if ($options->tlsCaFile !== null) {
            $ssl['cafile'] = $options->tlsCaFile;
        }

        return $ssl;
    }

    private static function enableTls(mixed $stream, ?int $deadline): void
    {
        if (!\is_resource($stream)) {
            throw new HandshakeException('Connection closed during TLS handshake');
        }

        $method = \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

        while (true) {
            if (!\is_resource($stream)) {
                throw new HandshakeException('Connection closed during TLS handshake');
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $result = @\stream_socket_enable_crypto($stream, true, $method);

            if ($result === true) {
                return;
            }

            if ($result === false) {
                $errors = [];

                while (($error = \openssl_error_string()) !== false) {
                    $errors[] = $error;
                }

                $message = 'WebSocket TLS handshake failed';

                if ($errors !== []) {
                    $message .= ': ' . \implode('; ', \array_slice($errors, -3));
                }

                throw new HandshakeException($message);
            }

            try {
                Io::await(true, $stream, self::remaining($deadline), 'WebSocket TLS handshake timed out');
            } catch (TimeoutException $error) {
                throw new HandshakeException('WebSocket TLS handshake timed out', 0, $error);
            }
        }
    }

    private static function awaitWritable(mixed $stream, ?int $deadline): void
    {
        try {
            Io::await(false, $stream, self::remaining($deadline), 'WebSocket handshake timed out');
        } catch (TimeoutException $error) {
            throw new HandshakeException('WebSocket handshake timed out', 0, $error);
        } catch (\Throwable $error) {
            throw new HandshakeException('Failed to connect: ' . $error->getMessage(), 0, $error);
        }
    }

    private static function writeAll(mixed $stream, string $data, ?int $deadline): void
    {
        $offset = 0;
        $total = \strlen($data);

        while ($offset < $total) {
            if (!\is_resource($stream)) {
                throw new HandshakeException('Connection closed during handshake');
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @\fwrite($stream, \substr($data, $offset, 65536));

            if ($written === false) {
                throw new HandshakeException('Failed to write handshake request');
            }

            if ($written > 0) {
                $offset += $written;

                continue;
            }

            // feof() здесь оставлен намеренно: write-путь должен активно проверить
            // liveness закрытого peer'а до перехода в awaitWritable.
            if (\feof($stream)) {
                throw new HandshakeException('Connection closed during handshake');
            }

            try {
                Io::await(false, $stream, self::remaining($deadline), 'WebSocket handshake timed out');
            } catch (TimeoutException $error) {
                throw new HandshakeException('WebSocket handshake timed out', 0, $error);
            }
        }
    }

    /**
     * @return array{string, string}
     */
    private static function readResponseHeaders(mixed $stream, ?int $deadline): array
    {
        $buffer = '';

        while (true) {
            $position = \strpos($buffer, "\r\n\r\n");

            if ($position !== false) {
                if ($position + 4 > self::MAX_HEADER_BYTES) {
                    throw new HandshakeException('WebSocket handshake response headers are too large');
                }

                return [
                    \substr($buffer, 0, $position),
                    \substr($buffer, $position + 4),
                ];
            }

            if (\strlen($buffer) > self::MAX_HEADER_BYTES) {
                throw new HandshakeException('WebSocket handshake response headers are too large');
            }

            if (!\is_resource($stream)) {
                throw new HandshakeException('Connection closed during handshake');
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $chunk = @\fread($stream, 8192);

            if ($chunk === false) {
                throw new HandshakeException('Failed to read handshake response');
            }

            if ($chunk !== '') {
                $buffer .= $chunk;

                continue;
            }

            if (streamIsEof($stream)) {
                throw new HandshakeException('Connection closed before handshake response was complete');
            }

            try {
                Io::await(true, $stream, self::remaining($deadline), 'WebSocket handshake timed out');
            } catch (TimeoutException $error) {
                throw new HandshakeException('WebSocket handshake timed out', 0, $error);
            }
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private static function parseResponseHeaders(string $headerBlock): array
    {
        $lines = \explode("\r\n", $headerBlock);
        $statusLine = \array_shift($lines);

        if (\preg_match('/^HTTP\/(\d+\.\d+)\s+(\d{3})(?:\s+(.*))?$/', $statusLine, $matches) !== 1) {
            throw new HandshakeException('Malformed HTTP status line in handshake response');
        }

        $version = $matches[1];
        $status = (int) $matches[2];

        if ($version !== '1.1') {
            throw new HandshakeException('WebSocket handshake response must use HTTP/1.1');
        }

        if ($status !== 101) {
            throw new HandshakeException(\sprintf('WebSocket handshake rejected with HTTP status %d', $status));
        }

        /** @var array<string, list<string>> $headers */
        $headers = [];

        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }

            if ($line[0] === ' ' || $line[0] === "\t") {
                throw new HandshakeException('Obsolete header line folding is not supported');
            }

            $colon = \strpos($line, ':');

            if ($colon === false) {
                throw new HandshakeException('Malformed header line in handshake response');
            }

            $name = \strtolower(\trim(\substr($line, 0, $colon)));
            $value = \trim(\substr($line, $colon + 1));

            if ($name === '' || \preg_match(self::TOKEN_PATTERN, $name) !== 1) {
                throw new HandshakeException('Invalid header name in handshake response');
            }

            $headers[$name][] = $value;
        }

        return $headers;
    }

    /**
     * @param array<string, list<string>> $responseHeaders
     * @param list<string> $offered
     */
    private static function validateResponse(array $responseHeaders, string $key, array $offered): ?string
    {
        if (!Handshake::hasToken($responseHeaders['upgrade'] ?? [], 'websocket')) {
            throw new HandshakeException('Handshake response is missing a valid Upgrade header');
        }

        if (!Handshake::hasToken($responseHeaders['connection'] ?? [], 'upgrade')) {
            throw new HandshakeException('Handshake response is missing a valid Connection header');
        }

        $accept = isset($responseHeaders['sec-websocket-accept'][0])
            ? \trim($responseHeaders['sec-websocket-accept'][0])
            : null;
        $expected = Handshake::acceptKey($key);

        if ($accept === null || !\hash_equals($expected, $accept)) {
            throw new HandshakeException('Handshake response has an invalid Sec-WebSocket-Accept header');
        }

        if (isset($responseHeaders['sec-websocket-extensions'])) {
            throw new HandshakeException('Handshake response contains unsupported Sec-WebSocket-Extensions');
        }

        $protocolValues = $responseHeaders['sec-websocket-protocol'] ?? [];

        if ($protocolValues === []) {
            return null;
        }

        $selected = Handshake::protocols($protocolValues);

        if (\count($selected) !== 1) {
            throw new HandshakeException('Handshake response has an invalid Sec-WebSocket-Protocol header');
        }

        if (!\in_array($selected[0], $offered, true)) {
            throw new HandshakeException('Server selected a subprotocol that was not requested');
        }

        return $selected[0];
    }

    private static function remaining(?int $deadline): ?float
    {
        if ($deadline === null) {
            return null;
        }

        return ($deadline - \hrtime(true)) / 1_000_000_000;
    }
}
