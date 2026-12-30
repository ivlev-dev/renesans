<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Http2\ErrorCode;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Throwable;

/**
 * WebTransport-over-HTTP/2 adapter following draft-ietf-webtrans-http2-16.
 *
 * Each WebTransport session maps to exactly one bidirectional extended CONNECT
 * HTTP/2 stream. Logical WebTransport streams, datagrams, flow control, resets
 * and session close/drain are all multiplexed as capsules in DATA frames on
 * that single CONNECT stream. No child HTTP/2 streams are opened.
 */
final class Http2WebTransportAdapter implements StreamTransport, DatagramTransport, SessionAwareTransport
{
    private const int MAX_PENDING_CONNECT_REQUESTS = 256;

    private const int MAX_REQUEST_HEADERS = 512;

    private const int MAX_PENDING_CONNECT_BYTES = 1_048_576;

    /** @var array<int, Http2WebTransportSession> */
    private array $sessions = [];

    /** @var array<int, list<array{0: string, 1: string}>> */
    private array $requestHeaders = [];

    /**
     * @var array<int, array{
     *     headers: list<array{0: string, 1: string}>,
     *     initLimits: array<string, int>,
     *     localAcked: array<int, int>,
     *     pendingData: string,
     *     pendingBytes: int,
     *     endStream: bool
     * }>
     */
    private array $connectRequests = [];

    /**
     * @var array<int, array{initLimits: array<string, int>}>
     */
    private array $clientOpenMeta = [];

    /** @var array<int, list<array{0: string, 1: string}>> */
    private array $pendingConnectRequests = [];

    /** @var list<callable(int, list<array{0: string, 1: string}>): void> */
    private array $connectListeners = [];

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

        if ($connection->isServer()) {
            $enable = [];

            if ($connection->localSetting(WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL) !== 1) {
                $enable[WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL] = 1;
            }

            if ($connection->localSetting(WebTransportHttp2Settings::WT_ENABLED) !== 1) {
                $enable[WebTransportHttp2Settings::WT_ENABLED] = 1;
            }

            if ($enable !== [] && !$connection->isClosed() && !$connection->isClosing()) {
                $connection->updateLocalSettings($enable);
            }
        }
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
                if (!isset($this->connectRequests[$streamId])) {
                    continue;
                }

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
        ?int $initialMaxData = null,
        ?int $initialMaxStreamsBidi = null,
        ?int $initialMaxStreamsUni = null,
    ): Http2WebTransportSession {
        if ($this->connection->isServer()) {
            throw new Http3Exception('HTTP/2 servers cannot open WebTransport sessions');
        }

        if (\count($this->sessions) >= $this->maxSessions) {
            throw new Http3Exception('HTTP/2 WebTransport session limit reached');
        }

        if (
            $this->connection->peerSetting(WebTransportHttp2Settings::WT_ENABLED) !== 1
            || $this->connection->peerSetting(WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL) !== 1
        ) {
            throw new Http3Exception('Server has not advertised WebTransport over HTTP/2 support');
        }

        $connectHeaders = Http2WebTransportSession::connectHeaders($authority, $path, $headers);
        Http2WebTransportSession::validateConnectHeaders($connectHeaders);
        $initLimits = WebTransportInit::fromHeaders($connectHeaders);
        $peerExtras = $this->connection->peerExtraSettings();
        $ownAcked = $this->connection->ackedLocalExtraSettings();

        $sendMaxData = self::reconcileSendLimit(
            $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_DATA] ?? 0,
            $initialMaxData,
            'initialMaxData',
        );
        $sendMaxStreamsBidi = self::reconcileSendLimit(
            $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI] ?? 0,
            $initialMaxStreamsBidi,
            'initialMaxStreamsBidi',
        );
        $sendMaxStreamsUni = self::reconcileSendLimit(
            $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI] ?? 0,
            $initialMaxStreamsUni,
            'initialMaxStreamsUni',
        );
        $sendUni = $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI] ?? 0;
        $sendLocalBidi = $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE] ?? 0;
        $sendRemoteBidi = $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL] ?? 0;

        $recv = self::receiveLimitsFromAdvertisement($ownAcked, $initLimits);

        $session = Http2WebTransportSession::openClient(
            $this,
            $authority,
            $path,
            $headers,
            $sendMaxData,
            $sendMaxStreamsBidi,
            $sendMaxStreamsUni,
            null,
            $recv['maxData'],
            $recv['maxStreamsBidi'],
            $recv['maxStreamsUni'],
            $sendUni,
            $sendLocalBidi,
            $sendRemoteBidi,
            $recv['streamDataUni'],
            $recv['streamDataLocalBidi'],
            $recv['streamDataRemoteBidi'],
        );

        $this->clientOpenMeta[$session->sessionId] = [
            'initLimits' => $initLimits,
        ];

        return $session;
    }

    /**
     * @param array<string|int, mixed> $responseHeaders
     */
    public function acceptSession(
        int $streamId,
        array $responseHeaders = [],
        int $status = 200,
        ?int $initialMaxData = null,
        ?int $initialMaxStreamsBidi = null,
        ?int $initialMaxStreamsUni = null,
    ): Http2WebTransportSession {
        $meta = $this->connectRequests[$streamId] ?? null;

        if ($meta === null) {
            throw new Http3Exception('No pending extended CONNECT request for HTTP/2 stream ' . $streamId);
        }

        if (isset($this->sessions[$streamId])) {
            throw new Http3Exception('WebTransport session is already bound to HTTP/2 stream ' . $streamId);
        }

        if (\count($this->sessions) >= $this->maxSessions) {
            throw new Http3Exception('HTTP/2 WebTransport session limit reached');
        }

        if ($this->connection->localSetting(WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL) !== 1
            || $this->connection->localSetting(WebTransportHttp2Settings::WT_ENABLED) !== 1
        ) {
            throw new Http3Exception('WebTransport is not enabled in local HTTP/2 settings');
        }

        if ($status < 200 || $status >= 300) {
            throw new Http3Exception('Successful WebTransport extended CONNECT must use a 2xx :status');
        }

        $normalizedResponse = self::normalizeHeaders($responseHeaders);
        $validatedResponse = [[':status', (string) $status], ...$normalizedResponse];
        HeaderValidator::validateResponseHeaders($validatedResponse);
        $responseInit = WebTransportInit::fromHeaders($normalizedResponse);
        $peerExtras = $this->connection->peerExtraSettings();
        $localAcked = $this->connection->ackedLocalExtraSettings();

        $sendMaxData = self::reconcileSendLimit(
            $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_DATA] ?? 0,
            $initialMaxData,
            'initialMaxData',
        );
        $sendMaxStreamsBidi = self::reconcileSendLimit(
            $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI] ?? 0,
            $initialMaxStreamsBidi,
            'initialMaxStreamsBidi',
        );
        $sendMaxStreamsUni = self::reconcileSendLimit(
            $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI] ?? 0,
            $initialMaxStreamsUni,
            'initialMaxStreamsUni',
        );
        $sendUni = \max(
            $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI] ?? 0,
            $meta['initLimits']['u'] ?? 0,
        );
        $sendLocalBidi = \max(
            $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE] ?? 0,
            $meta['initLimits']['br'] ?? 0,
        );
        $sendRemoteBidi = \max(
            $peerExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL] ?? 0,
            $meta['initLimits']['bl'] ?? 0,
        );

        $recv = self::receiveLimitsFromAdvertisement($localAcked, $responseInit);

        unset($this->pendingConnectRequests[$streamId], $this->connectRequests[$streamId]);

        $session = Http2WebTransportSession::acceptServer(
            $this,
            $streamId,
            $meta['headers'],
            $responseHeaders,
            $status,
            $sendMaxData,
            $sendMaxStreamsBidi,
            $sendMaxStreamsUni,
            $recv['maxData'],
            $recv['maxStreamsBidi'],
            $recv['maxStreamsUni'],
            $sendUni,
            $sendLocalBidi,
            $sendRemoteBidi,
            $recv['streamDataUni'],
            $recv['streamDataLocalBidi'],
            $recv['streamDataRemoteBidi'],
        );

        if ($meta['pendingData'] !== '') {
            $consumed = $session->receiveCapsuleData($meta['pendingData']);

            if ($consumed > 0 && $this->connection->hasStream($streamId)) {
                $this->connection->releaseStreamCredit($streamId, $consumed);
            }
        }

        if ($meta['endStream'] && !$session->isClosed()) {
            if ($session->hasIncompleteCapsule()) {
                $this->resetRemoteStreamCode($streamId, WebTransportHttp2Settings::WT_ERROR);
                $session->markRemoteClosed(WebTransportHttp2Settings::WT_ERROR, 'Incomplete WebTransport capsule on END_STREAM', false);
            } else {
                $session->markRemoteClosed(0, '', true);
            }
        }

        return $session;
    }

    /**
     * Rejects an extended CONNECT request with a non-2xx response.
     *
     * @param array<string|int, mixed> $headers
     */
    public function rejectSession(int $streamId, int $status = 403, array $headers = []): void
    {
        if ($status < 300 || $status > 599) {
            throw new Http3Exception('rejectSession() requires a 3xx-5xx status');
        }

        $pairs = [[':status', (string) $status]];

        foreach (self::normalizeHeaders($headers) as $pair) {
            $pairs[] = $pair;
        }

        HeaderValidator::validateResponseHeaders($pairs);

        unset(
            $this->pendingConnectRequests[$streamId],
            $this->connectRequests[$streamId],
            $this->requestHeaders[$streamId],
            $this->clientOpenMeta[$streamId],
        );

        if ($this->connection->hasStream($streamId)) {
            $this->connection->releaseStreamCredit($streamId, \PHP_INT_MAX);
        }

        $this->connection->sendHeaders($streamId, $pairs, true);
    }

    public function bindSession(Http2WebTransportSession $session): void
    {
        $sessionId = $session->sessionId;

        if (\count($this->sessions) >= $this->maxSessions && !isset($this->sessions[$sessionId])) {
            throw new Http3Exception('HTTP/2 WebTransport session limit reached');
        }

        $this->sessions[$sessionId] = $session;
        $session->onClosed(function () use ($session, $sessionId): void {
            unset(
                $this->sessions[$sessionId],
                $this->requestHeaders[$sessionId],
                $this->pendingConnectRequests[$sessionId],
                $this->connectRequests[$sessionId],
                $this->clientOpenMeta[$sessionId],
            );

            if ($this->connection->isClosed() || $this->connection->isClosing()) {
                return;
            }

            $protocolError = $session->protocolErrorCode();

            if ($protocolError !== null) {
                $this->resetRemoteStreamCode($sessionId, $protocolError);

                return;
            }

            if ($this->connection->hasStream($sessionId)) {
                $this->connection->releaseStreamCredit($sessionId, \PHP_INT_MAX);
            }
        });
    }

    public function openConnectStream(): int
    {
        if ($this->connection->isServer()) {
            throw new Http3Exception('HTTP/2 servers cannot initiate streams');
        }

        return $this->connection->openStream();
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void
    {
        $this->connection->sendHeaders($streamId, $headers, $endStream);
    }

    public function sendData(int $sessionId, int $streamId, string $data, bool $fin = false): void
    {
        if ($streamId !== $sessionId) {
            throw new Http3Exception('WebTransport capsules must be sent on the session CONNECT stream');
        }

        $this->connection->sendData($sessionId, $data, $fin);
    }

    public function resetStream(int $sessionId, int $streamId, int $errorCode): void
    {
        if ($streamId !== $sessionId) {
            throw new Http3Exception('Only the WebTransport CONNECT stream can be reset at HTTP/2 level');
        }

        if ($this->connection->hasStream($sessionId)) {
            $this->connection->resetStream($sessionId, $errorCode);
        }
    }

    public function releaseStreamCredit(int $sessionId, int $bytes): void
    {
        if ($bytes <= 0 || $this->connection->isClosed()) {
            return;
        }

        $this->connection->releaseStreamCredit($sessionId, $bytes);
    }

    public function isConnectStreamClosed(int $sessionId): bool
    {
        return $this->connection->isClosed() || !$this->connection->hasStream($sessionId);
    }

    public function sendDatagram(int $sessionId, string $payload): void
    {
        if (\strlen($payload) > CapsuleCodec::MAX_CAPSULE_SIZE) {
            throw new Http3Exception('WebTransport datagram exceeds maximum capsule size');
        }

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

        $session = $this->sessions[$streamId] ?? null;

        if ($session !== null) {
            $this->handleSessionHeaders($session, $headers, $endStream);

            return;
        }

        if (isset($this->connectRequests[$streamId])) {
            $meta = $this->connectRequests[$streamId];

            if ($endStream) {
                $meta['endStream'] = true;
                $this->connectRequests[$streamId] = $meta;
            }
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function handleSessionHeaders(
        Http2WebTransportSession $session,
        array $headers,
        bool $endStream,
    ): void {
        $streamId = $session->sessionId;

        if ($session->isClosed()) {
            return;
        }

        if (!$session->isServer && !$session->isEstablished()) {
            $status = $this->parseStatus($headers);

            if ($status === false) {
                $session->markRemoteClosed(ErrorCode::PROTOCOL_ERROR->value, 'Invalid HTTP/2 response status', false);
                $this->resetRemoteStreamCode($streamId, ErrorCode::PROTOCOL_ERROR->value);

                return;
            }

            if ($status === 101) {
                $session->markRejected();
                $this->resetRemoteStreamCode($streamId, ErrorCode::PROTOCOL_ERROR->value);

                return;
            }

            if ($status !== null && $status >= 100 && $status < 200) {
                $session->handleResponseHeaders($headers);

                return;
            }

            if ($status !== null && $status >= 200 && $status < 300) {
                $this->applyClientAcceptedReceiveLimits($session);

                try {
                    $session->handleResponseHeaders($headers);
                } catch (Http3Exception $exception) {
                    $session->markRemoteClosed(
                        WebTransportHttp2Settings::WT_ERROR,
                        $exception->getMessage(),
                        false,
                    );
                    $this->resetRemoteStreamCode($streamId, WebTransportHttp2Settings::WT_ERROR);

                    return;
                }

                if (!$session->isClosed() && $endStream) {
                    $session->markRemoteClosed(0, '', true);
                }

                return;
            }

            $session->handleResponseHeaders($headers);
            unset($this->clientOpenMeta[$streamId]);

            if ($this->connection->hasStream($streamId)) {
                $this->resetRemoteStreamCode($streamId, ErrorCode::CANCEL->value);
            }

            return;
        }

        if ($endStream) {
            $session->markRemoteClosed(0, '', true);
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function handleNewStreamHeaders(int $streamId, array $headers, bool $endStream): void
    {
        $map = self::headerMap($headers);
        $isConnectWebTransport = ($map[':method'] ?? null) === 'CONNECT'
            && ($map[':protocol'] ?? null) === Http2WebTransportSession::PROTOCOL;

        try {
            Http2WebTransportSession::validateConnectHeaders($headers);
        } catch (Http3Exception) {
            $this->sendRejection($streamId, $isConnectWebTransport ? 400 : 405);

            return;
        }

        if (
            !isset($this->requestHeaders[$streamId])
            && \count($this->requestHeaders) >= self::MAX_REQUEST_HEADERS
        ) {
            $this->resetRemoteStreamCode($streamId, ErrorCode::ENHANCE_YOUR_CALM->value);

            return;
        }

        if ($this->connection->localSetting(WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL) !== 1
            || $this->connection->localSetting(WebTransportHttp2Settings::WT_ENABLED) !== 1
        ) {
            $this->sendRejection($streamId, 403);

            return;
        }

        if (\count($this->sessions) + \count($this->connectRequests) >= $this->maxSessions) {
            $this->sendRejection($streamId, 429);

            return;
        }

        $initLimits = WebTransportInit::fromHeaders($headers);
        $this->requestHeaders[$streamId] = $headers;
        $this->connectRequests[$streamId] = [
            'headers' => $headers,
            'initLimits' => $initLimits,
            'localAcked' => $this->connection->ackedLocalExtraSettings(),
            'pendingData' => '',
            'pendingBytes' => 0,
            'endStream' => $endStream,
        ];

        if ($this->connectListeners === []) {
            if (\count($this->pendingConnectRequests) >= self::MAX_PENDING_CONNECT_REQUESTS) {
                unset($this->connectRequests[$streamId], $this->requestHeaders[$streamId]);
                $this->resetRemoteStreamCode($streamId, ErrorCode::REFUSED_STREAM->value);

                return;
            }

            $this->pendingConnectRequests[$streamId] = $headers;

            return;
        }

        foreach ($this->connectListeners as $listener) {
            if (!\array_key_exists($streamId, $this->connectRequests) || isset($this->sessions[$streamId])) {
                break;
            }

            $listener($streamId, $headers);
        }
    }

    private static function sessionIsClosed(Http2WebTransportSession $session): bool
    {
        return $session->isClosed();
    }

    private function handleDataReceived(int $streamId, string $data, bool $endStream): int
    {
        $length = \strlen($data);
        $session = $this->sessions[$streamId] ?? null;

        if ($session !== null) {
            if ($session->isClosed()) {
                return $length;
            }

            $consumed = $session->receiveCapsuleData($data);

            if ($endStream && !self::sessionIsClosed($session)) {
                if ($session->hasIncompleteCapsule()) {
                    $this->resetRemoteStreamCode($streamId, WebTransportHttp2Settings::WT_ERROR);
                    $session->markRemoteClosed(WebTransportHttp2Settings::WT_ERROR, 'Incomplete WebTransport capsule on END_STREAM', false);
                } else {
                    $session->markRemoteClosed(0, '', true);
                }
            }

            if ($session->isClosed()) {
                // A WT_CLOSE_SESSION capsule (or a synchronous local close)
                // terminated the session while this DATA frame was being
                // processed. All bytes of this frame are discarded, so return
                // full HTTP/2 flow-control credit instead of leaving them in
                // unackedReceiveBytes after onClosed already ran.
                return $length;
            }

            return $consumed;
        }

        if (isset($this->connectRequests[$streamId])) {
            $meta = $this->connectRequests[$streamId];

            if ($meta['pendingBytes'] + $length > self::MAX_PENDING_CONNECT_BYTES) {
                unset($this->connectRequests[$streamId], $this->requestHeaders[$streamId], $this->pendingConnectRequests[$streamId]);
                $this->resetRemoteStreamCode($streamId, ErrorCode::ENHANCE_YOUR_CALM->value);

                return 0;
            }

            if ($length > 0) {
                $meta['pendingData'] .= $data;
                $meta['pendingBytes'] += $length;
            }

            if ($endStream) {
                $meta['endStream'] = true;
            }

            $this->connectRequests[$streamId] = $meta;

            return 0;
        }

        return $length;
    }

    private function handleResetReceived(int $streamId, int $errorCode): void
    {
        $session = $this->sessions[$streamId] ?? null;

        if ($session !== null) {
            if (!$session->isClosed()) {
                $session->markRemoteClosed($errorCode, 'HTTP/2 stream reset', false);
            } else {
                unset($this->sessions[$streamId]);
            }
        }

        $this->forgetRequestState($streamId);
    }

    private function handleStreamClosed(int $streamId): void
    {
        $session = $this->sessions[$streamId] ?? null;

        if ($session !== null) {
            if (!$session->isClosed()) {
                if ($session->hasIncompleteCapsule()) {
                    $session->markRemoteClosed(WebTransportHttp2Settings::WT_ERROR, 'Incomplete WebTransport capsule on stream close', false);
                } else {
                    $session->markRemoteClosed(0, '', false);
                }
            }
        }

        $this->forgetRequestState($streamId);
    }

    private function handleGoAwayReceived(int $lastStreamId, int $errorCode, string $debugData): void
    {
        foreach ($this->sessions as $session) {
            if ($session->isClosed()) {
                continue;
            }

            if ($errorCode === ErrorCode::NO_ERROR->value) {
                $session->markRemoteDraining(null, '');
            } else {
                $session->markRemoteClosed($errorCode, 'HTTP/2 GOAWAY: ' . $debugData, false);
            }
        }
    }

    private function handleConnectionClosed(): void
    {
        foreach ($this->sessions as $session) {
            if (!$session->isClosed()) {
                $session->markRemoteClosed(null, 'HTTP/2 connection closed', false);
            }
        }

        $this->sessions = [];
        $this->requestHeaders = [];
        $this->connectRequests = [];
        $this->pendingConnectRequests = [];
        $this->clientOpenMeta = [];
    }

    private function applyClientAcceptedReceiveLimits(Http2WebTransportSession $session): void
    {
        $streamId = $session->sessionId;
        $meta = $this->clientOpenMeta[$streamId] ?? null;

        if ($meta === null) {
            return;
        }

        $ownAcked = $this->connection->ackedLocalExtraSettings();
        $initLimits = $meta['initLimits'];
        $recv = self::receiveLimitsFromAdvertisement($ownAcked, $initLimits);

        $session->applyReceiveLimits(
            $recv['maxData'],
            $recv['maxStreamsBidi'],
            $recv['maxStreamsUni'],
            $recv['streamDataUni'],
            $recv['streamDataLocalBidi'],
            $recv['streamDataRemoteBidi'],
        );

        unset($this->clientOpenMeta[$streamId]);
    }

    /**
     * API arguments may only lower a send limit below what the peer actually
     * advertised; they never raise it past the peer's SETTINGS/WebTransport-Init.
     */
    private static function reconcileSendLimit(int $advertised, ?int $requested, string $name): int
    {
        if ($requested !== null && $requested < 0) {
            throw new Http3Exception($name . ' must not be negative');
        }

        if ($requested === null) {
            return $advertised;
        }

        return \min($advertised, $requested);
    }

    /**
     * @param array<int, int> $localExtras
     * @param array<string, int> $initLimits
     * @return array{
     *     maxData: int,
     *     maxStreamsBidi: int,
     *     maxStreamsUni: int,
     *     streamDataUni: int,
     *     streamDataLocalBidi: int,
     *     streamDataRemoteBidi: int
     * }
     */
    private static function receiveLimitsFromAdvertisement(array $localExtras, array $initLimits): array
    {
        return [
            'maxData' => $localExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_DATA] ?? 0,
            'maxStreamsBidi' => $localExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI] ?? 0,
            'maxStreamsUni' => $localExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI] ?? 0,
            'streamDataUni' => \max(
                $localExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI] ?? 0,
                $initLimits['u'] ?? 0,
            ),
            'streamDataLocalBidi' => \max(
                $localExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL] ?? 0,
                $initLimits['bl'] ?? 0,
            ),
            'streamDataRemoteBidi' => \max(
                $localExtras[WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE] ?? 0,
                $initLimits['br'] ?? 0,
            ),
        ];
    }

    /**
     * @return int|null|false
     * @param list<array{0: string, 1: string}> $headers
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

    private function sendRejection(int $streamId, int $status): void
    {
        try {
            $this->connection->sendHeaders($streamId, [[':status', (string) $status]], true);
        } catch (Throwable) {
            $this->resetRemoteStreamCode($streamId, ErrorCode::PROTOCOL_ERROR->value);
        }
    }

    private function resetRemoteStreamCode(int $streamId, int $errorCode): void
    {
        if (!$this->connection->hasStream($streamId)) {
            return;
        }

        try {
            $this->connection->resetStream($streamId, $errorCode);
        } catch (Throwable) {
            // Stream may already be closed; reset failure is ignored.
        }
    }

    private function forgetRequestState(int $streamId): void
    {
        unset(
            $this->requestHeaders[$streamId],
            $this->connectRequests[$streamId],
            $this->pendingConnectRequests[$streamId],
            $this->clientOpenMeta[$streamId],
        );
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
