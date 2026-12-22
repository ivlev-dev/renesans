<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Http2\ErrorCode;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\WebTransport\WebTransportCapsule;

/**
 * WebTransport-over-HTTP/2 transport adapter backed by a real HTTP/2 wire
 * connection (Http2Connection) over a duplex byte transport.
 *
 * It implements StreamTransport/DatagramTransport for Http2WebTransportSession:
 * the session CONNECT stream is an HTTP/2 extended CONNECT stream, each
 * WebTransport stream is a separate HTTP/2 stream carrying HEADERS identifying
 * its session, and HTTP/2 DATA/RST_STREAM/GOAWAY/WINDOW_UPDATE map to stream
 * payload, reset, connection close and flow control. Datagrams use RFC 9297
 * DATAGRAM capsules carried on the session CONNECT stream.
 */
final class Http2WebTransportAdapter implements StreamTransport, DatagramTransport, SessionAwareTransport
{
    public const string HEADER_SESSION_ID = 'wt-session-id';

    public const string HEADER_STREAM_TYPE = 'wt-stream-type';

    private const int MAX_PENDING_CONNECT_REQUESTS = 256;

    private const int MAX_REQUEST_HEADERS = 512;

    private const int MAX_PENDING_SESSION_HEADERS = 256;

    /** @var array<int, Http2WebTransportSession> */
    private array $sessions = [];

    /** @var array<int, list<array{0: string, 1: string}>> */
    private array $requestHeaders = [];

    /** @var array<int, int> */
    private array $streamSessions = [];

    /** @var list<callable(int, list<array{0: string, 1: string}>): void> */
    private array $connectListeners = [];

    /** @var array<int, list<array{0: string, 1: string}>> */
    private array $pendingConnectRequests = [];

    /** @var array<int, array{headers: list<array{0: string, 1: string}>, endStream: bool}> */
    private array $pendingSessionHeaders = [];

    public function __construct(
        private readonly Http2Connection $connection,
        private readonly int $maxSessions = 256,
    ) {
        $connection->onHeaders($this->handleHeadersReceived(...));
        $connection->onData($this->handleDataReceived(...));
        $connection->onReset($this->handleResetReceived(...));
        $connection->onGoAway($this->handleGoAwayReceived(...));
        $connection->onClose($this->handleConnectionClosed(...));
        $connection->onStreamClosed($this->handleStreamClosed(...));
    }

    public function connection(): Http2Connection
    {
        return $this->connection;
    }

    public function pump(): bool
    {
        return $this->connection->pump();
    }

    /**
     * @param callable(int, list<array{0: string, 1: string}>): void $listener
     */
    public function onConnectRequest(callable $listener): self
    {
        $this->connectListeners[] = $listener;

        if ($this->pendingConnectRequests !== []) {
            $pending = $this->pendingConnectRequests;
            $this->pendingConnectRequests = [];

            foreach ($pending as $streamId => $headers) {
                $listener($streamId, $headers);
            }
        }

        return $this;
    }

    /**
     * @return array<int, Http2WebTransportSession>
     */
    public function sessions(): array
    {
        return $this->sessions;
    }

    public function session(int $sessionId): ?Http2WebTransportSession
    {
        return $this->sessions[$sessionId] ?? null;
    }

    /**
     * @return list<array{0: string, 1: string}>|null
     */
    public function connectRequestHeaders(int $streamId): ?array
    {
        return $this->requestHeaders[$streamId] ?? null;
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public function openSession(
        string $authority,
        string $path,
        array $headers = [],
        int $initialMaxData = 1_048_576,
        int $initialMaxStreamsBidi = 100,
        int $initialMaxStreamsUni = 100,
    ): Http2WebTransportSession {
        if (\count($this->sessions) >= $this->maxSessions) {
            throw new Http3Exception('HTTP/2 WebTransport session limit reached');
        }

        return Http2WebTransportSession::openClient(
            $this,
            $authority,
            $path,
            $headers,
            $initialMaxData,
            $initialMaxStreamsBidi,
            $initialMaxStreamsUni,
        );
    }

    /**
     * @param array<string|int, mixed> $responseHeaders
     */
    public function acceptSession(
        int $streamId,
        array $responseHeaders = [],
        int $status = 200,
        int $initialMaxData = 1_048_576,
        int $initialMaxStreamsBidi = 100,
        int $initialMaxStreamsUni = 100,
    ): Http2WebTransportSession {
        $headers = $this->requestHeaders[$streamId] ?? null;

        if ($headers === null) {
            throw new Http3Exception('No pending extended CONNECT request for HTTP/2 stream ' . $streamId);
        }

        if (isset($this->sessions[$streamId])) {
            throw new Http3Exception('WebTransport session is already bound to HTTP/2 stream ' . $streamId);
        }

        if (\count($this->sessions) >= $this->maxSessions) {
            throw new Http3Exception('HTTP/2 WebTransport session limit reached');
        }

        unset($this->pendingConnectRequests[$streamId]);

        return Http2WebTransportSession::acceptServer(
            $this,
            $streamId,
            $headers,
            $responseHeaders,
            $status,
            $initialMaxData,
            $initialMaxStreamsBidi,
            $initialMaxStreamsUni,
        );
    }

    /**
     * Rejects an extended CONNECT request with a non-2xx response.
     *
     * @param array<string|int, mixed> $headers
     */
    public function rejectSession(int $streamId, int $status = 403, array $headers = []): void
    {
        if ($status >= 200 && $status < 300) {
            throw new Http3Exception('rejectSession() requires a non-2xx status');
        }

        $pairs = [[':status', (string) $status]];

        foreach (self::normalizeHeaders($headers) as $pair) {
            $pairs[] = $pair;
        }

        unset($this->pendingConnectRequests[$streamId], $this->requestHeaders[$streamId]);
        $this->connection->sendHeaders($streamId, $pairs, true);
    }

    public function bindSession(Http2WebTransportSession $session): void
    {
        if (\count($this->sessions) >= $this->maxSessions && !isset($this->sessions[$session->sessionId])) {
            throw new Http3Exception('HTTP/2 WebTransport session limit reached');
        }

        $sessionId = $session->sessionId;
        $this->sessions[$sessionId] = $session;
        $session->onClosed(function () use ($session, $sessionId): void {
            $childStreams = [];

            foreach ($this->streamSessions as $streamId => $mappedSessionId) {
                if ($mappedSessionId === $sessionId) {
                    $childStreams[] = $streamId;
                }
            }

            $this->forgetSession($sessionId);
            $this->connection->releaseStreamCredit($sessionId, \PHP_INT_MAX);

            if (!$this->connection->isClosed() && !$this->connection->isClosing()) {
                foreach ($childStreams as $childId) {
                    $this->connection->releaseStreamCredit($childId, \PHP_INT_MAX);
                    $session->handleStreamReset($childId, ErrorCode::CANCEL->value);
                    $this->resetRemoteStream($childId, ErrorCode::CANCEL);
                }

                $this->resetRemoteStream($sessionId, ErrorCode::CANCEL);
            }
        });

        if (!isset($this->pendingSessionHeaders[$sessionId])) {
            return;
        }

        $pending = $this->pendingSessionHeaders[$sessionId];
        unset($this->pendingSessionHeaders[$sessionId]);
        $session->handleResponseHeaders($pending['headers']);

        if ($pending['endStream'] && !$session->isClosed()) {
            $session->markRemoteClosed(null, 'HTTP/2 stream ended');
        }
    }

    public function openStream(int $sessionId, bool $bidirectional = true): int
    {
        if ($sessionId === 0) {
            return $this->connection->openStream();
        }

        if ($this->connection->isServer()) {
            throw new Http3Exception('Server-initiated WebTransport streams are not supported over HTTP/2');
        }

        $session = $this->sessions[$sessionId] ?? null;

        if ($session === null) {
            throw new Http3Exception('Unknown WebTransport session: ' . $sessionId);
        }

        $streamId = $this->connection->openStream();
        $this->streamSessions[$streamId] = $sessionId;

        try {
            $connectHeaders = $session->lastConnectHeaders();
            $headers = [
                [':method', 'CONNECT'],
                [':protocol', Http2WebTransportSession::PROTOCOL],
                [':scheme', self::headerValue($connectHeaders, ':scheme') ?? 'https'],
                [':authority', self::headerValue($connectHeaders, ':authority') ?? 'localhost'],
                [':path', self::headerValue($connectHeaders, ':path') ?? '/'],
                [self::HEADER_SESSION_ID, (string) $sessionId],
                [self::HEADER_STREAM_TYPE, $bidirectional ? 'bidi' : 'uni'],
            ];
            $this->connection->sendHeaders($streamId, $headers, false);
        } catch (Http2TransportException $error) {
            unset($this->streamSessions[$streamId]);

            throw $error;
        }

        return $streamId;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void
    {
        if (
            Http2WebTransportSession::isWebTransportConnect($headers)
            && self::headerValue($headers, self::HEADER_SESSION_ID) === null
        ) {
            $normalized = self::normalizeHeaders($headers);

            if (isset($this->requestHeaders[$streamId]) || \count($this->requestHeaders) < self::MAX_REQUEST_HEADERS) {
                $this->requestHeaders[$streamId] = $normalized;
            }
        }

        $this->connection->sendHeaders($streamId, $headers, $endStream);
    }

    public function sendData(int $sessionId, int $streamId, string $data, bool $fin = false): void
    {
        $this->connection->sendData($streamId, $data, $fin);
    }

    public function resetStream(int $sessionId, int $streamId, int $errorCode): void
    {
        $this->connection->resetStream($streamId, $errorCode);
    }

    public function releaseStreamCredit(int $streamId, int $bytes): void
    {
        $this->connection->releaseStreamCredit($streamId, $bytes);
    }

    public function sendDatagram(int $sessionId, string $payload): void
    {
        $capsule = CapsuleCodec::encode(new Capsule(WebTransportCapsule::DATAGRAM, $payload));
        $this->connection->sendData($sessionId, $capsule, false);
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function handleHeadersReceived(int $streamId, array $headers, bool $endStream, bool $newStream): void
    {
        if ($newStream) {
            $this->handleNewStreamHeaders($streamId, $headers, $endStream);

            return;
        }

        if (isset($this->sessions[$streamId]) && !isset($this->streamSessions[$streamId])) {
            $session = $this->sessions[$streamId];

            if (!$session->isEstablished()) {
                $session->handleResponseHeaders($headers);
            }

            if ($endStream && !$session->isClosed()) {
                $session->markRemoteClosed(null, 'HTTP/2 stream ended');
            }

            return;
        }

        if (isset($this->streamSessions[$streamId])) {
            $sessionId = $this->streamSessions[$streamId];
            $session = $this->sessions[$sessionId] ?? null;

            if ($session === null) {
                $this->forgetStreamState($streamId);

                return;
            }

            $status = $this->parseStatus($headers);

            if ($status === false) {
                $this->failChildStream($streamId, $session, ErrorCode::PROTOCOL_ERROR);

                return;
            }

            if ($status === 101) {
                $this->failChildStream($streamId, $session, ErrorCode::PROTOCOL_ERROR);

                return;
            }

            if ($status !== null && $status >= 100 && $status < 200) {
                return;
            }

            if ($status !== null && ($status < 200 || $status >= 300)) {
                $this->failChildStream($streamId, $session, ErrorCode::CANCEL);

                return;
            }

            if ($endStream) {
                try {
                    $session->receiveStreamData($streamId, '', true);
                } catch (Http3Exception) {
                    $this->failChildStream($streamId, $session, ErrorCode::CANCEL);
                }
            }

            return;
        }

        if (
            !isset($this->pendingSessionHeaders[$streamId])
            && \count($this->pendingSessionHeaders) >= self::MAX_PENDING_SESSION_HEADERS
        ) {
            $this->resetRemoteStream($streamId, ErrorCode::ENHANCE_YOUR_CALM);

            return;
        }

        $this->pendingSessionHeaders[$streamId] = [
            'headers' => $headers,
            'endStream' => $endStream,
        ];
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function handleNewStreamHeaders(int $streamId, array $headers, bool $endStream): void
    {
        $map = self::headerMap($headers);
        $sessionHeader = $map[self::HEADER_SESSION_ID] ?? null;

        if ($sessionHeader !== null) {
            if (!\ctype_digit($sessionHeader) || !Http2WebTransportSession::isWebTransportConnect($headers)) {
                $this->resetRemoteStream($streamId, ErrorCode::PROTOCOL_ERROR);

                return;
            }

            $sessionId = (int) $sessionHeader;
            $session = $this->sessions[$sessionId] ?? null;

            if ($session === null || $session->isClosed()) {
                $this->resetRemoteStream($streamId, ErrorCode::REFUSED_STREAM);

                return;
            }

            $bidirectional = ($map[self::HEADER_STREAM_TYPE] ?? 'bidi') !== 'uni';

            try {
                $session->assertCanAcceptRemoteStream($streamId);
            } catch (Http3Exception) {
                $this->resetRemoteStream($streamId, ErrorCode::REFUSED_STREAM);

                return;
            }

            $this->streamSessions[$streamId] = $sessionId;

            try {
                $this->connection->sendHeaders($streamId, [[':status', '200']], !$bidirectional);
                $session->acceptRemoteStream($streamId, $bidirectional, '', $endStream);
            } catch (Http3Exception) {
                unset($this->streamSessions[$streamId]);
                $this->resetRemoteStream($streamId, ErrorCode::REFUSED_STREAM);
            } catch (Http2TransportException) {
                unset($this->streamSessions[$streamId]);
            }

            return;
        }

        if (!Http2WebTransportSession::isWebTransportConnect($headers)) {
            try {
                $this->connection->sendHeaders($streamId, [[':status', '405']], true);
            } catch (Http2TransportException) {
                $this->resetRemoteStream($streamId, ErrorCode::PROTOCOL_ERROR);
            }

            return;
        }

        if (
            !isset($this->requestHeaders[$streamId])
            && \count($this->requestHeaders) >= self::MAX_REQUEST_HEADERS
        ) {
            $this->resetRemoteStream($streamId, ErrorCode::ENHANCE_YOUR_CALM);

            return;
        }

        $this->requestHeaders[$streamId] = $headers;

        if ($this->connectListeners === []) {
            if (
                !isset($this->pendingConnectRequests[$streamId])
                && \count($this->pendingConnectRequests) >= self::MAX_PENDING_CONNECT_REQUESTS
            ) {
                unset($this->requestHeaders[$streamId]);
                $this->resetRemoteStream($streamId, ErrorCode::REFUSED_STREAM);

                return;
            }

            $this->pendingConnectRequests[$streamId] = $headers;

            return;
        }

        foreach ($this->connectListeners as $listener) {
            $listener($streamId, $headers);
        }
    }

    private function handleDataReceived(int $streamId, string $data, bool $endStream): bool
    {
        if (isset($this->sessions[$streamId]) && !isset($this->streamSessions[$streamId])) {
            $session = $this->sessions[$streamId];

            try {
                $session->receiveCapsuleData($data);
            } catch (Http3Exception $error) {
                $session->markRemoteClosed(null, $error->getMessage());
                $this->resetLocalStream($streamId, ErrorCode::CANCEL->value);

                return true;
            }

            if ($endStream && !$session->isClosed()) {
                $session->markRemoteClosed(null, 'HTTP/2 stream ended');
            }

            return true;
        }

        $sessionId = $this->streamSessions[$streamId] ?? null;

        if ($sessionId === null) {
            return true;
        }

        $session = $this->sessions[$sessionId] ?? null;

        if ($session === null) {
            return true;
        }

        try {
            return $session->receiveStreamData($streamId, $data, $endStream);
        } catch (Http3Exception) {
            $session->handleStreamReset($streamId, ErrorCode::ENHANCE_YOUR_CALM->value);
            $this->resetRemoteStream($streamId, ErrorCode::ENHANCE_YOUR_CALM);

            return true;
        }
    }

    private function handleResetReceived(int $streamId, int $errorCode): void
    {
        if (isset($this->sessions[$streamId]) && !isset($this->streamSessions[$streamId])) {
            $session = $this->sessions[$streamId];

            if (!$session->isClosed()) {
                $session->markRemoteClosed($errorCode, 'HTTP/2 stream reset');
            }

            $this->forgetStreamState($streamId);

            return;
        }

        $sessionId = $this->streamSessions[$streamId] ?? null;

        if ($sessionId !== null) {
            $session = $this->sessions[$sessionId] ?? null;

            if ($session !== null) {
                $session->handleStreamReset($streamId, $errorCode);
            }
        }

        $this->forgetStreamState($streamId);
    }

    private function handleStreamClosed(int $streamId): void
    {
        $sessionId = $this->streamSessions[$streamId] ?? null;
        unset($this->streamSessions[$streamId]);

        if ($sessionId === null) {
            return;
        }

        $session = $this->sessions[$sessionId] ?? null;
        $session?->handleChildStreamClosed($streamId);
    }

    private function handleGoAwayReceived(int $lastStreamId, int $errorCode, string $debugData): void
    {
        if ($errorCode === ErrorCode::NO_ERROR->value) {
            return;
        }

        foreach ($this->sessions as $session) {
            if (!$session->isClosed()) {
                $session->markRemoteClosed($errorCode, 'HTTP/2 GOAWAY: ' . $debugData);
            }
        }
    }

    private function handleConnectionClosed(): void
    {
        foreach ($this->sessions as $session) {
            if (!$session->isClosed()) {
                $session->markRemoteClosed(null, 'HTTP/2 connection closed');
            }
        }

        $this->sessions = [];
        $this->requestHeaders = [];
        $this->streamSessions = [];
        $this->pendingConnectRequests = [];
        $this->pendingSessionHeaders = [];
    }

    private function failChildStream(int $streamId, Http2WebTransportSession $session, ErrorCode $errorCode): void
    {
        unset($this->streamSessions[$streamId]);
        $session->handleStreamReset($streamId, $errorCode->value);
        $this->resetRemoteStream($streamId, $errorCode);
    }

    private function forgetSession(int $sessionId): void
    {
        unset(
            $this->sessions[$sessionId],
            $this->requestHeaders[$sessionId],
            $this->pendingConnectRequests[$sessionId],
            $this->pendingSessionHeaders[$sessionId],
        );

        foreach ($this->streamSessions as $streamId => $mappedSessionId) {
            if ($mappedSessionId === $sessionId) {
                unset($this->streamSessions[$streamId]);
            }
        }
    }

    private function forgetStreamState(int $streamId): void
    {
        unset(
            $this->streamSessions[$streamId],
            $this->requestHeaders[$streamId],
            $this->pendingConnectRequests[$streamId],
            $this->pendingSessionHeaders[$streamId],
        );
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return int|null|false
     */
    private function parseStatus(array $headers): int|null|false
    {
        foreach ($headers as [$name, $value]) {
            if (\strtolower($name) !== ':status') {
                continue;
            }

            if (!\ctype_digit($value)) {
                return false;
            }

            return (int) $value;
        }

        return null;
    }

    private function resetRemoteStream(int $streamId, ErrorCode $errorCode): void
    {
        try {
            $this->connection->resetStream($streamId, $errorCode->value);
        } catch (Http2TransportException) {
        }
    }

    private function resetLocalStream(int $streamId, int $errorCode): void
    {
        try {
            $this->connection->resetStream($streamId, $errorCode);
        } catch (Http2TransportException) {
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private static function headerValue(array $headers, string $name): ?string
    {
        $map = self::headerMap($headers);

        return $map[\strtolower($name)] ?? null;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @return array<string, string>
     */
    private static function headerMap(array $headers): array
    {
        $map = [];

        foreach ($headers as $header) {
            $map[\strtolower($header[0])] = $header[1];
        }

        return $map;
    }

    /**
     * @param array<string|int, mixed> $headers
     * @return list<array{0: string, 1: string}>
     */
    private static function normalizeHeaders(array $headers): array
    {
        $result = [];

        if (\array_is_list($headers)) {
            foreach ($headers as $item) {
                if (!\is_array($item) || !isset($item[0], $item[1]) || !\is_string($item[0]) || !\is_string($item[1])) {
                    throw new Http3Exception('Invalid HTTP/2 header pair');
                }

                $result[] = [$item[0], $item[1]];
            }

            return $result;
        }

        foreach ($headers as $name => $value) {
            if (!\is_string($name)) {
                throw new Http3Exception('HTTP/2 header name must be a string');
            }

            if (\is_array($value)) {
                foreach ($value as $entry) {
                    if (!\is_string($entry)) {
                        throw new Http3Exception('HTTP/2 header value must be a string');
                    }

                    $result[] = [$name, $entry];
                }

                continue;
            }

            if (!\is_string($value)) {
                throw new Http3Exception('HTTP/2 header value must be a string');
            }

            $result[] = [$name, $value];
        }

        return $result;
    }
}
