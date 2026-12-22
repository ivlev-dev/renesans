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
    private const string KIND_PENDING = 'pending';
    private const string KIND_CONTROL = 'control';
    private const string KIND_REQUEST = 'request';
    private const string KIND_WT = 'wt';
    private const string KIND_IGNORED = 'ignored';
    private const string KIND_QPACK_ENCODER = 'qpack_encoder';
    private const string KIND_QPACK_DECODER = 'qpack_decoder';

    private bool $initialized = false;

    private bool $ready = false;

    private int $controlStreamId = 0;

    /** @var array<int, int> */
    private array $localSettings;

    /** @var array<int, int> */
    private array $peerSettings = [];

    /** @var array<int, string> */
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

    /** @var array<int, string> */
    private array $capsuleBuffers = [];

    private ?WebTransportSession $pendingClientWtSession = null;

    private ?QPackEncoder $qpackEncoder = null;

    private ?QPackDecoder $qpackDecoder = null;

    private ?int $qpackEncoderStreamId = null;

    private ?int $qpackDecoderStreamId = null;

    /** @var array<int, string> Stream ID => buffered HEADERS payload waiting for QPACK inserts. */
    private array $blockedHeaderBlocks = [];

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
        $this->quic->writeStream($streamId, $bytes, $fin);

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

        $this->quic->writeStream($streamId, $bytes, $fin);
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
        $this->propagateStreamReset($streamId, $errorCode, $reliableSize);
    }

    public function handleStopSending(int $streamId, int $errorCode = 0): void
    {
        $this->stoppedStreams[$streamId] = $errorCode;
        $this->propagateStreamReset($streamId, $errorCode, 0);
    }

    /**
     * Propagates RESET_STREAM/RESET_STREAM_AT observed by QuicConnection to HTTP/3
     * request callbacks and WebTransport streams.
     */
    public function pollStreamCancellations(): void
    {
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
        $transport = $this->quic->peerTransportParameters();

        return $this->ready
            && ($this->peerSettings[Http3Setting::ENABLE_CONNECT_PROTOCOL] ?? 0) === 1
            && ($this->peerSettings[Http3Setting::H3_DATAGRAM] ?? 0) === 1
            && ($this->peerSettings[Http3Setting::WT_ENABLED] ?? 0) === 1
            && $transport !== null
            && $transport->maxDatagramFrameSize !== null
            && $transport->maxDatagramFrameSize > 0;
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

        $this->quic->sendDatagram(VarInt::encode(\intdiv($sessionId, 4)) . $payload);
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
        $this->quic->writeStream($this->controlStreamId, VarInt::encode(0x00) . $settings, false);
    }

    private function handleStreamData(int $streamId, string $data, bool $fin): void
    {
        $kind = $this->streamKinds[$streamId] ?? self::KIND_PENDING;

        if ($kind === self::KIND_PENDING) {
            $this->streamKinds[$streamId] = self::KIND_PENDING;
            $this->streamBuffers[$streamId] = ($this->streamBuffers[$streamId] ?? '') . $data;
            $this->streamFins[$streamId] = ($this->streamFins[$streamId] ?? false) || $fin;
            $this->classifyRemoteStream($streamId);

            return;
        }

        if ($kind === self::KIND_IGNORED) {
            return;
        }

        if ($kind === self::KIND_WT) {
            $this->routeWebTransportData($streamId, $data, $fin);

            return;
        }

        if ($kind === self::KIND_CONTROL) {
            $this->processControlData($streamId, $data);

            return;
        }

        if ($kind === self::KIND_QPACK_ENCODER) {
            $this->processQpackEncoderData($data);

            return;
        }

        if ($kind === self::KIND_QPACK_DECODER) {
            $this->qpackEncoder()->feedDecoderStream($data);

            return;
        }

        if ($kind === self::KIND_REQUEST) {
            $this->processRequestStreamData($streamId, $data, $fin);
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
                $remaining = \substr($buffer, $consumed + $consumedSession);
                unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
                $this->openAndRouteWebTransportStream($streamId, $sessionId, false, $remaining, $fin);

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
            $remaining = \substr($buffer, $consumed + $consumedSession);
            unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
            $this->openAndRouteWebTransportStream($streamId, $sessionId, true, $remaining, $fin);

            return;
        }

        if (!$this->isServer) {
            throw new Http3Exception('Unexpected server-initiated bidirectional stream');
        }

        $this->streamKinds[$streamId] = self::KIND_REQUEST;
        $this->streamParsers[$streamId] = new Http3FrameParser();
        unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
        $this->processRequestStreamData($streamId, $buffer, $fin);
    }

    private function openAndRouteWebTransportStream(
        int $streamId,
        int $sessionId,
        bool $bidirectional,
        string $data,
        bool $fin,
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

        $session->acceptRemoteStream($streamId, $bidirectional, $data, $fin);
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

                if ($this->qpackEncoder !== null) {
                    $this->qpackEncoder->setMaxTableCapacity(
                        $this->peerSettings[Http3Setting::QPACK_MAX_TABLE_CAPACITY] ?? 0,
                    );
                }

                foreach ($this->readyCallbacks as $callback) {
                    $callback($this);
                }

                $this->readyCallbacks = [];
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
        }
    }

    private function processRequestStreamData(int $streamId, string $data, bool $fin): void
    {
        $parser = $this->streamParsers[$streamId] ?? new Http3FrameParser();
        $this->streamParsers[$streamId] = $parser;

        foreach ($parser->push($data) as $frame) {
            if ($frame->type === Http3FrameType::HEADERS) {
                $headers = $this->decodeHeaderSection($streamId, $frame->payload);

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
            if (isset($this->requests[$streamId])) {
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

            foreach ([':method', ':path', ':authority', ':scheme'] as $required) {
                if (!isset($pseudo[$required])) {
                    throw new Http3Exception('Missing HTTP/3 pseudo-header: ' . $required);
                }
            }

            $request = new Http3Request(
                $streamId,
                $pseudo[':method'],
                $pseudo[':path'],
                $pseudo[':authority'],
                $pseudo[':scheme'],
                $pseudo[':protocol'] ?? null,
                $regular,
            );
            $this->requests[$streamId] = $request;

            foreach ($this->requestCallbacks as $callback) {
                $callback($request);
            }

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
            throw new Http3Exception('HTTP/3 response has no valid :status');
        }

        $response = new Http3Response($streamId, $status, $regular);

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

        $buffer = ($this->capsuleBuffers[$streamId] ?? '') . $data;
        $offset = 0;

        while (($capsule = CapsuleCodec::decodeFrom($buffer, $offset)) !== null) {
            $session->handleCapsule($capsule);

            if ($session->isClosed()) {
                $this->capsuleBuffers[$streamId] = '';

                return;
            }
        }

        $this->capsuleBuffers[$streamId] = \substr($buffer, $offset);
    }

    private function handleDatagram(string $payload): void
    {
        $offset = 0;

        try {
            $quarterStreamId = VarInt::decode($payload, $offset);
        } catch (QuicException) {
            return;
        }

        $sessionId = $quarterStreamId * 4;
        $applicationPayload = \substr($payload, $offset);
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
    private function decodeHeaderSection(int $streamId, string $payload): ?array
    {
        $decoder = $this->qpackDecoder();

        try {
            $headers = $decoder->decode($payload, $streamId);
        } catch (QPackBlockedException) {
            $this->blockedHeaderBlocks[$streamId] = $payload;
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

            if (!isset($this->blockedHeaderBlocks[$streamId])) {
                continue;
            }

            unset($this->blockedHeaderBlocks[$streamId]);
            $this->handleHeadersFrame($streamId, $entry['headers']);
        }

        $this->flushQpackDecoderInstructions();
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
