<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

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

    private ?QPackEncoder $qpackEncoder = null;

    private ?QPackDecoder $qpackDecoder = null;

    private ?int $qpackEncoderStreamId = null;

    private ?int $qpackDecoderStreamId = null;

    /** @var array<int, array{payload: string, kind: string, pushId: ?int}> Stream ID => blocked section. */
    private array $blockedHeaderBlocks = [];

    /** @var array<int, Http3Push> Push ID => push state. */
    private array $pushes = [];

    /** @var array<int, int> Push stream ID => push ID. */
    private array $pushStreams = [];

    /** @var array<int, int> Push ID => push stream ID. */
    private array $pushStreamIds = [];

    /** @var array<int, array{streamId: int, data: string, fin: bool}> Push ID => early stream data before PUSH_PROMISE. */
    private array $pendingPushStreams = [];

    /** @var list<callable(Http3Push): void> */
    private array $pushPromiseCallbacks = [];

    /** @var list<callable(Http3Push): void> */
    private array $pushCallbacks = [];

    private int $nextPushId = 0;

    private ?int $peerMaxPushId = null;

    private int $localMaxPushId = self::DEFAULT_MAX_PUSH_ID;

    private bool $sentMaxPushId = false;

    /** @var array<int, Http3Priority> Stream ID => local/active priority. */
    private array $streamPriorities = [];

    /** @var list<array{streamId: int, data: string, fin: bool, priority: Http3Priority, sequence: int}> */
    private array $pendingWrites = [];

    private int $pendingWriteSequence = 0;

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
        $this->localSettings = $settings ?? [
            Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_ENABLED => 1,
            Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 100,
            Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 100,
            Http3Setting::WT_INITIAL_MAX_DATA => 1_048_576,
        ];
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

        foreach ($this->normalizeHeaders($headers) as $pair) {
            $pairs[] = $pair;
        }

        $bytes = Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, $this->encodeHeaderSection($pairs));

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

        foreach ($this->normalizeHeaders($headers) as $pair) {
            $pairs[] = $pair;
        }

        $bytes = Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, $this->encodeHeaderSection($pairs));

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

        if ($this->peerMaxPushId === null || $this->nextPushId > $this->peerMaxPushId) {
            throw new Http3Exception('Peer has not allowed HTTP/3 server push');
        }

        if ($status < 100) {
            throw new Http3Exception('Pushed response must have a valid :status');
        }

        $pushId = $this->nextPushId++;
        $promisePairs = [
            [':method', $method],
            [':scheme', $schemeHttps ? 'https' : 'http'],
            [':authority', $authority],
            [':path', $path],
        ];

        foreach ($this->normalizeHeaders($headers) as $pair) {
            $promisePairs[] = $pair;
        }

        $responsePairs = [[':status', (string) $status]];

        foreach ($this->normalizeHeaders($responseHeaders) as $pair) {
            $responsePairs[] = $pair;
        }

        $promiseFrame = Http3FrameCodec::encodeFrame(
            Http3FrameType::PUSH_PROMISE,
            VarInt::encode($pushId) . $this->encodeHeaderSection($promisePairs),
        );
        $pushBytes = Http3FrameCodec::encodeFrame(
            Http3FrameType::HEADERS,
            $this->encodeHeaderSection($responsePairs),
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

        $priority = $this->priorityFromPairs($promisePairs) ?? Http3Priority::default();
        $push = new Http3Push(
            $pushId,
            $requestStreamId,
            $method,
            $path,
            $authority,
            $schemeHttps ? 'https' : 'http',
            $this->regularHeaders($promisePairs),
            $priority,
        );
        $push->promiseReceived = true;
        $push->streamId = $pushStreamId;
        $push->status = $status;
        $push->responseHeaders = $this->regularHeaders($responsePairs);
        $push->body = $body;
        $push->finished = $fin;
        $this->pushes[$pushId] = $push;
        $this->pushStreams[$pushStreamId] = $pushId;
        $this->pushStreamIds[$pushId] = $pushStreamId;

        return $pushId;
    }

    /**
     * @param callable(Http3Push): void $callback Receives a push when its PUSH_PROMISE is decoded.
     */
    public function onPushPromise(callable $callback): self
    {
        $this->pushPromiseCallbacks[] = $callback;

        foreach ($this->pushes as $push) {
            if ($push->promiseReceived && !$push->cancelled) {
                $callback($push);
            }
        }

        return $this;
    }

    /**
     * @param callable(Http3Push): void $callback Receives a push when its response HEADERS are decoded.
     */
    public function onPush(callable $callback): self
    {
        $this->pushCallbacks[] = $callback;

        foreach ($this->pushes as $push) {
            if ($push->headersReceived && !$push->cancelled) {
                $callback($push);
            }
        }

        return $this;
    }

    public function push(int $pushId): ?Http3Push
    {
        return $this->pushes[$pushId] ?? null;
    }

    /**
     * @return array<int, Http3Push>
     */
    public function pushes(): array
    {
        return $this->pushes;
    }

    public function nextPushId(): int
    {
        return $this->nextPushId;
    }

    public function peerMaxPushId(): ?int
    {
        return $this->peerMaxPushId;
    }

    public function localMaxPushId(): int
    {
        return $this->localMaxPushId;
    }

    public function sendMaxPushId(int $maxPushId): void
    {
        if ($this->isServer) {
            throw new Http3Exception('Only clients send HTTP/3 MAX_PUSH_ID');
        }

        if ($maxPushId < 0) {
            throw new Http3Exception('MAX_PUSH_ID must not be negative');
        }

        if ($maxPushId < $this->localMaxPushId && $this->sentMaxPushId) {
            throw new Http3Exception('MAX_PUSH_ID must not decrease');
        }

        $this->assertInitialized();
        $this->quic->writeStream(
            $this->controlStreamId,
            Http3FrameCodec::encodeFrame(Http3FrameType::MAX_PUSH_ID, VarInt::encode($maxPushId)),
            false,
        );
        $this->localMaxPushId = $maxPushId;
        $this->sentMaxPushId = true;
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

        if ($pushId > $this->localMaxPushId) {
            throw new Http3Exception('Push ID exceeds MAX_PUSH_ID');
        }

        $this->quic->writeStream(
            $this->controlStreamId,
            Http3FrameCodec::encodeFrame(Http3FrameType::CANCEL_PUSH, VarInt::encode($pushId)),
            false,
        );

        $push = $this->pushes[$pushId] ?? null;

        if ($push !== null) {
            $push->cancelled = true;
            $push->cancelErrorCode = $errorCode;

            if ($push->streamId !== null) {
                $this->quic->stopSending($push->streamId, $errorCode);
            }
        }
    }

    public function setStreamPriority(int $streamId, int $urgency, bool $incremental = false): void
    {
        if ($streamId < 0) {
            throw new Http3Exception('HTTP/3 stream ID must not be negative');
        }

        $priority = new Http3Priority($urgency, $incremental);
        $this->streamPriorities[$streamId] = $priority;
        $this->quic->setStreamPriority($streamId, $priority->urgency, $priority->incremental);

        foreach ($this->pendingWrites as $index => $entry) {
            if ($entry['streamId'] === $streamId) {
                $this->pendingWrites[$index]['priority'] = $priority;
            }
        }

        $this->sortPendingWrites();
    }

    /**
     * @return array{urgency: int, incremental: bool}
     */
    public function streamPriority(int $streamId): array
    {
        $priority = $this->streamPriorities[$streamId] ?? Http3Priority::default();

        return $priority->toArray();
    }

    public function streamPriorityObject(int $streamId): Http3Priority
    {
        return $this->streamPriorities[$streamId] ?? Http3Priority::default();
    }

    /**
     * Queues stream data for priority-ordered delivery through flushPendingWrites()/flush().
     */
    public function queueStreamData(int $streamId, string $data, bool $fin = false): void
    {
        if ($streamId < 0) {
            throw new Http3Exception('HTTP/3 stream ID must not be negative');
        }

        $priority = $this->streamPriorities[$streamId] ?? Http3Priority::default();
        $this->quic->setStreamPriority($streamId, $priority->urgency, $priority->incremental);
        $this->pendingWrites[] = [
            'streamId' => $streamId,
            'data' => $data,
            'fin' => $fin,
            'priority' => $priority,
            'sequence' => $this->pendingWriteSequence++,
        ];
        $this->sortPendingWrites();
    }

    /**
     * @return list<int> Stream IDs in the order they will be written.
     */
    public function pendingWriteStreamIds(): array
    {
        return \array_map(
            static fn (array $entry): int => $entry['streamId'],
            $this->pendingWrites,
        );
    }

    public function flushPendingWrites(): int
    {
        $writes = $this->pendingWrites;
        $this->pendingWrites = [];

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
        if (!$this->quic->isConnected()) {
            return;
        }

        $this->propagateStreamReset($streamId, $errorCode, $reliableSize);
    }

    public function handleStopSending(int $streamId, int $errorCode = 0): void
    {
        if (!$this->quic->isConnected()) {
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
        if (!$this->quic->isConnected()) {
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
                VarInt::encode($this->localMaxPushId),
            );
            $this->sentMaxPushId = true;
        }

        $this->quic->setStreamPriority($this->controlStreamId, 0, false);
        $this->quic->writeStream($this->controlStreamId, $controlPayload, false);
    }

    private function handleStreamData(int $streamId, string $data, bool $fin): void
    {
        if (!$this->quic->isConnected()) {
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
                $this->qpackEncoder()->feedDecoderStream($data);

                return;
            case self::KIND_PUSH:
                $pushId = $this->pushStreams[$streamId] ?? null;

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
        $first = self::tryReadVarInt($buffer, 0, $consumed);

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
                $pushId = self::tryReadVarInt($buffer, $consumed, $consumedPush);

                if ($pushId === null) {
                    return;
                }

                if ($pushId > $this->localMaxPushId) {
                    throw new Http3Exception('HTTP/3 push ID exceeds MAX_PUSH_ID');
                }

                if (isset($this->pushStreamIds[$pushId]) && $this->pushStreamIds[$pushId] !== $streamId) {
                    throw new Http3Exception('Duplicate HTTP/3 push stream');
                }

                $this->streamKinds[$streamId] = self::KIND_PUSH;
                $this->pushStreams[$streamId] = $pushId;
                $this->pushStreamIds[$pushId] = $streamId;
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
                $this->qpackEncoder()->feedDecoderStream($remaining);

                return;
            }

            if ($first === 0x54) {
                $consumedSession = 0;
                $sessionId = self::tryReadVarInt($buffer, $consumed, $consumedSession);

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
            $sessionId = self::tryReadVarInt($buffer, $consumed, $consumedSession);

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

                if ($this->qpackEncoder !== null) {
                    $this->qpackEncoder->setMaxTableCapacity(
                        $this->peerSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0,
                    );
                }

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

                $maxPushId = $this->decodeSingleVarInt($frame->payload, 'MAX_PUSH_ID');

                if ($this->peerMaxPushId !== null && $maxPushId < $this->peerMaxPushId) {
                    throw new Http3Exception('HTTP/3 MAX_PUSH_ID decreased');
                }

                $this->peerMaxPushId = $maxPushId;
            }

            if ($frame->type === Http3FrameType::CANCEL_PUSH) {
                if (!$this->isServer) {
                    throw new Http3Exception('Server must not send HTTP/3 CANCEL_PUSH');
                }

                $pushId = $this->decodeSingleVarInt($frame->payload, 'CANCEL_PUSH');

                if ($pushId >= $this->nextPushId) {
                    throw new Http3Exception('CANCEL_PUSH references a push ID that was not promised');
                }

                $this->cancelServerPush($pushId, self::ERROR_REQUEST_CANCELLED);
            }
        }
    }

    private function processRequestStreamData(int $streamId, string $data, bool $fin): void
    {
        if (!$this->ready || !$this->quic->isConnected()) {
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
                $headers = $this->decodeHeaderSection($streamId, $frame->payload, 'headers');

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
            if (!$this->ready || !$this->quic->isConnected()) {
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
        if (!$this->quic->isConnected() || !$this->ready) {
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

    /**
     * @param list<array{0: string, 1: string}> $pairs
     */
    private function encodeHeaderSection(array $pairs): string
    {
        if ($this->qpackEncoder === null
            && ($this->peerSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0) === 0) {
            return QPack::encode($pairs, false);
        }

        $block = $this->qpackEncoder()->encode($pairs);
        $this->flushQpackEncoderInstructions();

        return $block;
    }

    /**
     * @return list<array{0: string, 1: string}>|null
     */
    private function decodeHeaderSection(
        int $streamId,
        string $payload,
        string $kind = 'headers',
        ?int $pushId = null,
    ): ?array {
        $decoder = $this->qpackDecoder();

        try {
            $headers = $decoder->decode($payload, $streamId);
        } catch (QPackBlockedException) {
            $this->blockedHeaderBlocks[$streamId] = [
                'payload' => $payload,
                'kind' => $kind,
                'pushId' => $pushId,
            ];
            $this->flushQpackDecoderInstructions();

            return null;
        }

        unset($this->blockedHeaderBlocks[$streamId]);
        $this->flushQpackDecoderInstructions();

        return $headers;
    }

    private function qpackEncoder(): QPackEncoder
    {
        if ($this->qpackEncoder === null) {
            $capacity = $this->peerSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0;
            $blocked = $this->peerSettings[Http3Setting::QPACK_BLOCKED_STREAMS] ?? 0;
            $this->qpackEncoder = new QPackEncoder($capacity, true, $blocked);
        }

        return $this->qpackEncoder;
    }

    private function qpackDecoder(): QPackDecoder
    {
        if ($this->qpackDecoder === null) {
            $capacity = $this->localSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0;
            $this->qpackDecoder = new QPackDecoder($capacity);
        }

        return $this->qpackDecoder;
    }

    private function flushQpackEncoderInstructions(): void
    {
        if ($this->qpackEncoder === null || !$this->qpackEncoder->hasPendingEncoderInstructions()) {
            return;
        }

        $instructions = $this->qpackEncoder->takeEncoderInstructions();

        if ($this->qpackEncoderStreamId === null) {
            $streamId = $this->quic->openUnidirectionalStream();
            $this->qpackEncoderStreamId = $streamId;
            $this->streamKinds[$streamId] = self::KIND_IGNORED;
            $this->quic->setStreamPriority($streamId, 0, false);
            $this->quic->writeStream($streamId, VarInt::encode(0x02), false);
        }

        $this->quic->writeStream($this->qpackEncoderStreamId, $instructions, false);
    }

    private function flushQpackDecoderInstructions(): void
    {
        if ($this->qpackDecoder === null || !$this->qpackDecoder->hasPendingDecoderInstructions()) {
            return;
        }

        $instructions = $this->qpackDecoder->takeDecoderInstructions();

        if ($this->qpackDecoderStreamId === null) {
            $streamId = $this->quic->openUnidirectionalStream();
            $this->qpackDecoderStreamId = $streamId;
            $this->streamKinds[$streamId] = self::KIND_IGNORED;
            $this->quic->setStreamPriority($streamId, 0, false);
            $this->quic->writeStream($streamId, VarInt::encode(0x03), false);
        }

        $this->quic->writeStream($this->qpackDecoderStreamId, $instructions, false);
    }

    private function processQpackEncoderData(string $data): void
    {
        $decoder = $this->qpackDecoder();
        $decoder->feedEncoderStream($data);
        $this->flushQpackDecoderInstructions();

        foreach ($decoder->resumeBlocked() as $entry) {
            $streamId = $entry['streamId'];
            $blocked = $this->blockedHeaderBlocks[$streamId] ?? null;

            if ($blocked === null) {
                continue;
            }

            unset($this->blockedHeaderBlocks[$streamId]);

            if ($blocked['kind'] === 'push_promise') {
                if ($blocked['pushId'] !== null) {
                    $this->applyPushPromise($streamId, $blocked['pushId'], $entry['headers']);
                }

                continue;
            }

            if ($blocked['kind'] === 'push_response') {
                $pushId = $this->pushStreams[$streamId] ?? null;

                if ($pushId !== null) {
                    $this->applyPushHeaders($pushId, $entry['headers']);
                }

                continue;
            }

            $this->handleHeadersFrame($streamId, $entry['headers']);
        }

        $this->flushQpackDecoderInstructions();
    }

    private function handlePushPromiseFrame(int $requestStreamId, string $payload): void
    {
        $offset = 0;

        try {
            $pushId = VarInt::decode($payload, $offset);
        } catch (QuicException) {
            throw new Http3Exception('Malformed HTTP/3 PUSH_PROMISE frame');
        }

        if ($pushId > $this->localMaxPushId) {
            throw new Http3Exception('HTTP/3 push ID exceeds MAX_PUSH_ID');
        }

        $existing = $this->pushes[$pushId] ?? null;

        if ($existing !== null && $existing->promiseReceived) {
            throw new Http3Exception('Duplicate HTTP/3 push ID');
        }

        $headers = $this->decodeHeaderSection(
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
        $existing = $this->pushes[$pushId] ?? null;

        if ($existing !== null && $existing->promiseReceived) {
            throw new Http3Exception('Duplicate HTTP/3 push ID');
        }

        $pseudo = [];
        $regular = [];

        foreach ($headers as $pair) {
            if (\str_starts_with($pair[0], ':')) {
                $pseudo[$pair[0]] = $pair[1];
            } else {
                $regular[] = $pair;
            }
        }

        if (isset($pseudo[':status'])) {
            throw new Http3Exception('HTTP/3 PUSH_PROMISE must not contain :status');
        }

        foreach ([':method', ':scheme', ':authority', ':path'] as $required) {
            if (!isset($pseudo[$required])) {
                throw new Http3Exception('Missing HTTP/3 PUSH_PROMISE pseudo-header: ' . $required);
            }
        }

        $priority = $this->priorityFromPairs($regular) ?? Http3Priority::default();
        if ($this->nextPushId <= $pushId) {
            $this->nextPushId = $pushId + 1;
        }

        $push = new Http3Push(
            $pushId,
            $requestStreamId,
            $pseudo[':method'],
            $pseudo[':path'],
            $pseudo[':authority'],
            $pseudo[':scheme'],
            $regular,
            $priority,
        );
        $push->promiseReceived = true;
        $this->pushes[$pushId] = $push;

        foreach ($this->pushPromiseCallbacks as $callback) {
            $callback($push);
        }

        if (isset($this->pendingPushStreams[$pushId])) {
            $pending = $this->pendingPushStreams[$pushId];
            unset($this->pendingPushStreams[$pushId]);
            $this->processPushStreamData($pending['streamId'], $pushId, $pending['data'], $pending['fin']);
        }
    }

    private function processPushStreamData(int $streamId, int $pushId, string $data, bool $fin): void
    {
        $push = $this->pushes[$pushId] ?? null;

        if ($push === null || !$push->promiseReceived) {
            $pending = $this->pendingPushStreams[$pushId] ?? [
                'streamId' => $streamId,
                'data' => '',
                'fin' => false,
            ];

            if ($pending['streamId'] !== $streamId) {
                throw new Http3Exception('Push ID used by multiple HTTP/3 push streams');
            }

            $pending['data'] .= $data;
            $pending['fin'] = $pending['fin'] || $fin;
            $this->pendingPushStreams[$pushId] = $pending;

            return;
        }

        if ($push->cancelled) {
            return;
        }

        if ($push->streamId === null) {
            $push->streamId = $streamId;
        } elseif ($push->streamId !== $streamId) {
            throw new Http3Exception('Push ID used by multiple HTTP/3 push streams');
        }

        $this->pushStreams[$streamId] = $pushId;
        $this->pushStreamIds[$pushId] = $streamId;
        $parser = $this->streamParsers[$streamId] ?? new Http3FrameParser();
        $this->streamParsers[$streamId] = $parser;

        foreach ($parser->push($data) as $frame) {
            if ($frame->type === Http3FrameType::HEADERS) {
                $headers = $this->decodeHeaderSection($streamId, $frame->payload, 'push_response', $pushId);

                if ($headers !== null) {
                    $this->applyPushHeaders($pushId, $headers);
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

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function applyPushHeaders(int $pushId, array $headers): void
    {
        $push = $this->pushes[$pushId] ?? null;

        if ($push === null || $push->cancelled) {
            return;
        }

        $pseudo = [];
        $regular = [];

        foreach ($headers as $pair) {
            if (\str_starts_with($pair[0], ':')) {
                $pseudo[$pair[0]] = $pair[1];
            } else {
                $regular[] = $pair;
            }
        }

        $status = isset($pseudo[':status']) ? (int) $pseudo[':status'] : 0;

        if ($status < 100) {
            throw new Http3Exception('HTTP/3 push response has no valid :status');
        }

        $push->status = $status;
        $push->responseHeaders = $regular;
        $push->headersReceived = true;

        foreach ($this->pushCallbacks as $callback) {
            $callback($push);
        }
    }

    private function cancelServerPush(int $pushId, int $errorCode): void
    {
        $push = $this->pushes[$pushId] ?? null;

        if ($push === null) {
            throw new Http3Exception('CANCEL_PUSH references an unknown push ID');
        }

        if (!$push->cancelled) {
            $push->cancelled = true;
            $push->cancelErrorCode = $errorCode;
        }

        $streamId = $push->streamId ?? $this->pushStreamIds[$pushId] ?? null;

        if ($streamId !== null && !$this->quic->isStreamFinished($streamId)) {
            try {
                $this->quic->resetStream($streamId, $errorCode);
            } catch (QuicException) {
                // Push stream may already be closed.
            }
        }
    }

    private function decodeSingleVarInt(string $payload, string $frameName): int
    {
        $offset = 0;

        try {
            $value = VarInt::decode($payload, $offset);
        } catch (QuicException) {
            throw new Http3Exception('Malformed HTTP/3 ' . $frameName . ' frame');
        }

        if ($offset !== \strlen($payload)) {
            throw new Http3Exception('Trailing bytes in HTTP/3 ' . $frameName . ' frame');
        }

        return $value;
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     */
    private function recordPriorityFromPairs(int $streamId, array $pairs): void
    {
        $priority = $this->priorityFromPairs($pairs);

        if ($priority !== null) {
            $this->streamPriorities[$streamId] = $priority;
            $this->quic->setStreamPriority($streamId, $priority->urgency, $priority->incremental);
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function recordPriorityFromHeaders(int $streamId, array $headers): Http3Priority
    {
        $priority = $this->priorityFromPairs($headers);

        if ($priority !== null) {
            $this->streamPriorities[$streamId] = $priority;
            $this->quic->setStreamPriority($streamId, $priority->urgency, $priority->incremental);
        }

        return $this->streamPriorities[$streamId] ?? Http3Priority::default();
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     */
    private function priorityFromPairs(array $pairs): ?Http3Priority
    {
        foreach ($pairs as $pair) {
            $name = $pair[0];

            if ($name === 'priority' || (\strlen($name) === 8 && \strcasecmp($name, 'priority') === 0)) {
                return Http3Priority::parse($pair[1]);
            }
        }

        return null;
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     * @return list<array{0: string, 1: string}>
     */
    private function regularHeaders(array $pairs): array
    {
        $regular = [];

        foreach ($pairs as $pair) {
            if (!\str_starts_with($pair[0], ':')) {
                $regular[] = $pair;
            }
        }

        return $regular;
    }

    private function sortPendingWrites(): void
    {
        \usort($this->pendingWrites, static function (array $left, array $right): int {
            $urgency = $left['priority']->urgency <=> $right['priority']->urgency;

            if ($urgency !== 0) {
                return $urgency;
            }

            $incremental = ($left['priority']->incremental ? 1 : 0) <=> ($right['priority']->incremental ? 1 : 0);

            if ($incremental !== 0) {
                return $incremental;
            }

            return $left['sequence'] <=> $right['sequence'];
        });
    }

    private function propagateStreamReset(int $streamId, int $errorCode, int $reliableSize): void
    {
        $previous = $this->cancelledStreams[$streamId] ?? null;
        $this->cancelledStreams[$streamId] = $errorCode;

        if ($previous === null && $this->qpackDecoder !== null) {
            $this->qpackDecoder->cancelStream($streamId);
            $this->flushQpackDecoderInstructions();
        }

        if (isset($this->requests[$streamId])) {
            $this->requests[$streamId]->cancelled = true;
            $this->requests[$streamId]->cancelErrorCode = $errorCode;
        }

        if (isset($this->responses[$streamId])) {
            $this->responses[$streamId]->cancelled = true;
            $this->responses[$streamId]->cancelErrorCode = $errorCode;
        }

        $pushId = $this->pushStreams[$streamId] ?? null;

        if ($pushId !== null && isset($this->pushes[$pushId])) {
            $this->pushes[$pushId]->cancelled = true;
            $this->pushes[$pushId]->cancelErrorCode = $errorCode;
        }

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

    /**
     * @param array<string|int, mixed> $headers
     * @return list<array{0: string, 1: string}>
     */
    private function normalizeHeaders(array $headers): array
    {
        if ($headers === []) {
            return [];
        }

        $result = [];

        if (\array_is_list($headers)) {
            foreach ($headers as $item) {
                if (!\is_array($item) || !isset($item[0], $item[1]) || !\is_string($item[0]) || !\is_string($item[1])) {
                    throw new Http3Exception('Invalid HTTP/3 header pair');
                }

                $result[] = [$item[0], $item[1]];
            }

            return $result;
        }

        foreach ($headers as $name => $value) {
            if (!\is_string($name)) {
                throw new Http3Exception('HTTP/3 header name must be a string');
            }

            if (\is_array($value)) {
                foreach ($value as $entry) {
                    if (!\is_string($entry)) {
                        throw new Http3Exception('HTTP/3 header value must be a string');
                    }

                    $result[] = [$name, $entry];
                }

                continue;
            }

            if (!\is_string($value)) {
                throw new Http3Exception('HTTP/3 header value must be a string');
            }

            $result[] = [$name, $value];
        }

        return $result;
    }

    private static function tryReadVarInt(string $buffer, int $offset, int &$consumed): ?int
    {
        $length = \strlen($buffer);

        if ($offset >= $length) {
            $consumed = 0;

            return null;
        }

        $first = \ord($buffer[$offset]);
        $width = 1 << ($first >> 6);

        if ($offset + $width > $length) {
            $consumed = 0;

            return null;
        }

        $value = $first & 0x3F;

        for ($index = 1; $index < $width; $index++) {
            $value = ($value << 8) | \ord($buffer[$offset + $index]);
        }

        $consumed = $width;

        return $value;
    }
}
