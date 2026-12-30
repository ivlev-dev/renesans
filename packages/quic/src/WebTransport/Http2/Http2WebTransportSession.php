<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\Http2\Internal\BlockedEventQueue;
use Renesans\Quic\WebTransport\Http2\Internal\CapsuleDispatcher;
use Renesans\Quic\WebTransport\Http2\Internal\CapsuleReceiveBuffer;
use Renesans\Quic\WebTransport\Http2\Internal\ConnectHeaders;
use Renesans\Quic\WebTransport\Http2\Internal\DatagramQueue;
use Renesans\Quic\WebTransport\Http2\Internal\SessionCloseCodec;
use Renesans\Quic\WebTransport\Http2\Internal\SessionFlowControl;
use Renesans\Quic\WebTransport\Http2\Internal\SessionLifecycle;
use Renesans\Quic\WebTransport\Http2\Internal\StreamRegistry;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Throwable;

/**
 * Transport-independent WebTransport-over-HTTP/2 session following
 * draft-ietf-webtrans-http2-16.
 *
 * One HTTP/2 extended CONNECT stream carries all WebTransport capsules:
 * logical streams (QUIC-style stream IDs), datagrams, flow control, resets and
 * session close/drain. Logical WebTransport streams never map to separate
 * HTTP/2 streams.
 *
 * This class is the public session facade; protocol state and mechanics are
 * delegated to internal collaborators in the Internal namespace.
 */
final class Http2WebTransportSession
{
    public const string BLOCKED_DATA = 'data';
    public const string BLOCKED_STREAM_DATA = 'stream_data';
    public const string BLOCKED_STREAMS_BIDI = 'streams_bidi';
    public const string BLOCKED_STREAMS_UNI = 'streams_uni';

    public const string PROTOCOL = 'webtransport';

    public const int MAX_PENDING_DATAGRAMS = DatagramQueue::MAX_PENDING_DATAGRAMS;

    public const int MAX_PENDING_DATAGRAM_BYTES = DatagramQueue::MAX_PENDING_DATAGRAM_BYTES;

    public const int MAX_PENDING_INCOMING_STREAMS = StreamRegistry::MAX_PENDING_INCOMING_STREAMS;

    public const int MAX_TRACKED_STREAMS = StreamRegistry::MAX_TRACKED_STREAMS;

    public const string HEADER_INIT = 'webtransport-init';

    private const int MAX_STREAM_DATA_CAPSULE_CHUNK = 65536;

    private const int DEFAULT_INITIAL_LIMIT = SessionFlowControl::DEFAULT_INITIAL_LIMIT;

    private readonly SessionLifecycle $lifecycle;

    private readonly SessionFlowControl $flow;

    private readonly StreamRegistry $streams;

    private readonly DatagramQueue $datagrams;

    private readonly BlockedEventQueue $blockedEvents;

    private readonly CapsuleReceiveBuffer $capsuleBuffer;

    private readonly SessionCloseCodec $closeCodec;

    private readonly CapsuleDispatcher $dispatcher;

    /** @var list<array{0: string, 1: string}> */
    private array $connectHeaders;

    /**
     * @param list<array{0: string, 1: string}> $connectHeaders
     */
    public function __construct(
        private readonly StreamTransport $transport,
        public readonly int $sessionId,
        public readonly bool $isServer,
        int $initialMaxData = self::DEFAULT_INITIAL_LIMIT,
        int $initialMaxStreamsBidi = 100,
        int $initialMaxStreamsUni = 100,
        array $connectHeaders = [],
        ?int $initialRecvMaxData = null,
        ?int $initialRecvMaxStreamsBidi = null,
        ?int $initialRecvMaxStreamsUni = null,
        ?int $initialSendStreamDataUni = null,
        ?int $initialSendStreamDataLocalBidi = null,
        ?int $initialSendStreamDataRemoteBidi = null,
        ?int $initialRecvStreamDataUni = null,
        ?int $initialRecvStreamDataLocalBidi = null,
        ?int $initialRecvStreamDataRemoteBidi = null,
    ) {
        $this->flow = new SessionFlowControl(
            $initialMaxData,
            $initialMaxStreamsBidi,
            $initialMaxStreamsUni,
            $initialRecvMaxData,
            $initialRecvMaxStreamsBidi,
            $initialRecvMaxStreamsUni,
            $initialSendStreamDataUni,
            $initialSendStreamDataLocalBidi,
            $initialSendStreamDataRemoteBidi,
            $initialRecvStreamDataUni,
            $initialRecvStreamDataLocalBidi,
            $initialRecvStreamDataRemoteBidi,
        );
        $this->lifecycle = new SessionLifecycle();
        $this->streams = new StreamRegistry();
        $this->datagrams = new DatagramQueue();
        $this->blockedEvents = new BlockedEventQueue();
        $this->capsuleBuffer = new CapsuleReceiveBuffer();
        $this->closeCodec = new SessionCloseCodec();
        $this->connectHeaders = $connectHeaders;
        $this->dispatcher = new CapsuleDispatcher(
            $this,
            $this->flow,
            $this->streams,
            $this->blockedEvents,
            $this->closeCodec,
        );

        if ($transport instanceof SessionAwareTransport) {
            $transport->bindSession($this);
        }
    }

    /**
     * @param array<string|int, mixed> $headers
     * @return list<array{0: string, 1: string}>
     */
    public static function connectHeaders(
        string $authority,
        string $path,
        array $headers = [],
        bool $schemeHttps = true,
    ): array {
        return ConnectHeaders::connect($authority, $path, $headers, $schemeHttps);
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public static function isWebTransportConnect(array $headers): bool
    {
        return ConnectHeaders::isWebTransportConnect($headers);
    }

    /**
     * @param array<string|int, mixed> $headers
     * @throws Http3Exception When the request is not a WebTransport extended CONNECT.
     */
    public static function validateConnectHeaders(array $headers): void
    {
        ConnectHeaders::validate($headers);
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public static function openClient(
        StreamTransport $transport,
        string $authority,
        string $path,
        array $headers = [],
        ?int $initialMaxData = self::DEFAULT_INITIAL_LIMIT,
        ?int $initialMaxStreamsBidi = 100,
        ?int $initialMaxStreamsUni = 100,
        ?int $sessionId = null,
        ?int $recvMaxData = null,
        ?int $recvMaxStreamsBidi = null,
        ?int $recvMaxStreamsUni = null,
        ?int $sendStreamDataUni = null,
        ?int $sendStreamDataLocalBidi = null,
        ?int $sendStreamDataRemoteBidi = null,
        ?int $recvStreamDataUni = null,
        ?int $recvStreamDataLocalBidi = null,
        ?int $recvStreamDataRemoteBidi = null,
    ): self {
        $connectHeaders = self::connectHeaders($authority, $path, $headers);
        self::validateConnectHeaders($connectHeaders);
        $streamId = $sessionId ?? $transport->openConnectStream();
        $transport->sendHeaders($streamId, $connectHeaders, false);

        return new self(
            $transport,
            $streamId,
            false,
            $initialMaxData ?? self::DEFAULT_INITIAL_LIMIT,
            $initialMaxStreamsBidi ?? 100,
            $initialMaxStreamsUni ?? 100,
            $connectHeaders,
            $recvMaxData ?? $initialMaxData ?? self::DEFAULT_INITIAL_LIMIT,
            $recvMaxStreamsBidi ?? $initialMaxStreamsBidi ?? 100,
            $recvMaxStreamsUni ?? $initialMaxStreamsUni ?? 100,
            $sendStreamDataUni,
            $sendStreamDataLocalBidi,
            $sendStreamDataRemoteBidi,
            $recvStreamDataUni,
            $recvStreamDataLocalBidi,
            $recvStreamDataRemoteBidi,
        );
    }

    /**
     * @param array<string|int, mixed> $connectHeaders
     * @param array<string|int, mixed> $responseHeaders
     */
    public static function acceptServer(
        StreamTransport $transport,
        int $sessionId,
        array $connectHeaders,
        array $responseHeaders = [],
        int $status = 200,
        ?int $initialMaxData = self::DEFAULT_INITIAL_LIMIT,
        ?int $initialMaxStreamsBidi = 100,
        ?int $initialMaxStreamsUni = 100,
        ?int $recvMaxData = null,
        ?int $recvMaxStreamsBidi = null,
        ?int $recvMaxStreamsUni = null,
        ?int $sendStreamDataUni = null,
        ?int $sendStreamDataLocalBidi = null,
        ?int $sendStreamDataRemoteBidi = null,
        ?int $recvStreamDataUni = null,
        ?int $recvStreamDataLocalBidi = null,
        ?int $recvStreamDataRemoteBidi = null,
    ): self {
        if ($status < 200 || $status >= 300) {
            throw new Http3Exception('Successful WebTransport extended CONNECT must use a 2xx :status');
        }

        $normalized = ConnectHeaders::normalize($connectHeaders);
        self::validateConnectHeaders($normalized);

        $responsePairs = [[':status', (string) $status]];

        foreach (ConnectHeaders::normalize($responseHeaders) as $pair) {
            $responsePairs[] = $pair;
        }

        WebTransportInit::fromHeaders($responsePairs);

        $transport->sendHeaders($sessionId, $responsePairs, false);
        $session = new self(
            $transport,
            $sessionId,
            true,
            $initialMaxData ?? self::DEFAULT_INITIAL_LIMIT,
            $initialMaxStreamsBidi ?? 100,
            $initialMaxStreamsUni ?? 100,
            $normalized,
            $recvMaxData ?? $initialMaxData ?? self::DEFAULT_INITIAL_LIMIT,
            $recvMaxStreamsBidi ?? $initialMaxStreamsBidi ?? 100,
            $recvMaxStreamsUni ?? $initialMaxStreamsUni ?? 100,
            $sendStreamDataUni,
            $sendStreamDataLocalBidi,
            $sendStreamDataRemoteBidi,
            $recvStreamDataUni,
            $recvStreamDataLocalBidi,
            $recvStreamDataRemoteBidi,
        );
        $session->markEstablished();

        return $session;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function lastConnectHeaders(): array
    {
        return $this->connectHeaders;
    }

    public function isEstablished(): bool
    {
        return $this->lifecycle->isEstablished();
    }

    public function isClosed(): bool
    {
        return $this->lifecycle->isClosed();
    }

    public function isRejected(): bool
    {
        return $this->lifecycle->isRejected();
    }

    public function isDraining(): bool
    {
        return $this->lifecycle->isDraining();
    }

    public function isClosedByPeer(): bool
    {
        return $this->lifecycle->isClosedByPeer();
    }

    public function closeErrorCode(): ?int
    {
        return $this->lifecycle->closeErrorCode();
    }

    public function closeReason(): string
    {
        return $this->lifecycle->closeReason();
    }

    public function drainErrorCode(): ?int
    {
        return $this->lifecycle->drainErrorCode();
    }

    public function drainReason(): string
    {
        return $this->lifecycle->drainReason();
    }

    public function protocolErrorCode(): ?int
    {
        return $this->lifecycle->protocolErrorCode();
    }

    public function blockedDataLimit(): ?int
    {
        return $this->flow->blockedDataLimit();
    }

    public function blockedStreamsBidiLimit(): ?int
    {
        return $this->flow->blockedStreamsBidiLimit();
    }

    public function blockedStreamsUniLimit(): ?int
    {
        return $this->flow->blockedStreamsUniLimit();
    }

    public function blockedStreamsLimit(bool $bidirectional): ?int
    {
        return $this->flow->blockedStreamsLimit($bidirectional);
    }

    public function blockedStreamDataLimit(int $streamId): ?int
    {
        return $this->streams->get($streamId)?->blockedSendLimit();
    }

    public function sendMaxData(): int
    {
        return $this->flow->sendMaxData();
    }

    public function receiveMaxData(): int
    {
        return $this->flow->receiveMaxData();
    }

    public function sendMaxStreams(bool $bidirectional): int
    {
        return $this->flow->sendMaxStreams($bidirectional);
    }

    public function receiveMaxStreams(bool $bidirectional): int
    {
        return $this->flow->receiveMaxStreams($bidirectional);
    }

    public function sendMaxStreamData(bool $unidirectional, bool $localBidi): int
    {
        return $this->flow->sendMaxStreamData($unidirectional, $localBidi);
    }

    /**
     * @param callable(Http2WebTransportSession): void $callback
     */
    public function onEstablished(callable $callback): self
    {
        $this->lifecycle->onEstablished($this, $callback);

        return $this;
    }

    /**
     * @param callable(Http2WebTransportSession): void $callback
     */
    public function onClosed(callable $callback): self
    {
        $this->lifecycle->onClosed($this, $callback);

        return $this;
    }

    /**
     * @param callable(Http2WebTransportSession): void $callback
     */
    public function onDraining(callable $callback): self
    {
        $this->lifecycle->onDraining($this, $callback);

        return $this;
    }

    /**
     * @param callable(string, int): void $callback Receives blocked kind and limit.
     */
    public function onBlocked(callable $callback): self
    {
        $this->blockedEvents->onBlocked($callback);

        return $this;
    }

    /**
     * @param callable(Http2WebTransportStream): void $callback
     */
    public function onStream(callable $callback): self
    {
        $this->streams->onStream($callback);

        return $this;
    }

    /**
     * @param callable(string): void $callback
     */
    public function onDatagram(callable $callback): self
    {
        $this->datagrams->onDatagram($callback);

        return $this;
    }

    public function markEstablished(): void
    {
        if (!$this->lifecycle->markEstablished($this)) {
            return;
        }

        $this->datagrams->flushPending();
    }

    public function markRejected(): void
    {
        if (!$this->lifecycle->markRejected()) {
            return;
        }

        $this->finishClose(null, '', false);
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public function handleResponseHeaders(array $headers): void
    {
        $normalized = ConnectHeaders::normalize($headers);
        $status = ConnectHeaders::responseStatus($normalized);

        if ($status === null) {
            $this->markRejected();

            return;
        }

        if ($status === 101) {
            $this->markRejected();

            return;
        }

        if ($status >= 100 && $status < 200) {
            return;
        }

        if ($status < 200 || $status >= 300) {
            $this->markRejected();

            return;
        }

        try {
            $headerLimits = WebTransportInit::fromHeaders($normalized);
        } catch (Http3Exception $exception) {
            $this->failProtocol(WebTransportHttp2Settings::WT_ERROR, $exception->getMessage());

            return;
        }

        $this->applyPeerHeaderLimits($headerLimits);
        $this->markEstablished();
    }

    /**
     * Applies the final initial receive limits computed by the adapter from
     * local SETTINGS acknowledged before the accepting response was sent and
     * the local WebTransport-Init header.
     */
    public function applyReceiveLimits(
        int $maxData,
        int $maxStreamsBidi,
        int $maxStreamsUni,
        int $streamDataUni,
        int $streamDataLocalBidi,
        int $streamDataRemoteBidi,
    ): void {
        if ($this->lifecycle->isClosed()) {
            return;
        }

        $this->flow->applyReceiveLimits(
            $maxData,
            $maxStreamsBidi,
            $maxStreamsUni,
            $streamDataUni,
            $streamDataLocalBidi,
            $streamDataRemoteBidi,
        );

        foreach ($this->streams->all() as $stream) {
            $isRemote = !$stream->localInitiated;

            if (!$stream->canRead()) {
                continue;
            }

            if ($isRemote) {
                $stream->applyInitialReceiveLimit(
                    $stream->bidirectional
                        ? $this->flow->receiveMaxStreamDataRemoteBidi()
                        : $this->flow->receiveMaxStreamDataUni(),
                );
            } else {
                $stream->applyInitialReceiveLimit($this->flow->receiveMaxStreamDataLocalBidi());
            }
        }
    }

    public function markRemoteClosed(?int $errorCode = null, string $reason = '', bool $sendEndStream = true): void
    {
        if ($this->lifecycle->isClosed()) {
            return;
        }

        if ($sendEndStream) {
            $this->endConnectStream();
        }

        $this->finishClose($errorCode ?? 0, $reason, true);
    }

    public function markRemoteDraining(?int $errorCode = null, string $reason = ''): void
    {
        $this->markDraining($errorCode, $reason);
    }

    public function drain(int $errorCode = 0, string $reason = ''): void
    {
        if ($this->lifecycle->isClosed() || $this->lifecycle->isDraining()) {
            return;
        }

        // draft-16 section 6.13: WT_DRAIN_SESSION has a zero-length payload.
        try {
            $this->sendCapsule(WebTransportCapsule::DRAIN_SESSION, '');
        } catch (Throwable) {
            // The session may have been reset by the transport; still drain locally.
        }

        $this->markDraining(null, '');
    }

    public function close(int $errorCode = 0, string $reason = ''): void
    {
        if ($this->lifecycle->isClosed()) {
            return;
        }

        $this->closeCodec->assertApplicationErrorCode($errorCode);
        $reasonBytes = $this->closeCodec->truncateReason($reason);

        try {
            $this->sendCapsule(
                WebTransportCapsule::CLOSE_SESSION,
                $this->closeCodec->encodePayload($errorCode, $reasonBytes),
            );
            $this->endConnectStream();
        } catch (Throwable) {
            // Ensure local session state is still finalized.
        }

        $this->finishClose($errorCode, $reasonBytes, false);
    }

    public function openBidirectionalStream(): Http2WebTransportStream
    {
        $this->assertOpen();

        if (!$this->flow->canOpenStream(true)) {
            $this->sendStreamsBlocked(true);

            throw new Http3Exception('WebTransport bidirectional stream limit exceeded');
        }

        if ($this->streams->count() >= self::MAX_TRACKED_STREAMS) {
            throw new Http3Exception('WebTransport session stream limit reached');
        }

        $streamId = $this->flow->allocateLocalStreamId(true, $this->isServer);

        return $this->streams->create(
            $this,
            $streamId,
            $this->sessionId,
            false,
            false,
            $this->flow->sendMaxStreamDataLocalBidi(),
            $this->flow->receiveMaxStreamDataLocalBidi(),
        );
    }

    public function openUnidirectionalStream(): Http2WebTransportStream
    {
        $this->assertOpen();

        if (!$this->flow->canOpenStream(false)) {
            $this->sendStreamsBlocked(false);

            throw new Http3Exception('WebTransport unidirectional stream limit exceeded');
        }

        if ($this->streams->count() >= self::MAX_TRACKED_STREAMS) {
            throw new Http3Exception('WebTransport session stream limit reached');
        }

        $streamId = $this->flow->allocateLocalStreamId(false, $this->isServer);

        return $this->streams->create(
            $this,
            $streamId,
            $this->sessionId,
            false,
            true,
            $this->flow->sendMaxStreamDataUni(),
            0,
        );
    }

    public function sendStreamData(int $streamId, string $data, bool $fin = false): void
    {
        $stream = $this->streams->get($streamId);

        if ($stream === null) {
            throw new Http3Exception('Unknown WebTransport stream: ' . $streamId);
        }

        $stream->write($data, $fin);
    }

    public function resetStream(int $streamId, int $errorCode = 0, int $reliableSize = 0): void
    {
        $stream = $this->streams->get($streamId);

        if ($stream === null) {
            throw new Http3Exception('Unknown WebTransport stream: ' . $streamId);
        }

        $stream->reset($errorCode);
    }

    public function sendDatagram(string $payload): void
    {
        if ($this->lifecycle->isClosed()) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if (\strlen($payload) > CapsuleCodec::MAX_CAPSULE_SIZE) {
            throw new Http3Exception('WebTransport datagram exceeds maximum capsule size');
        }

        if (!$this->transport instanceof DatagramTransport) {
            throw new Http3Exception('Transport does not support WebTransport datagrams');
        }

        $this->transport->sendDatagram($this->sessionId, $payload);
    }

    public function sendDataBlocked(?int $limit = null): void
    {
        if ($this->lifecycle->isClosed()) {
            return;
        }

        $limit = $this->flow->reserveDataBlocked($limit);

        if ($limit === null) {
            return;
        }

        try {
            $this->sendCapsule(WebTransportCapsule::DATA_BLOCKED, VarInt::encode($limit));
        } catch (Throwable) {
            // Blocked feedback is best-effort.
        }
    }

    public function sendStreamDataBlocked(int $streamId, ?int $limit = null): void
    {
        if ($this->lifecycle->isClosed()) {
            return;
        }

        $stream = $this->streams->get($streamId);

        if ($stream === null || !$stream->canWrite() || $stream->isLocalSendClosed()) {
            throw new Http3Exception('Cannot send STREAM_DATA_BLOCKED for inactive WebTransport stream');
        }

        $limit ??= $stream->sendMaxStreamData();

        if (!$this->flow->reserveStreamDataBlocked($streamId, $limit)) {
            return;
        }

        try {
            $this->ensureLocalStreamOpened($stream);
            $this->sendCapsule(
                WebTransportCapsule::STREAM_DATA_BLOCKED,
                VarInt::encode($streamId) . VarInt::encode($limit),
            );
        } catch (Throwable) {
            // Blocked feedback is best-effort.
        }
    }

    public function sendStreamsBlocked(bool $bidirectional, ?int $limit = null): void
    {
        if ($this->lifecycle->isClosed()) {
            return;
        }

        $limit = $this->flow->reserveStreamsBlocked($bidirectional, $limit);

        if ($limit === null) {
            return;
        }

        $type = $bidirectional
            ? WebTransportCapsule::STREAMS_BLOCKED_BIDI
            : WebTransportCapsule::STREAMS_BLOCKED_UNI;

        try {
            $this->sendCapsule($type, VarInt::encode($limit));
        } catch (Throwable) {
            // Blocked feedback is best-effort.
        }
    }

    public function receivedStream(int $streamId): ?Http2WebTransportStream
    {
        return $this->streams->get($streamId);
    }

    public function handleCapsule(Capsule $capsule): void
    {
        if ($this->lifecycle->isClosed()) {
            return;
        }

        try {
            $this->dispatcher->processCapsule($capsule, 0);
        } catch (WebTransportHttp2ProtocolException $exception) {
            $this->failProtocol($exception->http2ErrorCode, $exception->getMessage());

            throw new Http3Exception($exception->getMessage(), 0, $exception);
        } catch (Http3Exception|QuicException $exception) {
            $this->failProtocol(WebTransportHttp2Settings::WT_ERROR, $exception->getMessage());

            throw new Http3Exception('Malformed WebTransport capsule', 0, $exception);
        }
    }

    public function deliverDatagram(string $payload): void
    {
        if ($this->lifecycle->isClosed()) {
            return;
        }

        $this->datagrams->deliver($payload, $this->lifecycle->isEstablished());
    }

    public function grantMaxData(int $maxData): void
    {
        $this->flow->grantMaxData($maxData);
        $this->sendCapsule(WebTransportCapsule::MAX_DATA, VarInt::encode($maxData));
    }

    public function grantMaxStreams(bool $bidirectional, int $maxStreams): void
    {
        $this->flow->grantMaxStreams($bidirectional, $maxStreams);
        $type = $bidirectional
            ? WebTransportCapsule::MAX_STREAMS_BIDI
            : WebTransportCapsule::MAX_STREAMS_UNI;
        $this->sendCapsule($type, VarInt::encode($maxStreams));
    }

    public function grantMaxStreamData(int $streamId, int $maxStreamData): void
    {
        if ($maxStreamData < 0 || $maxStreamData > WebTransportHttp2Settings::MAX_VARINT) {
            throw new Http3Exception('WebTransport maximum stream data must be a non-negative varint');
        }

        $stream = $this->streams->get($streamId);

        if ($stream === null || !$stream->canRead() || $stream->isRemoteSendClosed()) {
            throw new Http3Exception('Unknown or inactive WebTransport stream: ' . $streamId);
        }

        if ($stream->hasSentStopSending()) {
            throw new Http3Exception('Cannot send MAX_STREAM_DATA after STOP_SENDING');
        }

        if ($maxStreamData <= $stream->receiveMaxStreamData()) {
            throw new Http3Exception('WebTransport maximum stream data must strictly increase');
        }

        $stream->grantReceiveLimit($maxStreamData);
        $this->ensureLocalStreamOpened($stream);
        $this->sendCapsule(
            WebTransportCapsule::MAX_STREAM_DATA,
            VarInt::encode($streamId) . VarInt::encode($maxStreamData),
        );
    }

    public function beforeSendData(int $length): void
    {
        if ($this->lifecycle->isClosed()) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if ($length < 0) {
            throw new Http3Exception('WebTransport write length must not be negative');
        }

        if ($this->flow->wouldExceedSendData($length)) {
            $this->sendDataBlocked();

            throw new Http3Exception('WebTransport session data limit exceeded');
        }

        $this->flow->recordSentData($length);
    }

    public function assertCanSendStreamData(Http2WebTransportStream $stream, int $length): void
    {
        if ($length < 0) {
            throw new Http3Exception('WebTransport write length must not be negative');
        }

        $sessionBlocked = $this->flow->wouldExceedSendData($length);
        $streamBlocked = $stream->sentDataBytes() + $length > $stream->sendMaxStreamData();

        if ($sessionBlocked) {
            $this->sendDataBlocked();
        }

        if ($streamBlocked) {
            $this->sendStreamDataBlocked($stream->id(), $stream->sendMaxStreamData());
        }

        if ($sessionBlocked) {
            throw new Http3Exception('WebTransport session data limit exceeded');
        }

        if ($streamBlocked) {
            throw new Http3Exception('WebTransport stream data limit exceeded');
        }
    }

    public function recordSentStreamData(int $length): void
    {
        $this->flow->recordSentData($length);
    }

    public function sendStreamDataCapsules(int $streamId, string $data, bool $fin = false): void
    {
        $streamIdBytes = VarInt::encode($streamId);
        $length = \strlen($data);
        $offset = 0;
        $markedOpened = false;

        while ($offset < $length) {
            $chunk = \substr($data, $offset, self::MAX_STREAM_DATA_CAPSULE_CHUNK);
            $offset += \strlen($chunk);
            $type = ($fin && $offset >= $length) ? WebTransportCapsule::STREAM_FIN : WebTransportCapsule::STREAM;
            $this->sendCapsule($type, $streamIdBytes . $chunk);

            if (!$markedOpened) {
                $this->markLocalStreamOpened($streamId);
                $markedOpened = true;
            }
        }
    }

    public function sendStreamFinCapsule(int $streamId): void
    {
        $this->sendCapsule(WebTransportCapsule::STREAM_FIN, VarInt::encode($streamId));
        $this->markLocalStreamOpened($streamId);
    }

    public function sendResetStreamCapsule(int $streamId, int $errorCode, int $reliableSize): void
    {
        $this->closeCodec->assertApplicationErrorCode($errorCode);

        if ($reliableSize < 0 || $reliableSize > WebTransportHttp2Settings::MAX_VARINT) {
            throw new Http3Exception('WebTransport reliable size out of range');
        }

        $this->ensureLocalStreamOpenedById($streamId);
        $this->sendCapsule(
            WebTransportCapsule::RESET_STREAM,
            VarInt::encode($streamId) . VarInt::encode($errorCode) . VarInt::encode($reliableSize),
        );
    }

    public function sendStopSendingCapsule(int $streamId, int $errorCode): void
    {
        $this->closeCodec->assertApplicationErrorCode($errorCode);
        $this->ensureLocalStreamOpenedById($streamId);
        $this->sendCapsule(
            WebTransportCapsule::STOP_SENDING,
            VarInt::encode($streamId) . VarInt::encode($errorCode),
        );
    }

    private function ensureLocalStreamOpened(Http2WebTransportStream $stream): void
    {
        if (!$stream->localInitiated || $stream->isOpenedOnTransport()) {
            return;
        }

        $this->sendCapsule(WebTransportCapsule::STREAM, VarInt::encode($stream->id()));
        $stream->markOpenedOnTransport();
    }

    private function ensureLocalStreamOpenedById(int $streamId): void
    {
        $stream = $this->streams->get($streamId);

        if ($stream !== null) {
            $this->ensureLocalStreamOpened($stream);
        }
    }

    private function markLocalStreamOpened(int $streamId): void
    {
        $stream = $this->streams->get($streamId);

        if ($stream !== null && $stream->localInitiated) {
            $stream->markOpenedOnTransport();
        }
    }

    public function releaseTransportCredit(int $bytes): void
    {
        if ($bytes <= 0 || $this->transport->isConnectStreamClosed($this->sessionId)) {
            return;
        }

        $this->transport->releaseStreamCredit($this->sessionId, $bytes);
    }

    public function removeStreamIfClosed(Http2WebTransportStream $stream): void
    {
        if ($this->streams->removeIfSame($stream)) {
            $this->flow->clearStreamDataBlocked($stream->streamId);
        }
    }

    /**
     * Decodes a chunk of coalesced/partial capsules carried in HTTP/2 DATA
     * frames and returns how many bytes of this chunk were consumed
     * synchronously (and can therefore get HTTP/2 flow-control credit now).
     */
    public function hasIncompleteCapsule(): bool
    {
        return $this->capsuleBuffer->bufferedBytes() > 0;
    }

    public function receiveCapsuleData(string $data): int
    {
        $dataLength = \strlen($data);

        if ($this->lifecycle->isClosed()) {
            return $dataLength;
        }

        if ($dataLength === 0) {
            return 0;
        }

        try {
            return $this->capsuleBuffer->receive(
                $data,
                $this->dispatcher->processCapsule(...),
                $this->isClosed(...),
                function (int $bytes): void {
                    try {
                        $this->transport->releaseStreamCredit($this->sessionId, $bytes);
                    } catch (Throwable) {
                        // Transport closed concurrently; no credit accounting remains.
                    }
                },
            );
        } catch (WebTransportHttp2ProtocolException $exception) {
            $this->failProtocol($exception->http2ErrorCode, $exception->getMessage());

            return 0;
        } catch (Http3Exception|QuicException $exception) {
            $this->failProtocol(WebTransportHttp2Settings::WT_ERROR, $exception->getMessage());

            return 0;
        }
    }

    public function assertApplicationErrorCode(int $errorCode): void
    {
        $this->closeCodec->assertApplicationErrorCode($errorCode);
    }

    private function sendCapsule(int $type, string $value): void
    {
        $this->transport->sendData(
            $this->sessionId,
            $this->sessionId,
            CapsuleCodec::encode(new Capsule($type, $value)),
            false,
        );
    }

    private function endConnectStream(): void
    {
        try {
            $this->transport->sendData($this->sessionId, $this->sessionId, '', true);
        } catch (Throwable) {
            // The CONNECT stream may already be gone or reset.
        }
    }

    /**
     * @param array<string, int> $limits
     */
    private function applyPeerHeaderLimits(array $limits): void
    {
        $this->flow->applyPeerHeaderLimits($limits);

        foreach ($this->streams->all() as $stream) {
            if (!$stream->canWrite()) {
                continue;
            }

            $isRemote = !$stream->localInitiated;

            if ($isRemote) {
                $stream->increaseSendLimit(
                    $stream->bidirectional ? $this->flow->sendMaxStreamDataRemoteBidi() : 0,
                );
            } else {
                $stream->increaseSendLimit(
                    $stream->bidirectional
                        ? $this->flow->sendMaxStreamDataLocalBidi()
                        : $this->flow->sendMaxStreamDataUni(),
                );
            }
        }
    }

    private function markDraining(?int $errorCode, string $reason): void
    {
        $this->lifecycle->markDraining($this, $errorCode, $reason);
    }

    private function finishClose(?int $errorCode, string $reason, bool $byPeer): void
    {
        if (!$this->lifecycle->finishClose($errorCode, $reason, $byPeer)) {
            return;
        }

        $this->datagrams->clear();
        $this->blockedEvents->clear();
        $this->capsuleBuffer->reset();

        foreach ($this->streams->allWithPending() as $stream) {
            $stream->discardPendingEvents();
        }

        $callbacks = $this->lifecycle->takeClosedCallbacks();
        $this->streams->clear();
        $this->flow->clearAllStreamDataBlocked();

        foreach ($callbacks as $callback) {
            $callback($this);
        }
    }

    private function failProtocol(int $http2ErrorCode, string $message): void
    {
        if ($this->lifecycle->isClosed()) {
            return;
        }

        $this->lifecycle->recordProtocolError($http2ErrorCode);
        $reason = $this->closeCodec->truncateReason($message);

        try {
            $this->sendCapsule(
                WebTransportCapsule::CLOSE_SESSION,
                $this->closeCodec->encodePayload($http2ErrorCode, $reason),
            );
        } catch (Throwable) {
            // Best effort before resetting the CONNECT stream.
        }

        $this->finishClose($http2ErrorCode, $reason, false);
    }

    private function assertOpen(): void
    {
        if ($this->lifecycle->isClosed()) {
            throw new Http3Exception('WebTransport session is closed');
        }
    }
}
