<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use Renesans\Quic\Http3\Internal\Http3HeaderSupport;
use Renesans\Quic\Http3\Internal\Http3PushManager;
use Renesans\Quic\Http3\Internal\Http3QpackController;
use Renesans\Quic\Http3\Internal\Http3WriteScheduler;
use Renesans\Quic\Http3\Internal\VarIntReader;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\WebTransportSession;

/**
 * Minimal HTTP/3 connection layer over QuicConnection, with QPACK literal
 * headers, extended CONNECT and WebTransport-h3 draft session support.
 */
final class Http3Connection
{
    private readonly Http3WriteScheduler $writes;

    private readonly Http3QpackController $qpack;

    private readonly Http3PushManager $pushes;

    private const int KIND_PENDING = 0;
    private const int KIND_CONTROL = 1;
    private const int KIND_REQUEST = 2;
    private const int KIND_WT = 3;
    private const int KIND_IGNORED = 4;
    private const int KIND_QPACK_ENCODER = 5;
    private const int KIND_QPACK_DECODER = 6;
    private const int KIND_PUSH = 7;

    public const int DEFAULT_MAX_PUSH_ID = 100;

    private const int ERROR_REQUEST_CANCELLED = 0x010C;

    private bool $initialized = false;

    private bool $ready = false;

    private int $controlStreamId = 0;

    /** @var array<int, int> */
    private array $localSettings;

    /** @var array<int, int> */
    private array $peerSettings = [];

    /** @var array<int, int> */
    private array $streamKinds = [];

    /** @var array<int, string> */
    private array $streamBuffers = [];

    /** @var array<int, bool> */
    private array $streamFins = [];

    /** @var array<int, Http3FrameParser> */
    private array $streamParsers = [];

    /** @var array<int, int> */
    private array $streamSessions = [];

    /** @var array<int, Http3Request> */
    private array $requests = [];

    /** @var array<int, Http3Response> */
    private array $responses = [];

    /** @var array<int, list<callable(Http3Response): void>> */
    private array $responseCallbacks = [];

    /** @var list<callable(Http3Request): void> */
    private array $requestCallbacks = [];

    /** @var list<callable(Http3Connection): void> */
    private array $readyCallbacks = [];

    /** @var array<int, WebTransportSession> */
    private array $webTransportSessions = [];

    /** @var array<int, list<string>> */
    private array $pendingDatagrams = [];

    /** @var array<int, list<array{streamId: int, bidirectional: bool, data: string, fin: bool, header: bool}>> */
    private array $pendingWtStreamEvents = [];

    /** @var array<int, CapsuleDecoder> */
    private array $capsuleDecoders = [];

    private ?WebTransportSession $pendingClientWtSession = null;

    private ?bool $webTransportSupported = null;

    private ?int $localGoAwayStreamId = null;

    private int $localGoAwayErrorCode = 0;

    private ?int $peerGoAwayStreamId = null;

    private int $peerGoAwayErrorCode = 0;

    /** @var list<callable(int, int): void> */
    private array $goAwayCallbacks = [];

    /** @var array<int, int> Stream ID => cancellation error code. */
    private array $cancelledStreams = [];

    /** @var array<int, int> Stream ID => STOP_SENDING error code. */
    private array $stoppedStreams = [];

    /** @var list<callable(int, int): void> */
    private array $cancelCallbacks = [];

    /**
     * @param array<int, int>|null $settings
     */
    public function __construct(
        private readonly QuicConnection $quic,
        private readonly bool $isServer,
        ?array $settings = null,
    ) {
        $this->writes = new Http3WriteScheduler();
        $this->localSettings = $settings ?? [
            Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_ENABLED => 1,
            Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 100,
            Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 100,
            Http3Setting::WT_INITIAL_MAX_DATA => 1_048_576,
        ];
        $this->qpack = new Http3QpackController(
            $this->quic,
            $this->localSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0,
            function (int $streamId): void {
                $this->streamKinds[$streamId] = self::KIND_IGNORED;
            },
        );
        $this->pushes = new Http3PushManager(self::DEFAULT_MAX_PUSH_ID);
        $this->quic->onStreamData($this->handleStreamData(...));
        $this->quic->onDatagram($this->handleDatagram(...));
        $this->quic->onStreamReset(function (int $streamId, int $errorCode, ?int $reliableSize): void {
            if (!isset($this->cancelledStreams[$streamId])) {
                $this->handleStreamReset($streamId, $errorCode, $reliableSize ?? 0);
            }
        });
        $this->quic->onStopSending(function (int $streamId, int $errorCode): void {
            if (!isset($this->stoppedStreams[$streamId])) {
                $this->handleStopSending($streamId, $errorCode);
            }
        });
        $this->quic->onConnected(function (): void {
            $this->initialize();
        });

        if ($this->quic->isConnected()) {
            $this->initialize();
        }
    }

    public function isServer(): bool
    {
        return $this->isServer;
    }

    public function quic(): QuicConnection
    {
        return $this->quic;
    }

    public function isReady(): bool
    {
        return $this->ready;
    }

    /**
     * @return array<int, int>
     */
    public function peerSettings(): array
    {
        return $this->peerSettings;
    }

    /**
     * @return array<int, int>
     */
    public function localSettings(): array
    {
        return $this->localSettings;
    }

    /**
     * @param callable(Http3Request): void $callback
     */
    public function onRequest(callable $callback): self
    {
        $this->requestCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(Http3Connection): void $callback
     */
    public function onReady(callable $callback): self
    {
        if ($this->ready) {
            $callback($this);

            return $this;
        }

        $this->readyCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param array<string|int, mixed> $headers
     * @param (callable(Http3Response): void)|null $onResponse
     */
    public function request(
        string $method,
        string $path,
        array $headers = [],
        string $body = '',
        bool $fin = true,
        ?string $protocol = null,
        ?callable $onResponse = null,
        string $authority = 'localhost',
        bool $schemeHttps = true,
        bool $defer = false,
    ): int {
        $this->assertInitialized();

        if ($this->localGoAwayStreamId !== null || $this->peerGoAwayStreamId !== null) {
            throw new Http3Exception('HTTP/3 connection is going away');
        }

        $streamId = $this->quic->openBidirectionalStream();
        $pairs = [
            [':method', $method],
            [':scheme', $schemeHttps ? 'https' : 'http'],
            [':authority', $authority],
            [':path', $path],
        ];

        if ($protocol !== null) {
            $pairs[] = [':protocol', $protocol];
        }

        foreach (Http3HeaderSupport::normalize($headers) as $pair) {
            $pairs[] = $pair;
        }

        $bytes = Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, $this->qpack->encodeHeaderSection($pairs, $this->peerSettings));

        if ($body !== '') {
            $bytes .= Http3FrameCodec::encodeFrame(Http3FrameType::DATA, $body);
        }

        $this->registerRequestStream($streamId, $onResponse);
        $this->recordPriorityFromPairs($streamId, $pairs);

        if ($defer) {
            $this->queueStreamData($streamId, $bytes, $fin);
        } else {
            $this->quic->writeStream($streamId, $bytes, $fin);
        }

        return $streamId;
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public function respond(
        int $streamId,
        int $status,
        array $headers = [],
        string $body = '',
        bool $fin = true,
    ): void {
        $pairs = [[':status', (string) $status]];

        foreach (Http3HeaderSupport::normalize($headers) as $pair) {
            $pairs[] = $pair;
        }

        $bytes = Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, $this->qpack->encodeHeaderSection($pairs, $this->peerSettings));

        if ($body !== '') {
            $bytes .= Http3FrameCodec::encodeFrame(Http3FrameType::DATA, $body);
        }

        $this->recordPriorityFromPairs($streamId, $pairs);
        $this->quic->writeStream($streamId, $bytes, $fin);
    }

    /**
     * Sends a server push: PUSH_PROMISE on the request stream and the pushed
     * response on a new server-initiated unidirectional push stream.
     *
     * @param array<string|int, mixed> $headers Request headers for the promised request.
     * @param array<string|int, mixed> $responseHeaders Additional response headers.
     * @return int The push ID assigned to this push.
     */
    public function pushPromise(
        int $requestStreamId,
        string $method,
        string $path,
        array $headers = [],
        string $body = '',
        bool $fin = true,
        int $status = 200,
        array $responseHeaders = [],
        string $authority = 'localhost',
        bool $schemeHttps = true,
    ): int {
        if (!$this->isServer) {
            throw new Http3Exception('Only server can send HTTP/3 PUSH_PROMISE');
        }

        $this->assertInitialized();

        if ($this->isGoingAway()) {
            throw new Http3Exception('HTTP/3 connection is going away');
        }

        if ($requestStreamId < 0 || ($requestStreamId & 0x03) !== 0x00) {
            throw new Http3Exception('PUSH_PROMISE must be sent on a client-initiated bidirectional request stream');
        }

        if (!isset($this->requests[$requestStreamId])) {
            throw new Http3Exception('PUSH_PROMISE references an unknown request stream');
        }

        if (!$this->pushes->canSendPush()) {
            throw new Http3Exception('Peer has not allowed HTTP/3 server push');
        }

        if ($status < 100) {
            throw new Http3Exception('Pushed response must have a valid :status');
        }

        $pushId = $this->pushes->allocatePushId();
        $scheme = $schemeHttps ? 'https' : 'http';
        $promisePairs = [
            [':method', $method],
            [':scheme', $scheme],
            [':authority', $authority],
            [':path', $path],
        ];

        foreach (Http3HeaderSupport::normalize($headers) as $pair) {
            $promisePairs[] = $pair;
        }

        $responsePairs = [[':status', (string) $status]];

        foreach (Http3HeaderSupport::normalize($responseHeaders) as $pair) {
            $responsePairs[] = $pair;
        }

        $promiseFrame = Http3FrameCodec::encodeFrame(
            Http3FrameType::PUSH_PROMISE,
            VarInt::encode($pushId) . $this->qpack->encodeHeaderSection($promisePairs, $this->peerSettings),
        );
        $pushBytes = Http3FrameCodec::encodeFrame(
            Http3FrameType::HEADERS,
            $this->qpack->encodeHeaderSection($responsePairs, $this->peerSettings),
        );

        if ($body !== '') {
            $pushBytes .= Http3FrameCodec::encodeFrame(Http3FrameType::DATA, $body);
        }

        $pushStreamId = $this->quic->openUnidirectionalStream();
        $this->streamKinds[$pushStreamId] = self::KIND_IGNORED;
        $this->quic->writeStream(
            $pushStreamId,
            VarInt::encode(0x01) . VarInt::encode($pushId) . $pushBytes,
            $fin,
        );
        $this->quic->writeStream($requestStreamId, $promiseFrame, false);

        $priority = Http3HeaderSupport::priorityFromPairs($promisePairs) ?? Http3Priority::default();
        $this->pushes->recordOutgoingPush(
            $pushId,
            $requestStreamId,
            $method,
            $path,
            $authority,
            $scheme,
            Http3HeaderSupport::regular($promisePairs),
            $priority,
            $pushStreamId,
            $status,
            Http3HeaderSupport::regular($responsePairs),
            $body,
            $fin,
        );

        return $pushId;
    }

    /**
     * @param callable(Http3Push): void $callback Receives a push when its PUSH_PROMISE is decoded.
     */
    public function onPushPromise(callable $callback): self
    {
        $this->pushes->onPushPromise($callback);

        return $this;
    }

    /**
     * @param callable(Http3Push): void $callback Receives a push when its response HEADERS are decoded.
     */
    public function onPush(callable $callback): self
    {
        $this->pushes->onPush($callback);

        return $this;
    }

    public function push(int $pushId): ?Http3Push
    {
        return $this->pushes->push($pushId);
    }

    /**
     * @return array<int, Http3Push>
     */
    public function pushes(): array
    {
        return $this->pushes->pushes();
    }

    public function nextPushId(): int
    {
        return $this->pushes->nextPushId();
    }

    public function peerMaxPushId(): ?int
    {
        return $this->pushes->peerMaxPushId();
    }

    public function localMaxPushId(): int
    {
        return $this->pushes->localMaxPushId();
    }

    public function sendMaxPushId(int $maxPushId): void
    {
        if ($this->isServer) {
            throw new Http3Exception('Only clients send HTTP/3 MAX_PUSH_ID');
        }

        if ($maxPushId < 0) {
            throw new Http3Exception('MAX_PUSH_ID must not be negative');
        }

        if ($maxPushId < $this->pushes->localMaxPushId() && $this->pushes->hasSentMaxPushId()) {
            throw new Http3Exception('MAX_PUSH_ID must not decrease');
        }

        $this->assertInitialized();
        $this->quic->writeStream(
            $this->controlStreamId,
            Http3FrameCodec::encodeFrame(Http3FrameType::MAX_PUSH_ID, VarInt::encode($maxPushId)),
            false,
        );
        $this->pushes->markLocalMaxPushId($maxPushId);
    }

    /**
     * Cancels a server push: clients send CANCEL_PUSH, servers abort the push stream.
     */
    public function cancelPush(int $pushId, int $errorCode = self::ERROR_REQUEST_CANCELLED): void
    {
        if ($pushId < 0) {
            throw new Http3Exception('Push ID must not be negative');
        }

        $this->assertInitialized();

        if ($this->isServer) {
            $this->cancelServerPush($pushId, $errorCode);

            return;
        }

        if ($pushId > $this->pushes->localMaxPushId()) {
            throw new Http3Exception('Push ID exceeds MAX_PUSH_ID');
        }

        $this->quic->writeStream(
            $this->controlStreamId,
            Http3FrameCodec::encodeFrame(Http3FrameType::CANCEL_PUSH, VarInt::encode($pushId)),
            false,
        );

        $streamId = $this->pushes->markClientCancelled($pushId, $errorCode);

        if ($streamId !== null) {
            $this->quic->stopSending($streamId, $errorCode);
        }
    }

    public function setStreamPriority(int $streamId, int $urgency, bool $incremental = false): void
    {
        if ($streamId < 0) {
            throw new Http3Exception('HTTP/3 stream ID must not be negative');
        }

        $priority = new Http3Priority($urgency, $incremental);
        $this->writes->setPriority($streamId, $priority);
        $this->quic->setStreamPriority($streamId, $priority->urgency, $priority->incremental);
    }

    /**
     * @return array{urgency: int, incremental: bool}
     */
    public function streamPriority(int $streamId): array
    {
        return $this->writes->priority($streamId)->toArray();
    }

    public function streamPriorityObject(int $streamId): Http3Priority
    {
        return $this->writes->priority($streamId);
    }

    /**
     * Queues stream data for priority-ordered delivery through flushPendingWrites()/flush().
     */
    public function queueStreamData(int $streamId, string $data, bool $fin = false): void
    {
        if ($streamId < 0) {
            throw new Http3Exception('HTTP/3 stream ID must not be negative');
        }

        $priority = $this->writes->priority($streamId);
        $this->quic->setStreamPriority($streamId, $priority->urgency, $priority->incremental);
        $this->writes->queue($streamId, $data, $fin);
    }

    /**
     * @return list<int> Stream IDs in the order they will be written.
     */
    public function pendingWriteStreamIds(): array
    {
        return $this->writes->pendingStreamIds();
    }

    public function flushPendingWrites(): int
    {
        $writes = $this->writes->drain();

        foreach ($writes as $entry) {
            $this->quic->setStreamPriority(
                $entry['streamId'],
                $entry['priority']->urgency,
                $entry['priority']->incremental,
            );
            $this->quic->writeStream($entry['streamId'], $entry['data'], $entry['fin']);
        }

        return \count($writes);
    }

    /**
     * Sends an HTTP/3 GOAWAY frame and rejects new locally initiated requests.
     */
    public function goAway(int $id, int $errorCode = 0): void
    {
        if ($id < 0 || $errorCode < 0) {
            throw new Http3Exception('GOAWAY identifiers and error codes must not be negative');
        }

        $this->assertInitialized();
        $payload = VarInt::encode($id) . VarInt::encode($errorCode);
        $this->quic->writeStream(
            $this->controlStreamId,
            Http3FrameCodec::encodeFrame(Http3FrameType::GOAWAY, $payload),
            false,
        );
        $this->localGoAwayStreamId = $id;
        $this->localGoAwayErrorCode = $errorCode;
    }

    /**
     * @param callable(int, int): void $callback Receives GOAWAY stream ID and error code.
     */
    public function onGoAway(callable $callback): self
    {
        $this->goAwayCallbacks[] = $callback;

        if ($this->peerGoAwayStreamId !== null) {
            $callback($this->peerGoAwayStreamId, $this->peerGoAwayErrorCode);
        }

        return $this;
    }

    public function isGoingAway(): bool
    {
        return $this->localGoAwayStreamId !== null || $this->peerGoAwayStreamId !== null;
    }

    public function localGoAwayStreamId(): ?int
    {
        return $this->localGoAwayStreamId;
    }

    public function localGoAwayErrorCode(): int
    {
        return $this->localGoAwayErrorCode;
    }

    public function peerGoAwayStreamId(): ?int
    {
        return $this->peerGoAwayStreamId;
    }

    public function peerGoAwayErrorCode(): int
    {
        return $this->peerGoAwayErrorCode;
    }

    /**
     * @param callable(int, int): void $callback Receives cancelled stream ID and error code.
     */
    public function onCancel(callable $callback): self
    {
        $this->cancelCallbacks[] = $callback;

        return $this;
    }

    public function cancelStream(int $streamId, int $errorCode = 0): void
    {
        $this->assertInitialized();
        $this->quic->resetStream($streamId, $errorCode);
        $this->propagateStreamReset($streamId, $errorCode, 0);
    }

    public function stopStream(int $streamId, int $errorCode = 0): void
    {
        $this->assertInitialized();
        $this->quic->stopSending($streamId, $errorCode);
        $this->handleStopSending($streamId, $errorCode);
    }

    public function handleStreamReset(int $streamId, int $errorCode, int $reliableSize = 0): void
    {
        if (!$this->acceptsApplicationData()) {
            return;
        }

        $this->propagateStreamReset($streamId, $errorCode, $reliableSize);
    }

    public function handleStopSending(int $streamId, int $errorCode = 0): void
    {
        if (!$this->acceptsApplicationData()) {
            return;
        }

        $this->stoppedStreams[$streamId] = $errorCode;
        $this->propagateStreamReset($streamId, $errorCode, 0);
    }

    /**
     * Propagates RESET_STREAM/RESET_STREAM_AT observed by QuicConnection to HTTP/3
     * request callbacks and WebTransport streams.
     */
    public function pollStreamCancellations(): void
    {
        if (!$this->acceptsApplicationData()) {
            return;
        }

        $streamIds = [
            ...\array_keys($this->requests),
            ...\array_keys($this->responses),
            ...\array_keys($this->streamSessions),
        ];

        foreach ($this->streamKinds as $streamId => $kind) {
            if ($kind === self::KIND_REQUEST || $kind === self::KIND_WT) {
                $streamIds[] = $streamId;
            }
        }

        foreach (\array_unique($streamIds) as $streamId) {
            if (isset($this->cancelledStreams[$streamId])) {
                continue;
            }

            if ($this->quic->isStreamReset($streamId)) {
                $this->handleStreamReset($streamId, 0, 0);
            }
        }
    }

    public function isStreamCancelled(int $streamId): bool
    {
        return isset($this->cancelledStreams[$streamId]);
    }

    public function cancelledErrorCode(int $streamId): ?int
    {
        return $this->cancelledStreams[$streamId] ?? null;
    }

    public function isStreamStopped(int $streamId): bool
    {
        return isset($this->stoppedStreams[$streamId]);
    }

    /**
     * @return array<int, int>
     */
    public function cancelledStreams(): array
    {
        return $this->cancelledStreams;
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public function openWebTransportSession(string $authority, string $path, array $headers = []): WebTransportSession
    {
        if ($this->isServer) {
            throw new Http3Exception('Server cannot initiate a WebTransport session');
        }

        if (!$this->ready) {
            throw new Http3Exception('HTTP/3 peer SETTINGS are not available');
        }

        if (!$this->supportsWebTransport()) {
            throw new Http3Exception('Peer does not advertise WebTransport over HTTP/3 support');
        }

        $streamId = $this->request(
            'CONNECT',
            $path,
            $headers,
            '',
            false,
            'webtransport-h3',
            null,
            $authority,
        );
        $session = new WebTransportSession($this, $streamId, false);
        $this->webTransportSessions[$streamId] = $session;
        $this->pendingClientWtSession = $session;

        return $session;
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public function acceptWebTransport(Http3Request $request, array $headers = []): WebTransportSession
    {
        if (!$this->isServer) {
            throw new Http3Exception('Only server can accept WebTransport sessions');
        }

        if ($request->protocol !== 'webtransport-h3') {
            throw new Http3Exception('Request is not a WebTransport-h3 extended CONNECT');
        }

        $sessionId = $request->streamId;

        if (($sessionId & 0x03) !== 0x00) {
            throw new Http3Exception('WebTransport session ID must be a client-initiated bidirectional stream');
        }

        $session = new WebTransportSession($this, $sessionId, true);
        $this->registerWebTransportSession($session);
        $session->markEstablished();
        $this->respond($sessionId, 200, $headers, '', false);

        return $session;
    }

    public function registerWebTransportSession(WebTransportSession $session): void
    {
        $id = $session->sessionId;
        $this->webTransportSessions[$id] = $session;

        if (isset($this->pendingDatagrams[$id])) {
            foreach ($this->pendingDatagrams[$id] as $payload) {
                $session->deliverDatagram($payload);
            }

            unset($this->pendingDatagrams[$id]);
        }

        if (isset($this->pendingWtStreamEvents[$id])) {
            foreach ($this->pendingWtStreamEvents[$id] as $event) {
                if ($event['header']) {
                    $session->acceptRemoteStream(
                        $event['streamId'],
                        $event['bidirectional'],
                        $event['data'],
                        $event['fin'],
                    );
                } else {
                    $session->receiveStreamData($event['streamId'], $event['data'], $event['fin']);
                }
            }

            unset($this->pendingWtStreamEvents[$id]);
        }
    }

    public function unregisterWebTransportSession(int $sessionId): void
    {
        unset($this->webTransportSessions[$sessionId]);
    }

    public function webTransportSession(int $sessionId): ?WebTransportSession
    {
        return $this->webTransportSessions[$sessionId] ?? null;
    }

    public function supportsWebTransport(): bool
    {
        if ($this->webTransportSupported === true) {
            return true;
        }

        if (!$this->ready) {
            return false;
        }

        if (($this->peerSettings[Http3Setting::ENABLE_CONNECT_PROTOCOL] ?? 0) !== 1
            || ($this->peerSettings[Http3Setting::H3_DATAGRAM] ?? 0) !== 1
            || ($this->peerSettings[Http3Setting::WT_ENABLED] ?? 0) !== 1
        ) {
            return false;
        }

        $transport = $this->quic->peerTransportParameters();

        if ($transport === null || $transport->maxDatagramFrameSize === null || $transport->maxDatagramFrameSize <= 0) {
            return false;
        }

        $this->webTransportSupported = true;

        return true;
    }

    public function openBidirectionalStream(): int
    {
        return $this->quic->openBidirectionalStream();
    }

    public function openUnidirectionalStream(): int
    {
        return $this->quic->openUnidirectionalStream();
    }

    public function writeStream(int $streamId, string $data, bool $fin = false): void
    {
        $this->quic->writeStream($streamId, $data, $fin);
    }

    public function finishStream(int $streamId): void
    {
        $this->quic->writeStream($streamId, '', true);
    }

    /**
     * @return list<string>
     */
    public function flush(): array
    {
        $this->flushPendingWrites();

        return $this->quic->flush();
    }

    public function registerWebTransportStream(int $sessionId, int $streamId): void
    {
        $this->streamKinds[$streamId] = self::KIND_WT;
        $this->streamSessions[$streamId] = $sessionId;
    }

    public function sendWebTransportDatagram(int $sessionId, string $payload): void
    {
        if (($sessionId & 0x03) !== 0x00) {
            throw new Http3Exception('Invalid WebTransport session ID');
        }

        if (!$this->supportsWebTransport()) {
            throw new Http3Exception('WebTransport datagrams are not negotiated');
        }

        $quarterStreamId = \intdiv($sessionId, 4);

        if ($quarterStreamId >= 0 && $quarterStreamId < 64) {
            $prefix = \chr($quarterStreamId);
        } elseif ($quarterStreamId >= 0 && $quarterStreamId < 16_384) {
            $prefix = \chr((0x40 | ($quarterStreamId >> 8)) & 0xFF) . \chr($quarterStreamId & 0xFF);
        } else {
            $prefix = VarInt::encode($quarterStreamId);
        }

        $this->quic->sendDatagram($prefix . $payload);
    }

    public function sendWebTransportCapsule(int $sessionId, int $type, string $value): void
    {
        $frame = Http3FrameCodec::encodeFrame(
            Http3FrameType::DATA,
            CapsuleCodec::encode(new Capsule($type, $value)),
        );
        $this->quic->writeStream($sessionId, $frame, false);
    }

    public function resetWebTransportStream(int $sessionId, int $streamId, int $errorCode, int $reliableSize): void
    {
        $this->quic->resetStreamAt($streamId, $errorCode, $reliableSize);
    }

    private function initialize(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;
        $this->controlStreamId = $this->quic->openUnidirectionalStream();
        $this->streamKinds[$this->controlStreamId] = self::KIND_IGNORED;
        $settings = Http3FrameCodec::encodeFrame(
            Http3FrameType::SETTINGS,
            Http3Settings::encode($this->localSettings),
        );
        $controlPayload = VarInt::encode(0x00) . $settings;

        if (!$this->isServer) {
            $controlPayload .= Http3FrameCodec::encodeFrame(
                Http3FrameType::MAX_PUSH_ID,
                VarInt::encode($this->pushes->localMaxPushId()),
            );
            $this->pushes->markLocalMaxPushId($this->pushes->localMaxPushId());
        }

        $this->quic->setStreamPriority($this->controlStreamId, 0, false);
        $this->quic->writeStream($this->controlStreamId, $controlPayload, false);
    }

    /**
     * Application/HTTP3 streams are accepted once the QUIC handshake is
     * complete or when the server has authenticated and accepted a 0-RTT
     * ticket (validated PSK/replay cache and early traffic keys).
     */
    private function acceptsApplicationData(): bool
    {
        return $this->quic->isConnected() || $this->quic->isEarlyDataAuthenticated();
    }

    private function handleStreamData(int $streamId, string $data, bool $fin): void
    {
        if (!$this->acceptsApplicationData()) {
            return;
        }

        $kind = $this->streamKinds[$streamId] ?? self::KIND_PENDING;

        switch ($kind) {
            case self::KIND_PENDING:
                $this->streamKinds[$streamId] = self::KIND_PENDING;
                $this->streamBuffers[$streamId] = ($this->streamBuffers[$streamId] ?? '') . $data;
                $this->streamFins[$streamId] = ($this->streamFins[$streamId] ?? false) || $fin;
                $this->classifyRemoteStream($streamId);

                return;
            case self::KIND_IGNORED:
                return;
            case self::KIND_WT:
                $this->routeWebTransportData($streamId, $data, $fin);

                return;
            case self::KIND_CONTROL:
                $this->processControlData($streamId, $data);

                return;
            case self::KIND_QPACK_ENCODER:
                $this->processQpackEncoderData($data);

                return;
            case self::KIND_QPACK_DECODER:
                $this->qpack->feedDecoderStream($data, $this->peerSettings);

                return;
            case self::KIND_PUSH:
                $pushId = $this->pushes->pushIdForStream($streamId);

                if ($pushId === null) {
                    throw new Http3Exception('Unknown HTTP/3 push stream');
                }

                $this->processPushStreamData($streamId, $pushId, $data, $fin);

                return;
            case self::KIND_REQUEST:
                $this->processRequestStreamData($streamId, $data, $fin);

                return;
        }
    }

    private function classifyRemoteStream(int $streamId): void
    {
        $buffer = $this->streamBuffers[$streamId] ?? '';
        $fin = $this->streamFins[$streamId] ?? false;
        $consumed = 0;
        $first = VarIntReader::tryRead($buffer, 0, $consumed);

        if ($first === null) {
            return;
        }

        $streamIdBits = $streamId & 0x03;
        $isUnidirectional = ($streamIdBits & 0x02) !== 0;
        $remoteInitiated = ($streamId & 1) === ($this->isServer ? 0 : 1);

        if (!$remoteInitiated) {
            $this->streamKinds[$streamId] = self::KIND_IGNORED;
            unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);

            return;
        }

        if ($isUnidirectional) {
            if ($first === 0x01) {
                if ($this->isServer) {
                    throw new Http3Exception('Client cannot open HTTP/3 push stream');
                }

                $consumedPush = 0;
                $pushId = VarIntReader::tryRead($buffer, $consumed, $consumedPush);

                if ($pushId === null) {
                    return;
                }

                if ($pushId > $this->pushes->localMaxPushId()) {
                    throw new Http3Exception('HTTP/3 push ID exceeds MAX_PUSH_ID');
                }

                $this->pushes->registerPushStream($streamId, $pushId);
                $this->streamKinds[$streamId] = self::KIND_PUSH;
                $this->streamParsers[$streamId] = new Http3FrameParser();
                $remaining = \substr($buffer, $consumed + $consumedPush);
                unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
                $this->processPushStreamData($streamId, $pushId, $remaining, $fin);

                return;
            }

            if ($first === 0x00) {
                $this->streamKinds[$streamId] = self::KIND_CONTROL;
                $this->streamParsers[$streamId] = new Http3FrameParser();
                $remaining = \substr($buffer, $consumed);
                unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
                $this->processControlData($streamId, $remaining);

                return;
            }

            if ($first === 0x02) {
                $this->streamKinds[$streamId] = self::KIND_QPACK_ENCODER;
                $remaining = \substr($buffer, $consumed);
                unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
                $this->processQpackEncoderData($remaining);

                return;
            }

            if ($first === 0x03) {
                $this->streamKinds[$streamId] = self::KIND_QPACK_DECODER;
                $remaining = \substr($buffer, $consumed);
                unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
                $this->qpack->feedDecoderStream($remaining, $this->peerSettings);

                return;
            }

            if ($first === 0x54) {
                $consumedSession = 0;
                $sessionId = VarIntReader::tryRead($buffer, $consumed, $consumedSession);

                if ($sessionId === null) {
                    return;
                }

                $this->streamKinds[$streamId] = self::KIND_WT;
                $this->streamSessions[$streamId] = $sessionId;
                $headerLength = $consumed + $consumedSession;
                $remaining = $headerLength >= \strlen($buffer) ? '' : \substr($buffer, $headerLength);
                unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
                $this->openAndRouteWebTransportStream($streamId, $sessionId, false, $remaining, $fin, $headerLength);

                return;
            }

            $this->streamKinds[$streamId] = self::KIND_IGNORED;
            unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);

            return;
        }

        if ($first === 0x41) {
            $consumedSession = 0;
            $sessionId = VarIntReader::tryRead($buffer, $consumed, $consumedSession);

            if ($sessionId === null) {
                return;
            }

            $this->streamKinds[$streamId] = self::KIND_WT;
            $this->streamSessions[$streamId] = $sessionId;
            $headerLength = $consumed + $consumedSession;
            $remaining = $headerLength >= \strlen($buffer) ? '' : \substr($buffer, $headerLength);
            unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
            $this->openAndRouteWebTransportStream($streamId, $sessionId, true, $remaining, $fin, $headerLength);

            return;
        }

        if (!$this->isServer) {
            throw new Http3Exception('Unexpected server-initiated bidirectional stream');
        }

        if (!$this->ready) {
            return;
        }

        $this->streamKinds[$streamId] = self::KIND_REQUEST;
        $this->streamParsers[$streamId] = new Http3FrameParser();
        unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
        $this->processRequestStreamData($streamId, $buffer, $fin);
    }

    private function flushPendingRemoteStreams(): void
    {
        foreach (\array_keys($this->streamKinds) as $streamId) {
            if ($this->streamKinds[$streamId] !== self::KIND_PENDING) {
                continue;
            }

            if (($this->streamBuffers[$streamId] ?? '') === '' && !($this->streamFins[$streamId] ?? false)) {
                continue;
            }

            $this->classifyRemoteStream($streamId);
        }
    }

    private function openAndRouteWebTransportStream(
        int $streamId,
        int $sessionId,
        bool $bidirectional,
        string $data,
        bool $fin,
        int $headerLength,
    ): void {
        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session === null) {
            $this->pendingWtStreamEvents[$sessionId][] = [
                'streamId' => $streamId,
                'bidirectional' => $bidirectional,
                'data' => $data,
                'fin' => $fin,
                'header' => true,
            ];

            return;
        }

        $session->acceptRemoteStream($streamId, $bidirectional, $data, $fin, $headerLength);
    }

    private function routeWebTransportData(int $streamId, string $data, bool $fin): void
    {
        if ($this->quic->isStreamReset($streamId) && !isset($this->cancelledStreams[$streamId])) {
            $this->handleStreamReset($streamId, 0, 0);

            return;
        }

        $sessionId = $this->streamSessions[$streamId] ?? null;

        if ($sessionId === null) {
            throw new Http3Exception('WebTransport stream has no session');
        }

        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session === null) {
            $this->pendingWtStreamEvents[$sessionId][] = [
                'streamId' => $streamId,
                'bidirectional' => false,
                'data' => $data,
                'fin' => $fin,
                'header' => false,
            ];

            return;
        }

        $session->receiveStreamData($streamId, $data, $fin);
    }

    private function processControlData(int $streamId, string $data): void
    {
        $parser = $this->streamParsers[$streamId] ?? new Http3FrameParser();
        $this->streamParsers[$streamId] = $parser;

        foreach ($parser->push($data) as $frame) {
            if ($frame->type === Http3FrameType::SETTINGS) {
                $this->peerSettings = Http3Settings::decode($frame->payload);
                $this->ready = true;
                $this->webTransportSupported = null;

                $this->qpack->setPeerMaxTableCapacity(
                    $this->peerSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0,
                );

                foreach ($this->readyCallbacks as $callback) {
                    $callback($this);
                }

                $this->readyCallbacks = [];
                $this->flushPendingRemoteStreams();
            }

            if ($frame->type === Http3FrameType::GOAWAY) {
                $offset = 0;

                try {
                    $goAwayId = VarInt::decode($frame->payload, $offset);
                    $goAwayErrorCode = VarInt::decode($frame->payload, $offset);
                } catch (QuicException) {
                    throw new Http3Exception('Malformed HTTP/3 GOAWAY frame');
                }

                if ($offset !== \strlen($frame->payload)) {
                    throw new Http3Exception('Trailing bytes in HTTP/3 GOAWAY frame');
                }

                $this->peerGoAwayStreamId = $goAwayId;
                $this->peerGoAwayErrorCode = $goAwayErrorCode;

                foreach ($this->goAwayCallbacks as $callback) {
                    $callback($goAwayId, $goAwayErrorCode);
                }
            }

            if ($frame->type === Http3FrameType::MAX_PUSH_ID) {
                if (!$this->isServer) {
                    throw new Http3Exception('Server must not send HTTP/3 MAX_PUSH_ID');
                }

                $maxPushId = VarIntReader::decodeSingle($frame->payload, 'MAX_PUSH_ID');

                $peerMaxPushId = $this->pushes->peerMaxPushId();

                if ($peerMaxPushId !== null && $maxPushId < $peerMaxPushId) {
                    throw new Http3Exception('HTTP/3 MAX_PUSH_ID decreased');
                }

                $this->pushes->setPeerMaxPushId($maxPushId);
            }

            if ($frame->type === Http3FrameType::CANCEL_PUSH) {
                if (!$this->isServer) {
                    throw new Http3Exception('Server must not send HTTP/3 CANCEL_PUSH');
                }

                $pushId = VarIntReader::decodeSingle($frame->payload, 'CANCEL_PUSH');

                if ($pushId >= $this->pushes->nextPushId()) {
                    throw new Http3Exception('CANCEL_PUSH references a push ID that was not promised');
                }

                $this->cancelServerPush($pushId, self::ERROR_REQUEST_CANCELLED);
            }
        }
    }

    private function processRequestStreamData(int $streamId, string $data, bool $fin): void
    {
        if (!$this->ready || !$this->acceptsApplicationData()) {
            return;
        }

        $parser = $this->streamParsers[$streamId] ?? new Http3FrameParser();
        $this->streamParsers[$streamId] = $parser;

        foreach ($parser->push($data) as $frame) {
            if ($frame->type === Http3FrameType::PUSH_PROMISE) {
                if ($this->isServer) {
                    throw new Http3Exception('Server must not receive HTTP/3 PUSH_PROMISE');
                }

                $this->handlePushPromiseFrame($streamId, $frame->payload);

                continue;
            }

            if ($frame->type === Http3FrameType::HEADERS) {
                $headers = $this->qpack->decodeHeaderSection($streamId, $frame->payload, 'headers');

                if ($headers !== null) {
                    $this->handleHeadersFrame($streamId, $headers);
                }

                continue;
            }

            if ($frame->type === Http3FrameType::DATA) {
                if (isset($this->requests[$streamId])) {
                    $this->requests[$streamId]->body .= $frame->payload;
                }

                if (isset($this->responses[$streamId])) {
                    $this->responses[$streamId]->body .= $frame->payload;
                }

                if (isset($this->webTransportSessions[$streamId])) {
                    $this->handleWebTransportCapsuleData($streamId, $frame->payload);
                }
            }
        }

        if ($fin) {
            if (isset($this->requests[$streamId])) {
                $this->requests[$streamId]->finished = true;
            }

            if (isset($this->responses[$streamId])) {
                $this->responses[$streamId]->finished = true;
                $this->invokeResponseCallbacks($streamId);
            }

            if (isset($this->webTransportSessions[$streamId])) {
                $this->webTransportSessions[$streamId]->markRemoteClosed();
            }
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function handleHeadersFrame(int $streamId, array $headers): void
    {
        if ($this->isServer) {
            if (!$this->ready || !$this->acceptsApplicationData()) {
                return;
            }

            if (isset($this->requests[$streamId])) {
                return;
            }

            $method = null;
            $path = null;
            $authority = null;
            $scheme = null;
            $protocol = null;
            $regular = [];

            foreach ($headers as $pair) {
                $name = $pair[0];

                if ($name !== '' && $name[0] === ':') {
                    switch ($name) {
                        case ':method':
                            $method = $pair[1];
                            break;
                        case ':path':
                            $path = $pair[1];
                            break;
                        case ':authority':
                            $authority = $pair[1];
                            break;
                        case ':scheme':
                            $scheme = $pair[1];
                            break;
                        case ':protocol':
                            $protocol = $pair[1];
                            break;
                    }
                } else {
                    $regular[] = $pair;
                }
            }

            if ($method === null) {
                throw new Http3Exception('Missing HTTP/3 pseudo-header: :method');
            }

            if ($path === null) {
                throw new Http3Exception('Missing HTTP/3 pseudo-header: :path');
            }

            if ($authority === null) {
                throw new Http3Exception('Missing HTTP/3 pseudo-header: :authority');
            }

            if ($scheme === null) {
                throw new Http3Exception('Missing HTTP/3 pseudo-header: :scheme');
            }

            $request = new Http3Request(
                $streamId,
                $method,
                $path,
                $authority,
                $scheme,
                $protocol,
                $regular,
                priority: $this->recordPriorityFromHeaders($streamId, $regular),
            );
            $this->requests[$streamId] = $request;

            foreach ($this->requestCallbacks as $callback) {
                $callback($request);
            }

            return;
        }

        $status = null;
        $regular = [];

        foreach ($headers as $pair) {
            $name = $pair[0];

            if ($name !== '' && $name[0] === ':') {
                if ($name === ':status') {
                    $status = (int) $pair[1];
                }
            } else {
                $regular[] = $pair;
            }
        }

        $status ??= 0;

        if ($status < 100) {
            throw new Http3Exception('HTTP/3 response has no valid :status');
        }

        $response = new Http3Response(
            $streamId,
            $status,
            $regular,
            priority: $this->recordPriorityFromHeaders($streamId, $regular),
        );

        if ($this->pendingClientWtSession !== null && $this->pendingClientWtSession->sessionId === $streamId) {
            $session = $this->pendingClientWtSession;
            $this->pendingClientWtSession = null;

            if ($status >= 200 && $status < 300) {
                $session->markEstablished();
            } else {
                $session->markRejected();
            }
        }

        $this->responses[$streamId] = $response;
        $this->invokeResponseCallbacks($streamId);
    }

    private function invokeResponseCallbacks(int $streamId): void
    {
        $response = $this->responses[$streamId] ?? null;

        if ($response === null || !isset($this->responseCallbacks[$streamId])) {
            return;
        }

        $callbacks = $this->responseCallbacks[$streamId];
        $this->responseCallbacks[$streamId] = [];

        foreach ($callbacks as $callback) {
            $callback($response);
        }
    }

    private function registerRequestStream(int $streamId, ?callable $onResponse): void
    {
        $this->streamKinds[$streamId] = self::KIND_REQUEST;
        $this->streamParsers[$streamId] = new Http3FrameParser();

        if ($onResponse !== null) {
            $this->responseCallbacks[$streamId][] = $onResponse;
        }
    }

    private function handleWebTransportCapsuleData(int $streamId, string $data): void
    {
        $session = $this->webTransportSessions[$streamId] ?? null;

        if ($session === null) {
            return;
        }

        $decoder = $this->capsuleDecoders[$streamId] ??= new CapsuleDecoder();

        foreach ($decoder->push($data) as $capsule) {
            $session->handleCapsule($capsule);

            if ($session->isClosed()) {
                $decoder->reset();
                unset($this->capsuleDecoders[$streamId]);

                return;
            }
        }
    }

    private function handleDatagram(string $payload): void
    {
        if (!$this->acceptsApplicationData() || !$this->ready) {
            return;
        }

        $length = \strlen($payload);

        if ($length === 0) {
            return;
        }

        $first = \ord($payload[0]);
        $width = 1 << ($first >> 6);

        if ($width > $length) {
            return;
        }

        $quarterStreamId = $first & 0x3F;

        for ($index = 1; $index < $width; $index++) {
            $quarterStreamId = ($quarterStreamId << 8) | \ord($payload[$index]);
        }

        $sessionId = $quarterStreamId * 4;
        $applicationPayload = $width === $length ? '' : \substr($payload, $width);
        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session === null) {
            $this->pendingDatagrams[$sessionId][] = $applicationPayload;

            return;
        }

        $session->deliverDatagram($applicationPayload);
    }

    private function processQpackEncoderData(string $data): void
    {
        foreach ($this->qpack->feedEncoderStream($data) as $entry) {
            $streamId = $entry['streamId'];

            if ($entry['kind'] === 'push_promise') {
                if ($entry['pushId'] !== null) {
                    $this->applyPushPromise($streamId, $entry['pushId'], $entry['headers']);
                }

                continue;
            }

            if ($entry['kind'] === 'push_response') {
                $pushId = $this->pushes->pushIdForStream($streamId);

                if ($pushId !== null) {
                    $this->pushes->applyPushHeaders($pushId, $entry['headers']);
                }

                continue;
            }

            $this->handleHeadersFrame($streamId, $entry['headers']);
        }
    }

    private function handlePushPromiseFrame(int $requestStreamId, string $payload): void
    {
        $offset = 0;

        try {
            $pushId = VarInt::decode($payload, $offset);
        } catch (QuicException) {
            throw new Http3Exception('Malformed HTTP/3 PUSH_PROMISE frame');
        }

        if ($pushId > $this->pushes->localMaxPushId()) {
            throw new Http3Exception('HTTP/3 push ID exceeds MAX_PUSH_ID');
        }

        if ($this->pushes->isPushIdPromised($pushId)) {
            throw new Http3Exception('Duplicate HTTP/3 push ID');
        }

        $headers = $this->qpack->decodeHeaderSection(
            $requestStreamId,
            \substr($payload, $offset),
            'push_promise',
            $pushId,
        );

        if ($headers === null) {
            return;
        }

        $this->applyPushPromise($requestStreamId, $pushId, $headers);
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function applyPushPromise(int $requestStreamId, int $pushId, array $headers): void
    {
        $pending = $this->pushes->applyPushPromise($requestStreamId, $pushId, $headers);

        if ($pending !== null) {
            $this->processPushStreamData($pending['streamId'], $pending['pushId'], $pending['data'], $pending['fin']);
        }
    }

    private function processPushStreamData(int $streamId, int $pushId, string $data, bool $fin): void
    {
        $push = $this->pushes->push($pushId);

        if ($push === null || !$push->promiseReceived) {
            $this->pushes->bufferPendingPushStream($streamId, $pushId, $data, $fin);

            return;
        }

        if ($push->cancelled) {
            return;
        }

        $push = $this->pushes->bindPushStream($streamId, $pushId);

        if ($push === null) {
            return;
        }

        $parser = $this->streamParsers[$streamId] ?? new Http3FrameParser();
        $this->streamParsers[$streamId] = $parser;

        foreach ($parser->push($data) as $frame) {
            if ($frame->type === Http3FrameType::HEADERS) {
                $headers = $this->qpack->decodeHeaderSection($streamId, $frame->payload, 'push_response', $pushId);

                if ($headers !== null) {
                    $this->pushes->applyPushHeaders($pushId, $headers);
                }

                continue;
            }

            if ($frame->type === Http3FrameType::DATA) {
                $push->body .= $frame->payload;
            }
        }

        if ($fin) {
            $push->finished = true;
        }
    }

    private function cancelServerPush(int $pushId, int $errorCode): void
    {
        $streamId = $this->pushes->markServerPushCancelled($pushId, $errorCode);

        if ($streamId !== null && !$this->quic->isStreamFinished($streamId)) {
            try {
                $this->quic->resetStream($streamId, $errorCode);
            } catch (QuicException) {
                // Push stream may already be closed.
            }
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     */
    private function recordPriorityFromPairs(int $streamId, array $pairs): void
    {
        $priority = Http3HeaderSupport::priorityFromPairs($pairs);

        if ($priority !== null) {
            $this->writes->recordPriority($streamId, $priority);
            $this->quic->setStreamPriority($streamId, $priority->urgency, $priority->incremental);
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function recordPriorityFromHeaders(int $streamId, array $headers): Http3Priority
    {
        $priority = Http3HeaderSupport::priorityFromPairs($headers);

        if ($priority !== null) {
            $this->writes->recordPriority($streamId, $priority);
            $this->quic->setStreamPriority($streamId, $priority->urgency, $priority->incremental);
        }

        return $this->writes->priority($streamId);
    }

    private function propagateStreamReset(int $streamId, int $errorCode, int $reliableSize): void
    {
        $previous = $this->cancelledStreams[$streamId] ?? null;
        $this->cancelledStreams[$streamId] = $errorCode;

        if ($previous === null) {
            $this->qpack->cancelStream($streamId);
        }

        if (isset($this->requests[$streamId])) {
            $this->requests[$streamId]->cancelled = true;
            $this->requests[$streamId]->cancelErrorCode = $errorCode;
        }

        if (isset($this->responses[$streamId])) {
            $this->responses[$streamId]->cancelled = true;
            $this->responses[$streamId]->cancelErrorCode = $errorCode;
        }

        $this->pushes->markStreamPushCancelled($streamId, $errorCode);

        $sessionId = $this->streamSessions[$streamId] ?? null;

        if ($sessionId !== null) {
            $session = $this->webTransportSessions[$sessionId] ?? null;

            if ($session !== null) {
                $session->handleStreamReset($streamId, $errorCode, $reliableSize);
            }
        } elseif (isset($this->webTransportSessions[$streamId])) {
            $this->webTransportSessions[$streamId]->markRemoteClosed($errorCode, '');
        }

        if ($previous === null) {
            foreach ($this->cancelCallbacks as $callback) {
                $callback($streamId, $errorCode);
            }
        }
    }

    private function assertInitialized(): void
    {
        if (!$this->initialized) {
            if ($this->quic->isConnected()) {
                $this->initialize();
            } else {
                throw new Http3Exception('HTTP/3 connection is not initialized');
            }
        }
    }
}
