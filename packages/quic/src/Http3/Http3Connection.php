<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use Renesans\Quic\Http3\Internal\Http3HeaderSupport;
use Renesans\Quic\Http3\Internal\Http3HeaderValidator;
use Renesans\Quic\Http3\Internal\Http3PushManager;
use Renesans\Quic\Http3\Internal\Http3QpackController;
use Renesans\Quic\Http3\Internal\Http3WriteScheduler;
use Renesans\Quic\Http3\Internal\VarIntReader;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Renesans\Quic\WebTransport\WebTransportSession;

/**
 * Minimal HTTP/3 connection layer over QuicConnection, with QPACK literal
 * headers, extended CONNECT and WebTransport-h3 draft session support.
 */
final class Http3Connection
{
    private const int KIND_PENDING = 0;
    private const int KIND_REQUEST = 2;
    private const int KIND_WT = 3;
    private const int KIND_IGNORED = 4;
    private const int KIND_QPACK_ENCODER = 5;
    private const int KIND_QPACK_DECODER = 6;
    private const int KIND_PUSH = 7;
    private const int KIND_CONTROL = 1;

    public const int DEFAULT_MAX_PUSH_ID = 100;

    private const int ERROR_REQUEST_CANCELLED = 0x010C;
    private const int MAX_PENDING_STREAM_BYTES = 1_048_576;
    private const int MAX_PENDING_DATAGRAMS = 1024;
    private const int MAX_PENDING_DATAGRAM_BYTES = 1_048_576;
    private const int MAX_PENDING_WT_STREAM_EVENTS = 256;
    private const int MAX_PENDING_WT_STREAM_EVENT_BYTES = 1_048_576;
    private const int MAX_PENDING_RESETS = 1024;
    private const int MAX_BODY_BYTES = 16_777_216;
    private const int MAX_TRACKED_STREAMS = 1024;
    private const int MAX_DEFERRED_FRAMES = 256;
    private const int MAX_DEFERRED_FRAME_BYTES = 1_048_576;

    private readonly Http3WriteScheduler $writes;

    private readonly Http3QpackController $qpack;

    private readonly Http3PushManager $pushes;

    private bool $initialized = false;

    private bool $ready = false;

    private bool $settingsReceived = false;

    private int $controlStreamId = 0;

    private ?int $peerControlStreamId = null;

    private ?int $peerQpackEncoderStreamId = null;

    private ?int $peerQpackDecoderStreamId = null;

    /** @var array<int, int> */
    private array $localSettings;

    /** @var array<int, int> */
    private array $peerSettings = [];

    /** @var array<int, int> */
    private array $streamKinds = [];

    /** @var array<int, string> */
    private array $streamBuffers = [];

    private int $pendingStreamBufferBytes = 0;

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

    /** @var array<int, bool> */
    private array $streamInitialHeadersSeen = [];

    /** @var array<int, bool> */
    private array $streamFinalHeadersSeen = [];

    /** @var array<int, bool> */
    private array $streamTrailersSeen = [];

    /** @var array<int, ?int> */
    private array $streamContentLengths = [];

    /** @var array<int, int> */
    private array $streamBodyBytes = [];

    /** @var array<int, bool> */
    private array $webTransportConnectStreams = [];

    /** @var array<int, bool> */
    private array $closedWebTransportSessions = [];

    /** @var array<int, bool> */
    private array $clientRequestStreams = [];

    /** @var array<int, string> */
    private array $clientRequestMethods = [];

    /** @var array<int, bool> */
    private array $retiredStreams = [];

    /** @var array<int, list<Http3Frame>> */
    private array $deferredFrames = [];

    private int $deferredFrameCount = 0;

    private int $deferredFrameBytes = 0;

    /** @var array<int, bool> */
    private array $blockedFieldStreams = [];

    /** @var list<callable(Http3Request): void> */
    private array $requestCallbacks = [];

    /** @var list<callable(Http3Connection): void> */
    private array $readyCallbacks = [];

    /** @var array<int, WebTransportSession> */
    private array $webTransportSessions = [];

    /** @var array<int, WebTransportSession> */
    private array $pendingClientWtSessions = [];

    /** @var array<int, list<string>> */
    private array $pendingDatagrams = [];

    /** @var list<array{0: int, 1: string}> */
    private array $pendingDatagramOrder = [];

    private int $pendingDatagramCount = 0;

    private int $pendingDatagramBytes = 0;

    /** @var array<int, list<array{streamId: int, bidirectional: bool, data: string, fin: bool, header: bool}>> */
    private array $pendingWtStreamEvents = [];

    /** @var list<array{0: int, 1: int}> */
    private array $pendingWtStreamEventOrder = [];

    private int $pendingWtStreamEventCount = 0;

    private int $pendingWtStreamEventBytes = 0;

    /** @var array<int, CapsuleDecoder> */
    private array $capsuleDecoders = [];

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

    /** @var array<int, array{0: int, 1: int}> */
    private array $pendingStreamResets = [];

    /** @var array<int|string, Http3Priority> */
    private array $pendingPriorityUpdates = [];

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
            Http3Setting::MAX_FIELD_SECTION_SIZE => 1_048_576,
        ];
        $this->qpack = new Http3QpackController(
            $this->quic,
            $this->localSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0,
            function (int $streamId): void {
                $this->streamKinds[$streamId] = self::KIND_IGNORED;
            },
            $this->localSettings[Http3Setting::QPACK_BLOCKED_STREAMS] ?? 0,
        );
        $this->pushes = new Http3PushManager(self::DEFAULT_MAX_PUSH_ID);
        $this->quic->onStreamData($this->callbackStreamData(...));
        $this->quic->onDatagram($this->callbackDatagram(...));
        $this->quic->onStreamReset($this->callbackStreamReset(...));
        $this->quic->onStopSending($this->callbackStopSending(...));
        $this->quic->onConnected(function (): void {
            $this->initialize();
        });
        $this->quic->onClose($this->callbackConnectionClosed(...));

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

        if ($body !== '' && \strlen($body) > self::MAX_BODY_BYTES) {
            throw new Http3Exception('HTTP/3 request body exceeds maximum allowed size', 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD);
        }

        $pseudoPairs = [
            [':method', $method],
            [':scheme', $schemeHttps ? 'https' : 'http'],
            [':authority', $authority],
            [':path', $path],
        ];

        if ($protocol !== null) {
            $pseudoPairs[] = [':protocol', $protocol];
        }

        Http3HeaderValidator::validateRequestHeaders($pseudoPairs, 0);
        $regular = Http3HeaderSupport::normalize($headers);
        $pairs = [...$pseudoPairs, ...$regular];
        $contentLength = Http3HeaderValidator::contentLength($regular, 0);

        if ($contentLength !== null && $contentLength !== \strlen($body)) {
            throw new Http3Exception('HTTP/3 content-length does not match request body', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR);
        }

        $streamId = $this->quic->openBidirectionalStream();
        $bytes = Http3FrameCodec::encodeFrame(
            Http3FrameType::HEADERS,
            $this->qpack->encodeHeaderSection($pairs, $this->peerSettings, $streamId),
        );

        if ($body !== '') {
            $bytes .= Http3FrameCodec::encodeFrame(Http3FrameType::DATA, $body);
        }

        $this->registerRequestStream($streamId, $onResponse);
        $this->clientRequestStreams[$streamId] = true;
        $this->clientRequestMethods[$streamId] = $method;
        $this->streamBodyBytes[$streamId] = 0;
        $this->streamContentLengths[$streamId] = $contentLength;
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
        if ($status < 100 || $status > 599 || $status === 101) {
            throw new Http3Exception('Invalid HTTP/3 response status', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR);
        }

        if ($body !== '' && \strlen($body) > self::MAX_BODY_BYTES) {
            throw new Http3Exception('HTTP/3 response body exceeds maximum allowed size', 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD);
        }

        $statusPair = [':status', (string) $status];
        Http3HeaderValidator::validateResponseHeaders([$statusPair], $streamId);
        $regular = Http3HeaderSupport::normalize($headers);
        $pairs = [$statusPair, ...$regular];
        $contentLength = Http3HeaderValidator::contentLength($regular, $streamId);

        if ($contentLength !== null) {
            if ($status < 200 || $status >= 300) {
                throw new Http3Exception('HTTP/3 interim response must not include content-length', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            if ($fin && $contentLength !== \strlen($body)) {
                throw new Http3Exception('HTTP/3 content-length does not match response body', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }
        }

        $bytes = Http3FrameCodec::encodeFrame(
            Http3FrameType::HEADERS,
            $this->qpack->encodeHeaderSection($pairs, $this->peerSettings, $streamId),
        );

        if ($body !== '') {
            $bytes .= Http3FrameCodec::encodeFrame(Http3FrameType::DATA, $body);
        }

        $this->recordPriorityFromPairs($streamId, $pairs);
        $this->quic->writeStream($streamId, $bytes, $fin);
    }

    /**
     * @param array<string|int, mixed> $headers
     * @param array<string|int, mixed> $responseHeaders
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

        if (!isset($this->requests[$requestStreamId])
            || $this->requests[$requestStreamId]->cancelled
            || $this->requests[$requestStreamId]->finished
            || $this->quic->isStreamReset($requestStreamId)
        ) {
            throw new Http3Exception('PUSH_PROMISE references a closed or unknown request stream');
        }

        if (!$this->pushes->canSendPush()) {
            throw new Http3Exception('Peer has not allowed HTTP/3 server push');
        }

        if ($status < 100 || $status > 599 || $status === 101) {
            throw new Http3Exception('Pushed response must have a valid :status');
        }

        if ($body !== '' && \strlen($body) > self::MAX_BODY_BYTES) {
            throw new Http3Exception('HTTP/3 pushed body exceeds maximum allowed size', 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD);
        }

        $scheme = $schemeHttps ? 'https' : 'http';
        $promisePseudo = [
            [':method', $method],
            [':scheme', $scheme],
            [':authority', $authority],
            [':path', $path],
        ];
        Http3HeaderValidator::validatePushPromiseHeaders($promisePseudo, $requestStreamId);
        $promiseRegular = Http3HeaderSupport::normalize($headers);
        $promisePairs = [...$promisePseudo, ...$promiseRegular];

        $responsePseudo = [[':status', (string) $status]];
        Http3HeaderValidator::validateResponseHeaders($responsePseudo, $requestStreamId);
        $responseRegular = Http3HeaderSupport::normalize($responseHeaders);
        $responsePairs = [...$responsePseudo, ...$responseRegular];
        $contentLength = Http3HeaderValidator::contentLength($responseRegular, $requestStreamId);

        if ($contentLength !== null && $contentLength !== \strlen($body)) {
            throw new Http3Exception('HTTP/3 content-length does not match pushed body', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $requestStreamId);
        }

        $pushId = $this->pushes->allocatePushId();
        $promiseFrame = Http3FrameCodec::encodeFrame(
            Http3FrameType::PUSH_PROMISE,
            VarInt::encode($pushId) . $this->qpack->encodeHeaderSection($promisePairs, $this->peerSettings, $requestStreamId),
        );
        $pushStreamId = $this->quic->openUnidirectionalStream();
        $pushBytes = Http3FrameCodec::encodeFrame(
            Http3FrameType::HEADERS,
            $this->qpack->encodeHeaderSection($responsePairs, $this->peerSettings, $pushStreamId),
        );

        if ($body !== '') {
            $pushBytes .= Http3FrameCodec::encodeFrame(Http3FrameType::DATA, $body);
        }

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
            $promiseRegular,
            $priority,
            $pushStreamId,
            $status,
            $responseRegular,
            $body,
            $fin,
        );

        return $pushId;
    }

    /**
     * @param callable(Http3Push): void $callback
     */
    public function onPushPromise(callable $callback): self
    {
        $this->pushes->onPushPromise($callback);

        return $this;
    }

    /**
     * @param callable(Http3Push): void $callback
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

        if (!$this->isServer && $this->initialized && !$this->quic->isClosed() && ($streamId & 0x03) === 0) {
            $this->writePriorityUpdate($streamId, $priority, false);
        }
    }

    public function sendPriorityUpdate(int $elementId, Http3Priority $priority, bool $push = false): void
    {
        if ($this->isServer) {
            throw new Http3Exception('Only clients send HTTP/3 PRIORITY_UPDATE frames');
        }

        if ($elementId < 0) {
            throw new Http3Exception('HTTP/3 priority update identifier must not be negative');
        }

        $this->assertInitialized();
        $this->writePriorityUpdate($elementId, $priority, $push);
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
     * @return list<int>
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

    public function goAway(int $id, int $errorCode = 0): void
    {
        if ($id < 0 || $errorCode < 0) {
            throw new Http3Exception('GOAWAY identifiers and error codes must not be negative');
        }

        if ($this->isServer && ($id & 0x03) !== 0x00) {
            throw new Http3Exception('Server GOAWAY identifier must be a client-initiated bidirectional stream ID', 0, null, Http3ErrorCode::H3_ID_ERROR);
        }

        if ($this->localGoAwayStreamId !== null && $id > $this->localGoAwayStreamId) {
            throw new Http3Exception('GOAWAY identifier must not increase', 0, null, Http3ErrorCode::H3_ID_ERROR);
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
     * @param callable(int, int): void $callback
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
     * @param callable(int, int): void $callback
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

        if (!isset($this->cancelledStreams[$streamId]) && $this->quic->isConnected() && !$this->quic->isClosed()) {
            try {
                $this->quic->stopSending($streamId, $errorCode);
            } catch (QuicException $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }
        }

        $this->propagateStreamReset($streamId, $errorCode, $reliableSize);
    }

    public function handleStopSending(int $streamId, int $errorCode = 0): void
    {
        if (!$this->acceptsApplicationData()) {
            return;
        }

        $this->recordBounded($this->stoppedStreams, $streamId, $errorCode);

        if (!$this->quic->isStreamReset($streamId) && $this->quic->isConnected() && !$this->quic->isClosed()) {
            try {
                $this->quic->resetStream($streamId, $errorCode);
            } catch (QuicException $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }
        }

        $this->propagateStreamReset($streamId, $errorCode, 0);
    }

    public function pollStreamCancellations(): void
    {
        if (!$this->acceptsApplicationData()) {
            return;
        }

        $streamIds = [
            ...\array_keys($this->requests),
            ...\array_keys($this->responses),
            ...\array_keys($this->streamSessions),
            ...\array_keys($this->clientRequestStreams),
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
                $this->handleStreamReset(
                    $streamId,
                    $this->quic->resetErrorCode($streamId) ?? 0,
                    $this->quic->resetReliableSize($streamId) ?? 0,
                );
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
        $this->webTransportConnectStreams[$streamId] = true;
        $this->pendingClientWtSessions[$streamId] = $session;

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

        if ($request->method !== 'CONNECT' || $request->scheme !== 'https') {
            throw new Http3Exception('WebTransport-h3 session requires CONNECT with :scheme=https');
        }

        if ($request->authority === '' || $request->path === '' || $request->path[0] !== '/') {
            throw new Http3Exception('WebTransport-h3 session requires :authority and :path');
        }

        $sessionId = $request->streamId;

        if (($sessionId & 0x03) !== 0x00) {
            throw new Http3Exception('WebTransport session ID must be a client-initiated bidirectional stream');
        }

        if (!$this->supportsWebTransport()) {
            throw new Http3Exception('WebTransport-h3 requirements are not met by connection settings or transport parameters');
        }

        if (isset($this->webTransportSessions[$sessionId])) {
            throw new Http3Exception('WebTransport session already exists for stream ' . $sessionId);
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
        $this->webTransportConnectStreams[$id] = true;
        unset($this->closedWebTransportSessions[$id]);

        if (isset($this->pendingDatagrams[$id])) {
            $datagrams = $this->pendingDatagrams[$id];
            $this->forgetPendingDatagramSession($id);

            foreach ($datagrams as $payload) {
                $session->deliverDatagram($payload);
            }
        }

        if (isset($this->pendingWtStreamEvents[$id])) {
            $events = $this->pendingWtStreamEvents[$id];
            $this->forgetPendingWtStreamEventSession($id);

            foreach ($events as $event) {
                try {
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

                    if (isset($this->pendingStreamResets[$event['streamId']])) {
                        [$resetCode, $reliableSize] = $this->pendingStreamResets[$event['streamId']];
                        unset($this->pendingStreamResets[$event['streamId']]);
                        $session->handleStreamReset($event['streamId'], $resetCode, $reliableSize);
                    }
                } catch (Http3Exception $exception) {
                    if (!$session->isClosed()) {
                        $this->rejectWebTransportStream($event['streamId'], $exception->errorCode() ?? Http3ErrorCode::H3_MESSAGE_ERROR);
                    }
                }
            }
        }
    }

    public function unregisterWebTransportSession(int $sessionId): void
    {
        unset($this->webTransportSessions[$sessionId], $this->pendingClientWtSessions[$sessionId]);

        $this->recordBounded($this->closedWebTransportSessions, $sessionId, true);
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

        $local = $this->localSettings;

        if (($local[Http3Setting::H3_DATAGRAM] ?? 0) !== 1) {
            return false;
        }

        if ($this->isServer) {
            if (($local[Http3Setting::WT_ENABLED] ?? 0) !== 1
                || ($local[Http3Setting::ENABLE_CONNECT_PROTOCOL] ?? 0) !== 1
            ) {
                return false;
            }

            if (($this->peerSettings[Http3Setting::H3_DATAGRAM] ?? 0) !== 1) {
                return false;
            }
        } else {
            if (($this->peerSettings[Http3Setting::ENABLE_CONNECT_PROTOCOL] ?? 0) !== 1
                || ($this->peerSettings[Http3Setting::H3_DATAGRAM] ?? 0) !== 1
                || ($this->peerSettings[Http3Setting::WT_ENABLED] ?? 0) !== 1
            ) {
                return false;
            }
        }

        $peerTransport = $this->quic->peerTransportParameters();
        $localTransport = $this->quic->localTransportParameters();

        if ($peerTransport === null
            || $localTransport === null
            || $peerTransport->maxDatagramFrameSize === null
            || $peerTransport->maxDatagramFrameSize <= 0
            || $localTransport->maxDatagramFrameSize === null
            || $localTransport->maxDatagramFrameSize <= 0
            || !$peerTransport->resetStreamAt
            || !$localTransport->resetStreamAt
        ) {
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

        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session === null) {
            throw new Http3Exception('Unknown WebTransport session');
        }

        if ($session->isClosed()) {
            throw new Http3Exception('WebTransport session is closed');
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

    public function sendWebTransportCapsule(int $sessionId, int $type, string $value, bool $fin = false): void
    {
        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session !== null && $session->isClosed()) {
            throw new Http3Exception('WebTransport session is closed');
        }

        $frame = Http3FrameCodec::encodeFrame(
            Http3FrameType::DATA,
            CapsuleCodec::encode(new Capsule($type, $value)),
        );
        $this->quic->writeStream($sessionId, $frame, $fin);
    }

    public function resetWebTransportStream(int $sessionId, int $streamId, int $errorCode, int $reliableSize): void
    {
        if ($errorCode < 0 || $errorCode > WebTransportCapsule::MAX_APPLICATION_ERROR) {
            throw new Http3Exception('WebTransport application error code must be an unsigned 32-bit integer');
        }

        if ($reliableSize < 0) {
            throw new Http3Exception('WebTransport reliable size must not be negative');
        }

        $this->quic->resetStreamAt(
            $streamId,
            WebTransportCapsule::applicationToHttpCode($errorCode),
            $reliableSize,
        );
    }

    public function failWebTransportSession(int $sessionId, int $errorCode): void
    {
        if ($this->quic->isClosed()) {
            return;
        }

        try {
            if (!$this->quic->isStreamReset($sessionId)) {
                $this->quic->resetStream($sessionId, $errorCode);
            }
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }

        try {
            $this->quic->stopSending($sessionId, $errorCode);
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }
    }

    private function writePriorityUpdate(int $elementId, Http3Priority $priority, bool $push): void
    {
        $type = $push ? Http3FrameType::PRIORITY_UPDATE_PUSH : Http3FrameType::PRIORITY_UPDATE_REQUEST;
        $payload = VarInt::encode($elementId) . $priority->toHeader();
        $this->quic->writeStream(
            $this->controlStreamId,
            Http3FrameCodec::encodeFrame($type, $payload),
            false,
        );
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

    private function acceptsApplicationData(): bool
    {
        return $this->quic->isConnected() || $this->quic->isEarlyDataAuthenticated();
    }

    private function callbackConnectionClosed(): void
    {
        $sessions = $this->webTransportSessions;
        $this->webTransportSessions = [];
        $this->pendingClientWtSessions = [];

        foreach ($sessions as $session) {
            if (!$session->isClosed()) {
                $session->markRemoteClosed(null, 'HTTP/3 connection closed');
            }
        }
    }

    private function callbackStreamData(int $streamId, string $data, bool $fin): void
    {
        try {
            $this->handleStreamData($streamId, $data, $fin);
        } catch (Http3Exception $exception) {
            $this->handleHttp3Exception($exception);
        } catch (QuicException $exception) {
            $this->handleHttp3Exception(new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::H3_INTERNAL_ERROR, null));
        }
    }

    private function callbackDatagram(string $payload): void
    {
        try {
            $this->handleDatagram($payload);
        } catch (Http3Exception $exception) {
            $this->handleHttp3Exception($exception);
        } catch (QuicException $exception) {
            $this->handleHttp3Exception(new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::H3_INTERNAL_ERROR, null));
        }
    }

    private function callbackStreamReset(int $streamId, int $errorCode, ?int $reliableSize): void
    {
        if (isset($this->cancelledStreams[$streamId])) {
            return;
        }

        try {
            $this->handleStreamReset($streamId, $errorCode, $reliableSize ?? 0);
        } catch (Http3Exception $exception) {
            $this->handleHttp3Exception($exception);
        } catch (QuicException $exception) {
            $this->handleHttp3Exception(new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::H3_INTERNAL_ERROR, null));
        }
    }

    private function callbackStopSending(int $streamId, int $errorCode): void
    {
        if (isset($this->stoppedStreams[$streamId])) {
            return;
        }

        try {
            $this->handleStopSending($streamId, $errorCode);
        } catch (Http3Exception $exception) {
            $this->handleHttp3Exception($exception);
        } catch (QuicException $exception) {
            $this->handleHttp3Exception(new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::H3_INTERNAL_ERROR, null));
        }
    }

    private function handleHttp3Exception(Http3Exception $exception): void
    {
        if ($this->quic->isClosed()) {
            return;
        }

        $code = $exception->errorCode() ?? Http3ErrorCode::H3_GENERAL_PROTOCOL_ERROR;
        $streamId = $exception->streamId();

        if ($this->isWebTransportScopedErrorCode($code)) {
            if ($streamId !== null) {
                $this->failStream($streamId, $code, $exception->getMessage());
            }

            return;
        }

        if ($streamId !== null && $code === Http3ErrorCode::H3_MESSAGE_ERROR) {
            $this->failStream($streamId, $code, $exception->getMessage());

            return;
        }

        $this->failConnection($code, $exception->getMessage());
    }

    private function isWebTransportScopedErrorCode(int $code): bool
    {
        return $code === WebTransportCapsule::WT_BUFFERED_STREAM_REJECTED
            || $code === WebTransportCapsule::WT_SESSION_GONE
            || $code === WebTransportCapsule::WT_FLOW_CONTROL_ERROR
            || $code === WebTransportCapsule::WT_ALPN_ERROR;
    }

    private function failConnection(int $errorCode, string $message): void
    {
        if ($this->quic->isClosed()) {
            return;
        }

        try {
            $this->quic->close($errorCode, $message, false, true);
        } catch (\Throwable $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }
    }

    private function failStream(int $streamId, int $errorCode, string $message): void
    {
        try {
            if (!$this->quic->isStreamReset($streamId)) {
                $this->quic->resetStream($streamId, $errorCode);
            }

            $this->quic->stopSending($streamId, $errorCode);
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }

        $session = $this->webTransportSessions[$streamId] ?? null;

        if ($session !== null && !$session->isClosed()) {
            $session->markRemoteClosed($errorCode, $message);
        }

        unset($this->requests[$streamId], $this->responses[$streamId]);
        $this->cleanupStreamState($streamId);
    }

    private function handleStreamData(int $streamId, string $data, bool $fin): void
    {
        if (!$this->acceptsApplicationData()) {
            return;
        }

        if (isset($this->retiredStreams[$streamId])) {
            return;
        }

        $kind = $this->streamKinds[$streamId] ?? self::KIND_PENDING;

        switch ($kind) {
            case self::KIND_PENDING:
                $this->streamKinds[$streamId] = self::KIND_PENDING;
                $this->bufferPendingStreamData($streamId, $data);
                $this->streamFins[$streamId] = ($this->streamFins[$streamId] ?? false) || $fin;
                $this->classifyRemoteStream($streamId);

                if (($this->streamKinds[$streamId] ?? self::KIND_PENDING) === self::KIND_PENDING
                    && ($this->streamFins[$streamId] ?? false)
                ) {
                    if (($this->streamBuffers[$streamId] ?? '') === '') {
                        $this->cleanupStreamState($streamId);
                    }
                }

                return;
            case self::KIND_IGNORED:
                return;
            case self::KIND_WT:
                $this->routeWebTransportData($streamId, $data, $fin);

                return;
            case self::KIND_CONTROL:
                $this->processControlData($streamId, $data);

                if ($fin) {
                    throw new Http3Exception('HTTP/3 control stream was closed', 0, null, Http3ErrorCode::H3_CLOSED_CRITICAL_STREAM);
                }

                return;
            case self::KIND_QPACK_ENCODER:
                $this->processQpackEncoderData($data);

                if ($fin) {
                    throw new Http3Exception('HTTP/3 QPACK encoder stream was closed', 0, null, Http3ErrorCode::H3_CLOSED_CRITICAL_STREAM);
                }

                return;
            case self::KIND_QPACK_DECODER:
                try {
                    $this->qpack->feedDecoderStream($data, $this->peerSettings);
                } catch (Http3Exception $exception) {
                    if ($exception->errorCode() === null) {
                        throw new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::QPACK_DECODER_STREAM_ERROR, null);
                    }

                    throw $exception;
                }

                if ($fin) {
                    throw new Http3Exception('HTTP/3 QPACK decoder stream was closed', 0, null, Http3ErrorCode::H3_CLOSED_CRITICAL_STREAM);
                }

                return;
            case self::KIND_PUSH:
                $pushId = $this->pushes->pushIdForStream($streamId);

                if ($pushId === null) {
                    throw new Http3Exception('Unknown HTTP/3 push stream', 0, null, Http3ErrorCode::H3_ID_ERROR);
                }

                $this->processPushStreamData($streamId, $pushId, $data, $fin);

                return;
            case self::KIND_REQUEST:
                $this->processRequestStreamData($streamId, $data, $fin);

                return;
        }
    }

    private function bufferPendingStreamData(int $streamId, string $data): void
    {
        $length = \strlen($data);

        if ($length === 0) {
            return;
        }

        if ($this->pendingStreamBufferBytes + $length > self::MAX_PENDING_STREAM_BYTES) {
            throw new Http3Exception('HTTP/3 pending stream buffer limit exceeded', 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD);
        }

        $this->streamBuffers[$streamId] = ($this->streamBuffers[$streamId] ?? '') . $data;
        $this->pendingStreamBufferBytes += $length;
    }

    private function takePendingStreamBuffer(int $streamId): string
    {
        $buffer = $this->streamBuffers[$streamId] ?? '';

        if ($buffer !== '') {
            $this->pendingStreamBufferBytes -= \strlen($buffer);
        }

        unset($this->streamBuffers[$streamId]);

        return $buffer;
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
            $this->takePendingStreamBuffer($streamId);
            unset($this->streamFins[$streamId]);

            return;
        }

        if ($isUnidirectional) {
            if ($first === 0x01) {
                if ($this->isServer) {
                    throw new Http3Exception('Client cannot open HTTP/3 push stream', 0, null, Http3ErrorCode::H3_STREAM_CREATION_ERROR);
                }

                $consumedPush = 0;
                $pushId = VarIntReader::tryRead($buffer, $consumed, $consumedPush);

                if ($pushId === null) {
                    return;
                }

                if ($pushId > $this->pushes->localMaxPushId()) {
                    throw new Http3Exception('HTTP/3 push ID exceeds MAX_PUSH_ID', 0, null, Http3ErrorCode::H3_ID_ERROR);
                }

                try {
                    $this->pushes->registerPushStream($streamId, $pushId);
                } catch (Http3Exception $exception) {
                    throw new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::H3_ID_ERROR, null);
                }

                $this->streamKinds[$streamId] = self::KIND_PUSH;
                $this->streamParsers[$streamId] = new Http3FrameParser();
                $remaining = \substr($buffer, $consumed + $consumedPush);
                $this->takePendingStreamBuffer($streamId);
                unset($this->streamFins[$streamId]);
                $this->processPushStreamData($streamId, $pushId, $remaining, $fin);

                return;
            }

            if ($first === 0x00) {
                if ($this->peerControlStreamId !== null) {
                    throw new Http3Exception('Duplicate HTTP/3 control stream', 0, null, Http3ErrorCode::H3_STREAM_CREATION_ERROR);
                }

                $this->peerControlStreamId = $streamId;
                $this->streamKinds[$streamId] = self::KIND_CONTROL;
                $this->streamParsers[$streamId] = new Http3FrameParser();
                $remaining = \substr($buffer, $consumed);
                $this->takePendingStreamBuffer($streamId);
                unset($this->streamFins[$streamId]);
                $this->processControlData($streamId, $remaining);

                if ($fin) {
                    throw new Http3Exception('HTTP/3 control stream was closed', 0, null, Http3ErrorCode::H3_CLOSED_CRITICAL_STREAM);
                }

                return;
            }

            if ($first === 0x02) {
                if ($this->peerQpackEncoderStreamId !== null) {
                    throw new Http3Exception('Duplicate HTTP/3 QPACK encoder stream', 0, null, Http3ErrorCode::H3_STREAM_CREATION_ERROR);
                }

                $this->peerQpackEncoderStreamId = $streamId;
                $this->streamKinds[$streamId] = self::KIND_QPACK_ENCODER;
                $remaining = \substr($buffer, $consumed);
                $this->takePendingStreamBuffer($streamId);
                unset($this->streamFins[$streamId]);
                $this->processQpackEncoderData($remaining);

                if ($fin) {
                    throw new Http3Exception('HTTP/3 QPACK encoder stream was closed', 0, null, Http3ErrorCode::H3_CLOSED_CRITICAL_STREAM);
                }

                return;
            }

            if ($first === 0x03) {
                if ($this->peerQpackDecoderStreamId !== null) {
                    throw new Http3Exception('Duplicate HTTP/3 QPACK decoder stream', 0, null, Http3ErrorCode::H3_STREAM_CREATION_ERROR);
                }

                $this->peerQpackDecoderStreamId = $streamId;
                $this->streamKinds[$streamId] = self::KIND_QPACK_DECODER;
                $remaining = \substr($buffer, $consumed);
                $this->takePendingStreamBuffer($streamId);
                unset($this->streamFins[$streamId]);

                try {
                    $this->qpack->feedDecoderStream($remaining, $this->peerSettings);
                } catch (Http3Exception $exception) {
                    if ($exception->errorCode() === null) {
                        throw new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::QPACK_DECODER_STREAM_ERROR, null);
                    }

                    throw $exception;
                }

                if ($fin) {
                    throw new Http3Exception('HTTP/3 QPACK decoder stream was closed', 0, null, Http3ErrorCode::H3_CLOSED_CRITICAL_STREAM);
                }

                return;
            }

            if ($first === 0x54) {
                $consumedSession = 0;
                $sessionId = VarIntReader::tryRead($buffer, $consumed, $consumedSession);

                if ($sessionId === null) {
                    return;
                }

                if (($sessionId & 0x03) !== 0x00) {
                    throw new Http3Exception('Invalid WebTransport session ID', 0, null, Http3ErrorCode::H3_ID_ERROR);
                }

                $this->streamKinds[$streamId] = self::KIND_WT;
                $this->streamSessions[$streamId] = $sessionId;
                $headerLength = $consumed + $consumedSession;
                $remaining = $headerLength >= \strlen($buffer) ? '' : \substr($buffer, $headerLength);
                $this->takePendingStreamBuffer($streamId);
                unset($this->streamFins[$streamId]);
                $this->openAndRouteWebTransportStream($streamId, $sessionId, false, $remaining, $fin, $headerLength);

                return;
            }

            $this->streamKinds[$streamId] = self::KIND_IGNORED;
            $this->takePendingStreamBuffer($streamId);
            unset($this->streamFins[$streamId]);

            return;
        }

        if ($first === 0x41) {
            $consumedSession = 0;
            $sessionId = VarIntReader::tryRead($buffer, $consumed, $consumedSession);

            if ($sessionId === null) {
                return;
            }

            if (($sessionId & 0x03) !== 0x00) {
                throw new Http3Exception('Invalid WebTransport session ID', 0, null, Http3ErrorCode::H3_ID_ERROR);
            }

            $this->streamKinds[$streamId] = self::KIND_WT;
            $this->streamSessions[$streamId] = $sessionId;
            $headerLength = $consumed + $consumedSession;
            $remaining = $headerLength >= \strlen($buffer) ? '' : \substr($buffer, $headerLength);
            $this->takePendingStreamBuffer($streamId);
            unset($this->streamFins[$streamId]);
            $this->openAndRouteWebTransportStream($streamId, $sessionId, true, $remaining, $fin, $headerLength);

            return;
        }

        if (!$this->isServer) {
            throw new Http3Exception('Unexpected server-initiated bidirectional stream', 0, null, Http3ErrorCode::H3_STREAM_CREATION_ERROR);
        }

        if (!$this->ready) {
            return;
        }

        $this->streamKinds[$streamId] = self::KIND_REQUEST;
        $this->streamParsers[$streamId] = new Http3FrameParser();
        $buffer = $this->takePendingStreamBuffer($streamId);
        unset($this->streamFins[$streamId]);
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

        foreach (\array_keys($this->pendingPriorityUpdates) as $streamId) {
            if (\is_int($streamId) && isset($this->requests[$streamId])) {
                $this->applyPendingPriorityUpdate($streamId);
            }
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
        if (isset($this->closedWebTransportSessions[$sessionId])
            || ($this->webTransportSessions[$sessionId] ?? null)?->isClosed() === true
        ) {
            $this->rejectWebTransportStream($streamId, WebTransportCapsule::WT_SESSION_GONE);

            return;
        }

        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session === null) {
            $this->bufferWtStreamEvent($streamId, $sessionId, $bidirectional, $data, $fin, true);

            return;
        }

        try {
            $session->acceptRemoteStream($streamId, $bidirectional, $data, $fin, $headerLength);

            if (isset($this->pendingStreamResets[$streamId])) {
                [$resetCode, $reliableSize] = $this->pendingStreamResets[$streamId];
                unset($this->pendingStreamResets[$streamId]);
                $session->handleStreamReset($streamId, $resetCode, $reliableSize);
            }
        } catch (Http3Exception $exception) {
            if (!$session->isClosed()) {
                throw $exception;
            }
        }
    }

    private function routeWebTransportData(int $streamId, string $data, bool $fin): void
    {
        if ($this->quic->isStreamReset($streamId) && !isset($this->cancelledStreams[$streamId])) {
            $this->handleStreamReset(
                $streamId,
                $this->quic->resetErrorCode($streamId) ?? 0,
                $this->quic->resetReliableSize($streamId) ?? 0,
            );

            return;
        }

        $sessionId = $this->streamSessions[$streamId] ?? null;

        if ($sessionId === null) {
            throw new Http3Exception('WebTransport stream has no session', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        if (isset($this->closedWebTransportSessions[$sessionId])
            || ($this->webTransportSessions[$sessionId] ?? null)?->isClosed() === true
        ) {
            $this->rejectWebTransportStream($streamId, WebTransportCapsule::WT_SESSION_GONE);

            return;
        }

        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session === null) {
            $this->bufferWtStreamEvent($streamId, $sessionId, false, $data, $fin, false);

            return;
        }

        try {
            $session->receiveStreamData($streamId, $data, $fin);
        } catch (Http3Exception $exception) {
            if ($session->isClosed()) {
                return;
            }

            $code = $exception->errorCode() ?? Http3ErrorCode::H3_MESSAGE_ERROR;

            if ($code === WebTransportCapsule::WT_FLOW_CONTROL_ERROR) {
                $this->failWebTransportSession($sessionId, $code);

                return;
            }

            $this->rejectWebTransportStream($streamId, $code);

            return;
        }
    }

    private function bufferWtStreamEvent(
        int $streamId,
        int $sessionId,
        bool $bidirectional,
        string $data,
        bool $fin,
        bool $header,
    ): void {
        $length = \strlen($data);

        if ($this->pendingWtStreamEventCount >= self::MAX_PENDING_WT_STREAM_EVENTS
            || $this->pendingWtStreamEventBytes + $length > self::MAX_PENDING_WT_STREAM_EVENT_BYTES
        ) {
            $this->rejectWebTransportStream($streamId, WebTransportCapsule::WT_BUFFERED_STREAM_REJECTED);

            return;
        }

        $this->pendingWtStreamEvents[$sessionId][] = [
            'streamId' => $streamId,
            'bidirectional' => $bidirectional,
            'data' => $data,
            'fin' => $fin,
            'header' => $header,
        ];
        $this->pendingWtStreamEventOrder[] = [$sessionId, $streamId];
        $this->pendingWtStreamEventCount++;
        $this->pendingWtStreamEventBytes += $length;
    }

    private function forgetPendingWtStreamEventSession(int $sessionId): void
    {
        $events = $this->pendingWtStreamEvents[$sessionId] ?? [];
        unset($this->pendingWtStreamEvents[$sessionId]);

        foreach ($events as $event) {
            $this->pendingWtStreamEventBytes -= \strlen($event['data']);
            $this->pendingWtStreamEventCount--;
        }

        $this->pendingWtStreamEventOrder = \array_values(\array_filter(
            $this->pendingWtStreamEventOrder,
            static fn (array $entry): bool => $entry[0] !== $sessionId,
        ));
    }

    private function rejectWebTransportStream(int $streamId, int $errorCode): void
    {
        $this->recordBounded($this->retiredStreams, $streamId, true);

        try {
            if (!$this->quic->isStreamReset($streamId)) {
                $this->quic->resetStream($streamId, $errorCode);
            }

            $this->quic->stopSending($streamId, $errorCode);
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }
    }

    private function processControlData(int $streamId, string $data): void
    {
        $parser = $this->streamParsers[$streamId] ?? new Http3FrameParser();
        $this->streamParsers[$streamId] = $parser;

        foreach ($parser->push($data) as $frame) {
            $type = $frame->type;

            if (!$this->settingsReceived) {
                if ($type !== Http3FrameType::SETTINGS) {
                    throw new Http3Exception('HTTP/3 control stream must start with SETTINGS', 0, null, Http3ErrorCode::H3_MISSING_SETTINGS);
                }

                $this->settingsReceived = true;
            } elseif ($type === Http3FrameType::SETTINGS) {
                throw new Http3Exception('Duplicate HTTP/3 SETTINGS frame', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
            }

            if ($this->isReservedFrameType($type) || \in_array($type, [
                Http3FrameType::DATA,
                Http3FrameType::HEADERS,
                Http3FrameType::PUSH_PROMISE,
            ], true)) {
                throw new Http3Exception('HTTP/3 frame type is not allowed on a control stream', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
            }

            if ($type === Http3FrameType::SETTINGS) {
                $this->peerSettings = Http3Settings::decode($frame->payload);
                $this->ready = true;
                $this->webTransportSupported = null;

                if (($this->peerSettings[Http3Setting::H3_DATAGRAM] ?? 0) !== 1) {
                    $this->pendingDatagrams = [];
                    $this->pendingDatagramOrder = [];
                    $this->pendingDatagramCount = 0;
                    $this->pendingDatagramBytes = 0;
                }
                $this->qpack->setPeerMaxTableCapacity(
                    $this->peerSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0,
                );

                foreach ($this->readyCallbacks as $callback) {
                    $callback($this);
                }

                $this->readyCallbacks = [];
                $this->flushPendingRemoteStreams();

                continue;
            }

            if ($type === Http3FrameType::GOAWAY) {
                $offset = 0;

                try {
                    $goAwayId = VarInt::decode($frame->payload, $offset);
                    $goAwayErrorCode = VarInt::decode($frame->payload, $offset);
                } catch (QuicException $exception) {
                    throw new Http3Exception('Malformed HTTP/3 GOAWAY frame', 0, $exception, Http3ErrorCode::H3_FRAME_ERROR, null);
                }

                if ($offset !== \strlen($frame->payload)) {
                    throw new Http3Exception('Trailing bytes in HTTP/3 GOAWAY frame', 0, null, Http3ErrorCode::H3_FRAME_ERROR);
                }

                if (!$this->isServer && ($goAwayId & 0x03) !== 0x00) {
                    throw new Http3Exception('Server GOAWAY must reference a client-initiated bidirectional stream', 0, null, Http3ErrorCode::H3_ID_ERROR);
                }

                if ($this->peerGoAwayStreamId !== null && $goAwayId > $this->peerGoAwayStreamId) {
                    throw new Http3Exception('HTTP/3 GOAWAY identifier increased', 0, null, Http3ErrorCode::H3_ID_ERROR);
                }

                $this->peerGoAwayStreamId = $goAwayId;
                $this->peerGoAwayErrorCode = $goAwayErrorCode;

                foreach ($this->goAwayCallbacks as $callback) {
                    $callback($goAwayId, $goAwayErrorCode);
                }

                foreach ($this->webTransportSessions as $session) {
                    if ($session->isClosed()) {
                        continue;
                    }

                    if ($goAwayErrorCode === 0) {
                        $session->markRemoteDraining(null, '');
                    } else {
                        $session->markRemoteClosed($goAwayErrorCode, 'HTTP/3 GOAWAY');
                    }
                }

                continue;
            }

            if ($type === Http3FrameType::MAX_PUSH_ID) {
                if (!$this->isServer) {
                    throw new Http3Exception('Server must not send HTTP/3 MAX_PUSH_ID', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
                }

                try {
                    $maxPushId = VarIntReader::decodeSingle($frame->payload, 'MAX_PUSH_ID');
                } catch (Http3Exception $exception) {
                    throw new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::H3_FRAME_ERROR, null);
                }

                $peerMaxPushId = $this->pushes->peerMaxPushId();

                if ($peerMaxPushId !== null && $maxPushId < $peerMaxPushId) {
                    throw new Http3Exception('HTTP/3 MAX_PUSH_ID decreased', 0, null, Http3ErrorCode::H3_ID_ERROR);
                }

                $this->pushes->setPeerMaxPushId($maxPushId);

                continue;
            }

            if ($type === Http3FrameType::CANCEL_PUSH) {
                try {
                    $pushId = VarIntReader::decodeSingle($frame->payload, 'CANCEL_PUSH');
                } catch (Http3Exception $exception) {
                    throw new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::H3_FRAME_ERROR, null);
                }

                if ($this->isServer) {
                    if (!$this->pushes->isPushIdPromised($pushId)
                        || ($this->pushes->peerMaxPushId() !== null && $pushId > $this->pushes->peerMaxPushId())
                    ) {
                        throw new Http3Exception('CANCEL_PUSH references an unpromised push ID', 0, null, Http3ErrorCode::H3_ID_ERROR);
                    }

                    $this->cancelServerPush($pushId, self::ERROR_REQUEST_CANCELLED);
                } else {
                    if ($pushId > $this->pushes->localMaxPushId() || !$this->pushes->isPushIdPromised($pushId)) {
                        throw new Http3Exception('CANCEL_PUSH references an unpromised push ID', 0, null, Http3ErrorCode::H3_ID_ERROR);
                    }

                    $pushStreamId = $this->pushes->markClientCancelled($pushId, self::ERROR_REQUEST_CANCELLED);

                    if ($pushStreamId !== null) {
                        try {
                            $this->quic->stopSending($pushStreamId, self::ERROR_REQUEST_CANCELLED);
                        } catch (QuicException $error) {
                            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
                        }
                    }
                }

                continue;
            }

            if ($type === Http3FrameType::PRIORITY_UPDATE_REQUEST) {
                if (!$this->isServer) {
                    throw new Http3Exception('Server must not send HTTP/3 PRIORITY_UPDATE', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
                }

                $offset = 0;

                try {
                    $elementId = VarInt::decode($frame->payload, $offset);
                } catch (QuicException $exception) {
                    throw new Http3Exception('Malformed HTTP/3 PRIORITY_UPDATE frame', 0, $exception, Http3ErrorCode::H3_FRAME_ERROR, null);
                }

                if (($elementId & 0x03) !== 0x00) {
                    throw new Http3Exception('PRIORITY_UPDATE must reference a request stream', 0, null, Http3ErrorCode::H3_ID_ERROR);
                }

                $priority = Http3Priority::parse(\substr($frame->payload, $offset));
                $this->applyPriorityUpdate($elementId, $priority, false);

                continue;
            }

            if ($type === Http3FrameType::PRIORITY_UPDATE_PUSH) {
                if (!$this->isServer) {
                    throw new Http3Exception('Server must not send HTTP/3 PRIORITY_UPDATE', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
                }

                $offset = 0;

                try {
                    $pushId = VarInt::decode($frame->payload, $offset);
                } catch (QuicException $exception) {
                    throw new Http3Exception('Malformed HTTP/3 PRIORITY_UPDATE frame', 0, $exception, Http3ErrorCode::H3_FRAME_ERROR, null);
                }

                if (!$this->pushes->isPushIdPromised($pushId)
                    || ($this->pushes->peerMaxPushId() !== null && $pushId > $this->pushes->peerMaxPushId())
                ) {
                    throw new Http3Exception('PRIORITY_UPDATE references an unpromised push ID', 0, null, Http3ErrorCode::H3_ID_ERROR);
                }

                $priority = Http3Priority::parse(\substr($frame->payload, $offset));
                $this->applyPriorityUpdate($pushId, $priority, true);

                continue;
            }
        }
    }

    private function isReservedFrameType(int $type): bool
    {
        return $type >= 0x21 && (($type - 0x21) % 0x1f) === 0;
    }

    private function processRequestStreamData(int $streamId, string $data, bool $fin): void
    {
        if (!$this->ready || !$this->acceptsApplicationData()) {
            return;
        }

        $parser = $this->streamParsers[$streamId] ?? new Http3FrameParser();
        $this->streamParsers[$streamId] = $parser;

        $frames = $parser->push($data);

        $this->processRequestFrames($streamId, $frames);

        if ($fin) {
            $this->finishRequestStream($streamId);
        }
    }

    /**
     * @param list<Http3Frame> $frames
     */
    private function processRequestFrames(int $streamId, array $frames): void
    {
        foreach ($frames as $frame) {
            if (isset($this->deferredFrames[$streamId]) || isset($this->blockedFieldStreams[$streamId])) {
                $this->deferFrame($streamId, $frame, 'request', null);

                continue;
            }

            $type = $frame->type;

            if ($this->isReservedFrameType($type) || \in_array($type, [
                Http3FrameType::SETTINGS,
                Http3FrameType::GOAWAY,
                Http3FrameType::MAX_PUSH_ID,
                Http3FrameType::CANCEL_PUSH,
                Http3FrameType::PRIORITY_UPDATE_REQUEST,
                Http3FrameType::PRIORITY_UPDATE_PUSH,
            ], true)) {
                throw new Http3Exception('HTTP/3 frame type is not allowed on a request stream', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
            }

            if ($type === Http3FrameType::PUSH_PROMISE) {
                if ($this->isServer) {
                    throw new Http3Exception('Server must not receive HTTP/3 PUSH_PROMISE', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
                }

                $this->handlePushPromiseFrame($streamId, $frame->payload);

                continue;
            }

            if ($type === Http3FrameType::HEADERS) {
                $kind = $this->frameSectionKind($streamId);
                $this->checkFieldSectionPayloadSize($frame->payload, $streamId);
                $headers = $this->qpack->decodeHeaderSection($streamId, $frame->payload, $kind);

                if ($headers === null) {
                    $this->blockedFieldStreams[$streamId] = true;

                    continue;
                }

                $this->handleHeadersFrame($streamId, $headers, $kind);

                continue;
            }

            if ($type === Http3FrameType::DATA) {
                $this->handleRequestDataFrame($streamId, $frame->payload);
            }
        }
    }

    private function frameSectionKind(int $streamId): string
    {
        if ($this->isServer) {
            return isset($this->streamInitialHeadersSeen[$streamId]) ? 'trailers' : 'headers';
        }

        return isset($this->streamFinalHeadersSeen[$streamId]) ? 'trailers' : 'headers';
    }

    private function checkFieldSectionPayloadSize(string $payload, int $streamId): void
    {
        $limit = $this->localSettings[Http3Setting::MAX_FIELD_SECTION_SIZE] ?? 0;

        if ($limit > 0 && \strlen($payload) > $limit) {
            throw new Http3Exception('HTTP/3 field section exceeds maximum size', 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD, $streamId);
        }
    }

    private function handleRequestDataFrame(int $streamId, string $payload): void
    {
        $isWebTransport = isset($this->webTransportConnectStreams[$streamId])
            || isset($this->webTransportSessions[$streamId])
            || (($this->requests[$streamId] ?? null)?->protocol === 'webtransport-h3');

        if ($isWebTransport) {
            if (isset($this->closedWebTransportSessions[$streamId])) {
                throw new Http3Exception('Data received after WebTransport session close', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            if ($this->isServer) {
                if (!isset($this->streamInitialHeadersSeen[$streamId])) {
                    throw new Http3Exception('DATA frame before HEADERS frame', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
                }
            } elseif (!isset($this->streamFinalHeadersSeen[$streamId])) {
                throw new Http3Exception('DATA frame before HEADERS frame', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
            }

            $this->handleWebTransportCapsuleData($streamId, $payload);

            return;
        }

        if (isset($this->streamTrailersSeen[$streamId])) {
            throw new Http3Exception('DATA frame after trailers', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
        }

        if ($this->isServer) {
            if (!isset($this->requests[$streamId]) || !isset($this->streamInitialHeadersSeen[$streamId])) {
                throw new Http3Exception('DATA frame before HEADERS frame', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
            }
        } elseif (!isset($this->responses[$streamId]) || !isset($this->streamFinalHeadersSeen[$streamId])) {
            throw new Http3Exception('DATA frame before HEADERS frame', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
        }

        $length = \strlen($payload);

        if ($length > 0 && !$this->isServer) {
            $method = $this->clientRequestMethods[$streamId] ?? null;
            $status = $this->responses[$streamId]->status;

            if ($method === 'HEAD' || $status === 204 || $status === 304) {
                throw new Http3Exception('HTTP/3 response must not contain DATA', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }
        }

        $received = ($this->streamBodyBytes[$streamId] ?? 0) + $length;

        if ($received > self::MAX_BODY_BYTES) {
            throw new Http3Exception('HTTP/3 message body exceeds maximum allowed size', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        $expected = $this->streamContentLengths[$streamId] ?? null;

        if ($expected !== null && $received > $expected) {
            throw new Http3Exception('HTTP/3 message body exceeds content-length', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        $this->streamBodyBytes[$streamId] = $received;

        if (isset($this->requests[$streamId])) {
            $this->requests[$streamId]->body .= $payload;
        }

        if (isset($this->responses[$streamId])) {
            $this->responses[$streamId]->body .= $payload;
        }
    }

    private function finishRequestStream(int $streamId): void
    {
        $isWebTransport = isset($this->webTransportConnectStreams[$streamId])
            || isset($this->webTransportSessions[$streamId])
            || (($this->requests[$streamId] ?? null)?->protocol === 'webtransport-h3');

        if ($isWebTransport) {
            if (isset($this->closedWebTransportSessions[$streamId])) {
                $this->cleanupStreamState($streamId);

                return;
            }

            $session = $this->webTransportSessions[$streamId] ?? null;

            if ($session !== null) {
                $decoder = $this->capsuleDecoders[$streamId] ?? null;

                if ($session->hasIncompleteCapsule() || ($decoder !== null && $decoder->bufferedBytes() > 0)) {
                    $session->markRemoteClosed(null, '');
                    throw new Http3Exception('Incomplete WebTransport capsule on stream close', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
                }

                $session->markRemoteClosed();
            }

            unset($this->webTransportConnectStreams[$streamId]);
            $this->cleanupStreamState($streamId);

            return;
        }

        $expected = $this->streamContentLengths[$streamId] ?? null;
        $received = $this->streamBodyBytes[$streamId] ?? 0;

        if (isset($this->requests[$streamId])) {
            if ($expected !== null && $received !== $expected) {
                throw new Http3Exception('HTTP/3 message body does not match content-length', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            $this->requests[$streamId]->finished = true;
            unset($this->requests[$streamId]);
        }

        if (isset($this->responses[$streamId])) {
            $method = $this->clientRequestMethods[$streamId] ?? null;
            $status = $this->responses[$streamId]->status;
            $noContent = $method === 'HEAD' || $status === 204 || $status === 304;

            if (!$noContent && $expected !== null && $received !== $expected) {
                throw new Http3Exception('HTTP/3 message body does not match content-length', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            $this->responses[$streamId]->finished = true;
            $this->invokeResponseCallbacks($streamId);
            unset($this->responses[$streamId]);
        }

        $this->cleanupStreamState($streamId);
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function handleHeadersFrame(int $streamId, array $headers, string $kind = 'headers'): void
    {
        $limit = $this->localSettings[Http3Setting::MAX_FIELD_SECTION_SIZE] ?? 0;

        if ($limit > 0 && Http3HeaderValidator::fieldSectionSize($headers) > $limit) {
            throw new Http3Exception('HTTP/3 field section exceeds maximum size', 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD, $streamId);
        }

        if ($this->isServer) {
            if (!$this->ready || !$this->acceptsApplicationData()) {
                return;
            }

            if ($kind === 'trailers') {
                if (!isset($this->requests[$streamId]) || !isset($this->streamInitialHeadersSeen[$streamId])) {
                    throw new Http3Exception('Unexpected HTTP/3 trailers', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
                }

                if (isset($this->streamTrailersSeen[$streamId])) {
                    throw new Http3Exception('Duplicate HTTP/3 trailers', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
                }

                Http3HeaderValidator::validateTrailers($headers, $streamId);
                $this->requests[$streamId]->trailers = $headers;
                $this->streamTrailersSeen[$streamId] = true;

                return;
            }

            if (isset($this->streamInitialHeadersSeen[$streamId])) {
                throw new Http3Exception('Duplicate HTTP/3 request HEADERS', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            $validated = Http3HeaderValidator::validateRequestHeaders($headers, $streamId);
            $pseudo = $validated['pseudo'];
            $regular = $validated['regular'];
            $contentLength = Http3HeaderValidator::contentLength($regular, $streamId);

            $this->applyPendingPriorityUpdate($streamId);

            $request = new Http3Request(
                $streamId,
                $pseudo[':method'],
                $pseudo[':path'] ?? '',
                $pseudo[':authority'] ?? '',
                $pseudo[':scheme'] ?? '',
                $pseudo[':protocol'] ?? null,
                $regular,
                priority: $this->recordPriorityFromHeaders($streamId, $regular),
            );
            $this->requests[$streamId] = $request;
            $this->streamInitialHeadersSeen[$streamId] = true;
            $this->streamContentLengths[$streamId] = $contentLength;
            $this->streamBodyBytes[$streamId] = 0;

            if ($request->protocol === 'webtransport-h3') {
                $this->webTransportConnectStreams[$streamId] = true;
            }

            foreach ($this->requestCallbacks as $callback) {
                $callback($request);
            }

            return;
        }

        if ($kind === 'trailers') {
            if (!isset($this->responses[$streamId]) || !isset($this->streamFinalHeadersSeen[$streamId])) {
                throw new Http3Exception('Unexpected HTTP/3 response trailers', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            if (isset($this->streamTrailersSeen[$streamId])) {
                throw new Http3Exception('Duplicate HTTP/3 response trailers', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
            }

            Http3HeaderValidator::validateTrailers($headers, $streamId);
            $this->responses[$streamId]->trailers = $headers;
            $this->streamTrailersSeen[$streamId] = true;

            return;
        }

        $validated = Http3HeaderValidator::validateResponseHeaders($headers, $streamId);
        $status = (int) $validated['pseudo'][':status'];
        $regular = $validated['regular'];

        if ($status >= 100 && $status < 200) {
            return;
        }

        if (isset($this->streamFinalHeadersSeen[$streamId])) {
            throw new Http3Exception('Duplicate HTTP/3 final response HEADERS', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        $contentLength = Http3HeaderValidator::contentLength($regular, $streamId);
        $response = new Http3Response(
            $streamId,
            $status,
            $regular,
            priority: $this->recordPriorityFromHeaders($streamId, $regular),
        );

        $pendingSession = $this->pendingClientWtSessions[$streamId] ?? null;

        if ($pendingSession !== null) {
            unset($this->pendingClientWtSessions[$streamId]);

            if ($status >= 200 && $status < 300) {
                $pendingSession->markEstablished();
            } else {
                $pendingSession->markRejected();
            }
        }

        $this->responses[$streamId] = $response;
        $this->streamFinalHeadersSeen[$streamId] = true;
        $this->streamContentLengths[$streamId] = $contentLength;
        $this->streamBodyBytes[$streamId] = 0;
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

        try {
            $capsules = $decoder->push($data);
            $capsuleCount = \count($capsules);

            foreach ($capsules as $index => $capsule) {
                $session->handleCapsule($capsule);

                if ($session->isClosed()) {
                    $extra = $index + 1 < $capsuleCount || $decoder->bufferedBytes() > 0;
                    $decoder->reset();
                    unset($this->capsuleDecoders[$streamId]);

                    if ($extra) {
                        throw new Http3Exception('Data received after WebTransport session close', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
                    }

                    return;
                }
            }
        } catch (Http3Exception $exception) {
            $decoder->reset();
            unset($this->capsuleDecoders[$streamId]);

            if ($exception->streamId() === $streamId && $exception->errorCode() === Http3ErrorCode::H3_MESSAGE_ERROR) {
                throw $exception;
            }

            if ($session->isClosed()) {
                return;
            }

            $code = $exception->errorCode() ?? Http3ErrorCode::H3_MESSAGE_ERROR;
            $this->failWebTransportSession($streamId, $code);
            $session->markRemoteClosed($code, $exception->getMessage());
        }
    }

    private function handleDatagram(string $payload): void
    {
        if (!$this->acceptsApplicationData()) {
            return;
        }

        if (($this->localSettings[Http3Setting::H3_DATAGRAM] ?? 0) !== 1) {
            return;
        }

        if ($this->ready && ($this->peerSettings[Http3Setting::H3_DATAGRAM] ?? 0) !== 1) {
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

        if ($quarterStreamId > \intdiv(VarInt::MAX, 4)) {
            return;
        }

        $sessionId = $quarterStreamId * 4;
        $applicationPayload = $width === $length ? '' : \substr($payload, $width);

        if (isset($this->closedWebTransportSessions[$sessionId])) {
            return;
        }

        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session === null) {
            $this->bufferPendingDatagram($sessionId, $applicationPayload);

            return;
        }

        $session->deliverDatagram($applicationPayload);
    }

    private function bufferPendingDatagram(int $sessionId, string $payload): void
    {
        $length = \strlen($payload);

        if ($this->pendingDatagramCount >= self::MAX_PENDING_DATAGRAMS
            || $this->pendingDatagramBytes + $length > self::MAX_PENDING_DATAGRAM_BYTES
        ) {
            return;
        }

        $this->pendingDatagrams[$sessionId][] = $payload;
        $this->pendingDatagramOrder[] = [$sessionId, $payload];
        $this->pendingDatagramCount++;
        $this->pendingDatagramBytes += $length;
    }

    private function forgetPendingDatagramSession(int $sessionId): void
    {
        $datagrams = $this->pendingDatagrams[$sessionId] ?? [];
        unset($this->pendingDatagrams[$sessionId]);

        foreach ($datagrams as $payload) {
            $this->pendingDatagramBytes -= \strlen($payload);
            $this->pendingDatagramCount--;
        }

        $this->pendingDatagramOrder = \array_values(\array_filter(
            $this->pendingDatagramOrder,
            static fn (array $entry): bool => $entry[0] !== $sessionId,
        ));
    }

    private function processQpackEncoderData(string $data): void
    {
        $entries = $this->qpack->feedEncoderStream($data);

        foreach ($entries as $entry) {
            $streamId = $entry['streamId'];

            if ($entry['kind'] === 'push_promise') {
                if ($entry['pushId'] !== null) {
                    $this->applyPushPromise($streamId, $entry['pushId'], $entry['headers']);
                }

                unset($this->blockedFieldStreams[$streamId]);
                $this->resumeDeferredStream($streamId, 'request', null);

                continue;
            }

            if ($entry['kind'] === 'push_response') {
                $pushId = $this->pushes->pushIdForStream($streamId);

                if ($pushId !== null) {
                    $this->pushHeadersUpdate($pushId, $entry['headers']);
                }

                $this->resumeDeferredStream($streamId, 'push', $pushId);

                continue;
            }

            unset($this->blockedFieldStreams[$streamId]);
            $this->handleHeadersFrame($streamId, $entry['headers'], $entry['kind']);
            $this->resumeDeferredStream($streamId, 'request', null);
        }
    }

    private function handlePushPromiseFrame(int $requestStreamId, string $payload): void
    {
        if ($this->isServer) {
            throw new Http3Exception('Server must not receive HTTP/3 PUSH_PROMISE', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
        }

        if (!isset($this->clientRequestStreams[$requestStreamId])
            || isset($this->cancelledStreams[$requestStreamId])
            || $this->quic->isStreamReset($requestStreamId)
        ) {
            throw new Http3Exception('PUSH_PROMISE on unknown or closed request stream', 0, null, Http3ErrorCode::H3_ID_ERROR);
        }

        $offset = 0;

        try {
            $pushId = VarInt::decode($payload, $offset);
        } catch (QuicException $exception) {
            throw new Http3Exception('Malformed HTTP/3 PUSH_PROMISE frame', 0, $exception, Http3ErrorCode::H3_FRAME_ERROR, null);
        }

        if ($pushId > $this->pushes->localMaxPushId()) {
            throw new Http3Exception('HTTP/3 push ID exceeds MAX_PUSH_ID', 0, null, Http3ErrorCode::H3_ID_ERROR);
        }

        if ($this->pushes->isPushIdPromised($pushId)) {
            throw new Http3Exception('Duplicate HTTP/3 push ID', 0, null, Http3ErrorCode::H3_ID_ERROR);
        }

        $section = \substr($payload, $offset);
        $this->checkFieldSectionPayloadSize($section, $requestStreamId);
        $headers = $this->qpack->decodeHeaderSection(
            $requestStreamId,
            $section,
            'push_promise',
            $pushId,
        );

        if ($headers === null) {
            $this->blockedFieldStreams[$requestStreamId] = true;

            return;
        }

        $this->applyPushPromise($requestStreamId, $pushId, $headers);
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function applyPushPromise(int $requestStreamId, int $pushId, array $headers): void
    {
        if (!$this->isServer
            && (!isset($this->clientRequestStreams[$requestStreamId])
                || isset($this->cancelledStreams[$requestStreamId])
                || $this->quic->isStreamReset($requestStreamId))
        ) {
            throw new Http3Exception('PUSH_PROMISE on unknown or closed request stream', 0, null, Http3ErrorCode::H3_ID_ERROR);
        }

        $pending = $this->pushes->applyPushPromise($requestStreamId, $pushId, $headers);

        if ($pending !== null) {
            $this->processPushStreamData($pending['streamId'], $pending['pushId'], $pending['data'], $pending['fin']);
        }

        if (isset($this->pendingPriorityUpdates['push:' . $pushId])) {
            $priority = $this->pendingPriorityUpdates['push:' . $pushId];
            unset($this->pendingPriorityUpdates['push:' . $pushId]);
            $push = $this->pushes->push($pushId);

            if ($push !== null) {
                $push->priority = $priority;
            }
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

        $frames = $parser->push($data);

        $this->processPushFrames($streamId, $pushId, $frames);

        if ($fin) {
            if (!$push->headersReceived) {
                throw new Http3Exception('HTTP/3 push stream ended before response HEADERS', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            $push->finished = true;
            $this->cleanupStreamState($streamId);
        }
    }

    /**
     * @param list<Http3Frame> $frames
     */
    private function processPushFrames(int $streamId, int $pushId, array $frames): void
    {
        $push = $this->pushes->push($pushId);

        if ($push === null || $push->cancelled) {
            return;
        }

        foreach ($frames as $frame) {
            if (isset($this->deferredFrames[$streamId]) || isset($this->blockedFieldStreams[$streamId])) {
                $this->deferFrame($streamId, $frame, 'push', $pushId);

                continue;
            }

            $type = $frame->type;

            if ($this->isReservedFrameType($type) || \in_array($type, [
                Http3FrameType::SETTINGS,
                Http3FrameType::GOAWAY,
                Http3FrameType::MAX_PUSH_ID,
                Http3FrameType::CANCEL_PUSH,
                Http3FrameType::PUSH_PROMISE,
                Http3FrameType::PRIORITY_UPDATE_REQUEST,
                Http3FrameType::PRIORITY_UPDATE_PUSH,
            ], true)) {
                throw new Http3Exception('HTTP/3 frame type is not allowed on a push stream', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
            }

            if ($type === Http3FrameType::HEADERS) {
                $this->checkFieldSectionPayloadSize($frame->payload, $streamId);
                $headers = $this->qpack->decodeHeaderSection($streamId, $frame->payload, 'push_response', $pushId);

                if ($headers === null) {
                    $this->blockedFieldStreams[$streamId] = true;

                    continue;
                }

                $this->pushHeadersUpdate($pushId, $headers);

                continue;
            }

            if ($type === Http3FrameType::DATA) {
                if (!$push->headersReceived) {
                    throw new Http3Exception('DATA frame before HEADERS frame on push stream', 0, null, Http3ErrorCode::H3_FRAME_UNEXPECTED);
                }

                if (\strlen($push->body) + \strlen($frame->payload) > self::MAX_BODY_BYTES) {
                    throw new Http3Exception('HTTP/3 pushed body exceeds maximum allowed size', 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD, $streamId);
                }

                $push->body .= $frame->payload;
            }
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function pushHeadersUpdate(int $pushId, array $headers): void
    {
        try {
            $this->pushes->applyPushHeaders($pushId, $headers);
        } catch (Http3Exception $exception) {
            if ($exception->errorCode() === null) {
                throw new Http3Exception($exception->getMessage(), 0, $exception, Http3ErrorCode::H3_MESSAGE_ERROR, $exception->streamId());
            }

            throw $exception;
        }
    }

    private function deferFrame(int $streamId, Http3Frame $frame, string $kind, ?int $pushId): void
    {
        if ($this->deferredFrameCount >= self::MAX_DEFERRED_FRAMES
            || $this->deferredFrameBytes + \strlen($frame->payload) > self::MAX_DEFERRED_FRAME_BYTES
        ) {
            throw new Http3Exception('HTTP/3 deferred frame buffer limit exceeded', 0, null, Http3ErrorCode::H3_EXCESSIVE_LOAD);
        }

        $this->deferredFrames[$streamId][] = $frame;
        $this->deferredFrameCount++;
        $this->deferredFrameBytes += \strlen($frame->payload);
    }

    private function resumeDeferredStream(int $streamId, string $kind, ?int $pushId): void
    {
        unset($this->blockedFieldStreams[$streamId]);

        if (!isset($this->deferredFrames[$streamId])) {
            return;
        }

        $frames = $this->deferredFrames[$streamId];
        unset($this->deferredFrames[$streamId]);

        foreach ($frames as $frame) {
            $this->deferredFrameCount--;
            $this->deferredFrameBytes -= \strlen($frame->payload);
        }

        if ($frames === []) {
            return;
        }

        if ($kind === 'push') {
            $this->processPushFrames($streamId, $pushId ?? 0, $frames);
        } else {
            $this->processRequestFrames($streamId, $frames);
        }
    }

    private function cancelServerPush(int $pushId, int $errorCode): void
    {
        $streamId = $this->pushes->markServerPushCancelled($pushId, $errorCode);

        if ($streamId !== null && !$this->quic->isStreamFinished($streamId)) {
            try {
                $this->quic->resetStream($streamId, $errorCode);
            } catch (QuicException $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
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
            unset($this->pendingPriorityUpdates[$streamId]);
        }

        return $this->writes->priority($streamId);
    }

    private function applyPendingPriorityUpdate(int $streamId): void
    {
        $priority = $this->pendingPriorityUpdates[$streamId] ?? null;

        if ($priority === null) {
            return;
        }

        unset($this->pendingPriorityUpdates[$streamId]);
        $this->writes->recordPriority($streamId, $priority);
        $this->quic->setStreamPriority($streamId, $priority->urgency, $priority->incremental);
    }

    private function applyPriorityUpdate(int $elementId, Http3Priority $priority, bool $push): void
    {
        if ($push) {
            $pushState = $this->pushes->push($elementId);

            if ($pushState !== null) {
                $pushState->priority = $priority;

                if ($pushState->streamId !== null) {
                    $this->writes->recordPriority($pushState->streamId, $priority);
                    $this->quic->setStreamPriority($pushState->streamId, $priority->urgency, $priority->incremental);
                }
            }

            $priorityPush = $this->pushes->push($elementId);

            if ($priorityPush === null || $priorityPush->streamId === null) {
                $this->recordBounded($this->pendingPriorityUpdates, 'push:' . $elementId, $priority);
            }

            return;
        }

        $this->writes->recordPriority($elementId, $priority);
        $this->quic->setStreamPriority($elementId, $priority->urgency, $priority->incremental);

        if (!isset($this->requests[$elementId]) && !isset($this->clientRequestStreams[$elementId])) {
            $this->recordBounded($this->pendingPriorityUpdates, $elementId, $priority);
        }
    }

    private function propagateStreamReset(int $streamId, int $errorCode, int $reliableSize): void
    {
        $previous = $this->cancelledStreams[$streamId] ?? null;
        $this->recordBounded($this->cancelledStreams, $streamId, $errorCode);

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

        $pendingSession = $this->pendingClientWtSessions[$streamId] ?? null;

        if ($pendingSession !== null) {
            unset($this->pendingClientWtSessions[$streamId]);
            $pendingSession->markRejected();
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
        } elseif (isset($this->streamKinds[$streamId]) && $this->streamKinds[$streamId] === self::KIND_PENDING) {
            if (\count($this->pendingStreamResets) >= self::MAX_PENDING_RESETS && !isset($this->pendingStreamResets[$streamId])) {
                $oldest = \array_key_first($this->pendingStreamResets);
                unset($this->pendingStreamResets[$oldest]);
            }

            $this->pendingStreamResets[$streamId] = [$errorCode, $reliableSize];
        } elseif (!isset($this->requests[$streamId]) && !isset($this->responses[$streamId]) && !isset($this->streamKinds[$streamId])) {
            if (\count($this->pendingStreamResets) >= self::MAX_PENDING_RESETS && !isset($this->pendingStreamResets[$streamId])) {
                $oldest = \array_key_first($this->pendingStreamResets);
                unset($this->pendingStreamResets[$oldest]);
            }

            $this->pendingStreamResets[$streamId] = [$errorCode, $reliableSize];
        }

        if ($previous === null) {
            foreach ($this->cancelCallbacks as $callback) {
                $callback($streamId, $errorCode);
            }
        }

        unset($this->requests[$streamId], $this->responses[$streamId]);
        $this->cleanupStreamState($streamId);
    }

    private function cleanupStreamState(int $streamId): void
    {
        if (isset($this->streamBuffers[$streamId])) {
            $this->pendingStreamBufferBytes -= \strlen($this->streamBuffers[$streamId]);
        }

        unset(
            $this->streamKinds[$streamId],
            $this->streamBuffers[$streamId],
            $this->streamFins[$streamId],
            $this->streamParsers[$streamId],
            $this->streamSessions[$streamId],
            $this->requests[$streamId],
            $this->responses[$streamId],
            $this->responseCallbacks[$streamId],
            $this->streamInitialHeadersSeen[$streamId],
            $this->streamFinalHeadersSeen[$streamId],
            $this->streamTrailersSeen[$streamId],
            $this->streamContentLengths[$streamId],
            $this->streamBodyBytes[$streamId],
            $this->clientRequestStreams[$streamId],
            $this->clientRequestMethods[$streamId],
            $this->webTransportConnectStreams[$streamId],
            $this->blockedFieldStreams[$streamId],
            $this->capsuleDecoders[$streamId],
        );

        if (isset($this->deferredFrames[$streamId])) {
            foreach ($this->deferredFrames[$streamId] as $frame) {
                $this->deferredFrameCount--;
                $this->deferredFrameBytes -= \strlen($frame->payload);
            }

            unset($this->deferredFrames[$streamId]);
        }

        $this->recordBounded($this->retiredStreams, $streamId, true);
    }

    /**
     * @template TKey of int|string
     * @template TValue
     * @param array<TKey, TValue> $map
     * @param TKey $key
     * @param TValue $value
     */
    private function recordBounded(array &$map, int|string $key, mixed $value, int $limit = self::MAX_TRACKED_STREAMS): void
    {
        if (!isset($map[$key]) && \count($map) >= $limit) {
            $oldest = \array_key_first($map);

            if ($oldest !== null) {
                unset($map[$oldest]);
            }
        }

        $map[$key] = $value;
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
