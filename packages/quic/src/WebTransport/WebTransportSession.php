<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport;

use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleDecoder;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3ErrorCode;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Setting;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

final class WebTransportSession
{
    public const string BLOCKED_DATA = 'data';
    public const string BLOCKED_STREAMS_BIDI = 'streams_bidi';
    public const string BLOCKED_STREAMS_UNI = 'streams_uni';

    private const int MAX_PENDING_DATAGRAMS = 1024;
    private const int MAX_PENDING_DATAGRAM_BYTES = 1_048_576;
    private const int MAX_PENDING_STREAMS = 256;
    private const int MAX_PENDING_RESETS = 1024;
    private const int MAX_PENDING_BLOCKED_EVENTS = 1024;
    private const int MAX_CLOSE_REASON_BYTES = 1024;

    private bool $established = false;

    private bool $closed = false;

    private bool $draining = false;

    private bool $closedByPeer = false;

    private ?int $closeErrorCode = null;

    private string $closeReason = '';

    private ?int $drainErrorCode = null;

    private string $drainReason = '';

    /** @var array<int, WebTransportStream> */
    private array $streams = [];

    /** @var list<callable(WebTransportStream): void> */
    private array $streamCallbacks = [];

    /** @var list<callable(string): void> */
    private array $datagramCallbacks = [];

    /** @var list<string> */
    private array $pendingDatagrams = [];

    private int $pendingDatagramBytes = 0;

    /** @var list<callable(WebTransportSession): void> */
    private array $establishedCallbacks = [];

    /** @var list<callable(WebTransportSession): void> */
    private array $closedCallbacks = [];

    /** @var list<callable(WebTransportSession): void> */
    private array $drainCallbacks = [];

    /** @var list<callable(string, int): void> */
    private array $blockedCallbacks = [];

    /** @var list<array{0: string, 1: int}> */
    private array $pendingBlockedEvents = [];

    /** @var list<WebTransportStream> */
    private array $pendingIncomingStreams = [];

    /** @var array<int, array{0: ?int, 1: int}> Stream ID => [application error code, reliable size]. */
    private array $pendingResets = [];

    private int $sendMaxData;

    private int $sendMaxStreamsBidi;

    private int $sendMaxStreamsUni;

    private int $recvMaxData;

    private int $recvMaxStreamsBidi;

    private int $recvMaxStreamsUni;

    private int $sendDataSent = 0;

    private int $recvDataReceived = 0;

    private int $bidiStreamsOpened = 0;

    private int $uniStreamsOpened = 0;

    private int $recvBidiStreamsOpened = 0;

    private int $recvUniStreamsOpened = 0;

    private ?int $blockedDataLimit = null;

    private ?int $blockedStreamsBidiLimit = null;

    private ?int $blockedStreamsUniLimit = null;

    private ?int $sentDataBlocked = null;

    private ?int $sentStreamsBlockedBidi = null;

    private ?int $sentStreamsBlockedUni = null;

    private ?CapsuleDecoder $capsuleDecoder = null;

    private ?string $bidiStreamHeader = null;

    private ?string $uniStreamHeader = null;

    public function __construct(
        private readonly Http3Connection $http3,
        public readonly int $sessionId,
        public readonly bool $isServer,
    ) {
        $peer = $http3->peerSettings();
        $local = $http3->localSettings();
        $this->sendMaxData = $peer[Http3Setting::WT_INITIAL_MAX_DATA] ?? 0;
        $this->sendMaxStreamsBidi = $peer[Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI] ?? 0;
        $this->sendMaxStreamsUni = $peer[Http3Setting::WT_INITIAL_MAX_STREAMS_UNI] ?? 0;
        $this->recvMaxData = $local[Http3Setting::WT_INITIAL_MAX_DATA] ?? 0;
        $this->recvMaxStreamsBidi = $local[Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI] ?? 0;
        $this->recvMaxStreamsUni = $local[Http3Setting::WT_INITIAL_MAX_STREAMS_UNI] ?? 0;
    }

    public function isEstablished(): bool
    {
        return $this->established;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function isDraining(): bool
    {
        return $this->draining;
    }

    public function isClosedByPeer(): bool
    {
        return $this->closedByPeer;
    }

    public function closeErrorCode(): ?int
    {
        return $this->closeErrorCode;
    }

    public function closeReason(): string
    {
        return $this->closeReason;
    }

    public function drainErrorCode(): ?int
    {
        return $this->drainErrorCode;
    }

    public function drainReason(): string
    {
        return $this->drainReason;
    }

    public function blockedDataLimit(): ?int
    {
        return $this->blockedDataLimit;
    }

    public function blockedStreamsBidiLimit(): ?int
    {
        return $this->blockedStreamsBidiLimit;
    }

    public function blockedStreamsUniLimit(): ?int
    {
        return $this->blockedStreamsUniLimit;
    }

    public function blockedStreamsLimit(bool $bidirectional): ?int
    {
        return $bidirectional ? $this->blockedStreamsBidiLimit : $this->blockedStreamsUniLimit;
    }

    public function sendMaxData(): int
    {
        return $this->sendMaxData;
    }

    public function sendMaxStreams(bool $bidirectional): int
    {
        return $bidirectional ? $this->sendMaxStreamsBidi : $this->sendMaxStreamsUni;
    }

    public function receiveMaxData(): int
    {
        return $this->recvMaxData;
    }

    public function receiveMaxStreams(bool $bidirectional): int
    {
        return $bidirectional ? $this->recvMaxStreamsBidi : $this->recvMaxStreamsUni;
    }

    public function bufferedCapsuleBytes(): int
    {
        return $this->capsuleDecoder?->bufferedBytes() ?? 0;
    }

    public function hasIncompleteCapsule(): bool
    {
        return $this->bufferedCapsuleBytes() > 0;
    }

    /**
     * @param callable(WebTransportSession): void $callback
     */
    public function onEstablished(callable $callback): self
    {
        if ($this->established && !$this->closed) {
            $callback($this);

            return $this;
        }

        $this->establishedCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(WebTransportSession): void $callback
     */
    public function onClosed(callable $callback): self
    {
        if ($this->closed) {
            $callback($this);

            return $this;
        }

        $this->closedCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(WebTransportSession): void $callback
     */
    public function onDraining(callable $callback): self
    {
        if ($this->draining) {
            $callback($this);

            return $this;
        }

        $this->drainCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(string, int): void $callback Receives blocked kind and limit.
     */
    public function onBlocked(callable $callback): self
    {
        $this->blockedCallbacks[] = $callback;

        if ($this->pendingBlockedEvents !== []) {
            $events = $this->pendingBlockedEvents;
            $this->pendingBlockedEvents = [];

            foreach ($events as [$kind, $limit]) {
                $callback($kind, $limit);
            }
        }

        return $this;
    }

    /**
     * @param callable(WebTransportStream): void $callback
     */
    public function onStream(callable $callback): self
    {
        $this->streamCallbacks[] = $callback;

        if ($this->pendingIncomingStreams !== []) {
            $streams = $this->pendingIncomingStreams;
            $this->pendingIncomingStreams = [];

            foreach ($streams as $stream) {
                $callback($stream);
            }
        }

        return $this;
    }

    /**
     * @param callable(string): void $callback
     */
    public function onDatagram(callable $callback): self
    {
        $this->datagramCallbacks[] = $callback;

        if ($this->pendingDatagrams !== []) {
            $datagrams = $this->pendingDatagrams;
            $this->pendingDatagrams = [];
            $this->pendingDatagramBytes = 0;

            foreach ($datagrams as $datagram) {
                $callback($datagram);
            }
        }

        return $this;
    }

    public function markEstablished(): void
    {
        if ($this->established || $this->closed) {
            return;
        }

        $this->established = true;

        foreach ($this->establishedCallbacks as $callback) {
            $callback($this);
        }

        $this->establishedCallbacks = [];
    }

    public function markRejected(): void
    {
        if ($this->closed) {
            return;
        }

        $this->finishClose(null, '', false, false);
    }

    public function markRemoteClosed(?int $errorCode = null, string $reason = '', bool $sendFinish = false): void
    {
        if ($this->closed) {
            return;
        }

        if ($sendFinish) {
            try {
                $this->http3->finishStream($this->sessionId);
            } catch (QuicException|Http3Exception $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }
        }

        $this->finishClose($errorCode, $reason, true);
    }

    public function markRemoteDraining(?int $errorCode = null, string $reason = ''): void
    {
        $this->markDraining($errorCode, $reason);
    }

    public function drain(int $errorCode = 0, string $reason = ''): void
    {
        if ($this->closed || $this->draining) {
            return;
        }

        $this->assertErrorCode($errorCode);

        try {
            $this->http3->sendWebTransportCapsule($this->sessionId, WebTransportCapsule::DRAIN_SESSION, '');
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }

        $this->markDraining(null, '');
    }

    public function openBidirectionalStream(): WebTransportStream
    {
        $this->assertOpen();

        if ($this->bidiStreamsOpened >= $this->sendMaxStreamsBidi) {
            $this->sendStreamsBlocked(true);

            throw new Http3Exception('WebTransport bidirectional stream limit exceeded');
        }

        $header = $this->bidiStreamHeader ??= VarInt::encode(0x41) . VarInt::encode($this->sessionId);
        $streamId = $this->http3->openBidirectionalStream();
        $this->bidiStreamsOpened++;
        $this->http3->registerWebTransportStream($this->sessionId, $streamId);
        $stream = new WebTransportStream(
            $this->http3,
            $streamId,
            $this->sessionId,
            true,
            true,
            $this,
            \strlen($header),
            $header,
        );
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    public function openUnidirectionalStream(): WebTransportStream
    {
        $this->assertOpen();

        if ($this->uniStreamsOpened >= $this->sendMaxStreamsUni) {
            $this->sendStreamsBlocked(false);

            throw new Http3Exception('WebTransport unidirectional stream limit exceeded');
        }

        $header = $this->uniStreamHeader ??= VarInt::encode(0x54) . VarInt::encode($this->sessionId);
        $streamId = $this->http3->openUnidirectionalStream();
        $this->uniStreamsOpened++;
        $this->http3->registerWebTransportStream($this->sessionId, $streamId);
        $stream = new WebTransportStream(
            $this->http3,
            $streamId,
            $this->sessionId,
            false,
            true,
            $this,
            \strlen($header),
            $header,
        );
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    public function sendDatagram(string $payload): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        $this->http3->sendWebTransportDatagram($this->sessionId, $payload);
    }

    public function sendDataBlocked(?int $limit = null): void
    {
        if ($this->closed) {
            return;
        }

        $limit ??= $this->sendMaxData;

        if ($this->sentDataBlocked === $limit) {
            return;
        }

        $this->sentDataBlocked = $limit;

        try {
            $this->http3->sendWebTransportCapsule(
                $this->sessionId,
                WebTransportCapsule::DATA_BLOCKED,
                VarInt::encode($limit),
            );
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }
    }

    public function sendStreamsBlocked(bool $bidirectional, ?int $limit = null): void
    {
        if ($this->closed) {
            return;
        }

        $limit ??= $bidirectional ? $this->sendMaxStreamsBidi : $this->sendMaxStreamsUni;

        if ($bidirectional) {
            if ($this->sentStreamsBlockedBidi === $limit) {
                return;
            }

            $this->sentStreamsBlockedBidi = $limit;
            $type = WebTransportCapsule::STREAMS_BLOCKED_BIDI;
        } else {
            if ($this->sentStreamsBlockedUni === $limit) {
                return;
            }

            $this->sentStreamsBlockedUni = $limit;
            $type = WebTransportCapsule::STREAMS_BLOCKED_UNI;
        }

        try {
            $this->http3->sendWebTransportCapsule($this->sessionId, $type, VarInt::encode($limit));
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }
    }

    public function acceptRemoteStream(
        int $streamId,
        bool $bidirectional,
        string $data,
        bool $fin,
        ?int $headerLength = null,
    ): void {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed', 0, null, WebTransportCapsule::WT_SESSION_GONE, $streamId);
        }

        if ($headerLength === null) {
            $header = $bidirectional
                ? ($this->bidiStreamHeader ??= VarInt::encode(0x41) . VarInt::encode($this->sessionId))
                : ($this->uniStreamHeader ??= VarInt::encode(0x54) . VarInt::encode($this->sessionId));
            $headerLength = \strlen($header);
        }

        if ($bidirectional) {
            if ($this->recvBidiStreamsOpened >= $this->recvMaxStreamsBidi) {
                $this->protocolError(WebTransportCapsule::WT_FLOW_CONTROL_ERROR, 'WebTransport bidirectional receive stream limit exceeded');
            }

            $this->recvBidiStreamsOpened++;
        } else {
            if ($this->recvUniStreamsOpened >= $this->recvMaxStreamsUni) {
                $this->protocolError(WebTransportCapsule::WT_FLOW_CONTROL_ERROR, 'WebTransport unidirectional receive stream limit exceeded');
            }

            $this->recvUniStreamsOpened++;
        }

        if ($this->streamCallbacks === [] && \count($this->pendingIncomingStreams) >= self::MAX_PENDING_STREAMS) {
            $this->rejectBufferedStream($streamId);

            return;
        }

        $this->enforceReceiveData(\strlen($data));

        $stream = new WebTransportStream(
            $this->http3,
            $streamId,
            $this->sessionId,
            true,
            $bidirectional,
            $this,
            $headerLength,
        );
        $this->streams[$streamId] = $stream;
        $this->http3->registerWebTransportStream($this->sessionId, $streamId);

        if (isset($this->pendingResets[$streamId])) {
            [$errorCode, $reliableSize] = $this->pendingResets[$streamId];
            unset($this->pendingResets[$streamId]);
            $stream->markReset($errorCode, $reliableSize);
        }

        if ($this->streamCallbacks === []) {
            $this->pendingIncomingStreams[] = $stream;
        } else {
            foreach ($this->streamCallbacks as $callback) {
                $callback($stream);
            }
        }

        $stream->receive($data, $fin);
    }

    public function receiveStreamData(int $streamId, string $data, bool $fin): void
    {
        if ($this->closed) {
            if ($data !== '') {
                throw new Http3Exception('Data received for closed WebTransport session', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
            }

            return;
        }

        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            throw new Http3Exception('Unknown WebTransport stream: ' . $streamId, 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $streamId);
        }

        $this->enforceReceiveData(\strlen($data));
        $stream->receive($data, $fin);
    }

    public function handleStreamReset(int $streamId, int $errorCode, int $reliableSize = 0): void
    {
        $mapped = WebTransportCapsule::httpToApplicationCode($errorCode);
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            if (\count($this->pendingResets) >= self::MAX_PENDING_RESETS && !isset($this->pendingResets[$streamId])) {
                $oldest = \array_key_first($this->pendingResets);
                unset($this->pendingResets[$oldest]);
            }

            $this->pendingResets[$streamId] = [$mapped, $reliableSize];

            return;
        }

        $stream->markReset($mapped, $reliableSize);
    }

    public function pollStreamResets(): void
    {
        $this->http3->pollStreamCancellations();
    }

    public function deliverDatagram(string $payload): void
    {
        if ($this->closed) {
            return;
        }

        if (!$this->established || $this->datagramCallbacks === []) {
            $this->bufferDatagram($payload);

            return;
        }

        foreach ($this->datagramCallbacks as $callback) {
            $callback($payload);
        }
    }

    public function grantMaxData(int $maxData): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if ($maxData < 0 || $maxData > VarInt::MAX) {
            throw new Http3Exception('WebTransport maximum data must be a non-negative varint');
        }

        if ($maxData <= $this->recvMaxData) {
            throw new Http3Exception('WebTransport maximum data must strictly increase');
        }

        $this->http3->sendWebTransportCapsule(
            $this->sessionId,
            WebTransportCapsule::MAX_DATA,
            VarInt::encode($maxData),
        );
        $this->recvMaxData = $maxData;
    }

    public function grantMaxStreams(bool $bidirectional, int $maxStreams): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if ($maxStreams < 0 || $maxStreams > WebTransportCapsule::MAX_STREAM_COUNT) {
            throw new Http3Exception('WebTransport maximum streams must be in range 0..2^60');
        }

        $current = $bidirectional ? $this->recvMaxStreamsBidi : $this->recvMaxStreamsUni;

        if ($maxStreams <= $current) {
            throw new Http3Exception('WebTransport maximum streams must strictly increase');
        }

        $this->http3->sendWebTransportCapsule(
            $this->sessionId,
            $bidirectional ? WebTransportCapsule::MAX_STREAMS_BIDI : WebTransportCapsule::MAX_STREAMS_UNI,
            VarInt::encode($maxStreams),
        );

        if ($bidirectional) {
            $this->recvMaxStreamsBidi = $maxStreams;
        } else {
            $this->recvMaxStreamsUni = $maxStreams;
        }
    }

    public function handleCapsule(Capsule $capsule): void
    {
        if ($this->closed) {
            if ($capsule->type === WebTransportCapsule::CLOSE_SESSION || $capsule->type === WebTransportCapsule::DRAIN_SESSION) {
                return;
            }

            return;
        }

        $value = $capsule->value;
        $offset = 0;

        try {
            switch ($capsule->type) {
                case WebTransportCapsule::MAX_DATA:
                    $max = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);

                    if ($max <= $this->sendMaxData) {
                        $this->protocolError(WebTransportCapsule::WT_FLOW_CONTROL_ERROR, 'WT_MAX_DATA must strictly increase');
                    }

                    $this->sendMaxData = $max;
                    $this->sentDataBlocked = null;
                    break;
                case WebTransportCapsule::MAX_STREAMS_BIDI:
                    $max = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);

                    if ($max > WebTransportCapsule::MAX_STREAM_COUNT || $max <= $this->sendMaxStreamsBidi) {
                        $this->protocolError(WebTransportCapsule::WT_FLOW_CONTROL_ERROR, 'WT_MAX_STREAMS value is invalid');
                    }

                    $this->sendMaxStreamsBidi = $max;
                    $this->sentStreamsBlockedBidi = null;
                    break;
                case WebTransportCapsule::MAX_STREAMS_UNI:
                    $max = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);

                    if ($max > WebTransportCapsule::MAX_STREAM_COUNT || $max <= $this->sendMaxStreamsUni) {
                        $this->protocolError(WebTransportCapsule::WT_FLOW_CONTROL_ERROR, 'WT_MAX_STREAMS value is invalid');
                    }

                    $this->sendMaxStreamsUni = $max;
                    $this->sentStreamsBlockedUni = null;
                    break;
                case WebTransportCapsule::DATA_BLOCKED:
                    $limit = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);
                    $this->blockedDataLimit = $limit;
                    $this->emitBlocked(self::BLOCKED_DATA, $limit);
                    break;
                case WebTransportCapsule::STREAMS_BLOCKED_BIDI:
                    $limit = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);

                    if ($limit > WebTransportCapsule::MAX_STREAM_COUNT) {
                        $this->protocolError(WebTransportCapsule::WT_FLOW_CONTROL_ERROR, 'WT_STREAMS_BLOCKED exceeds 2^60');
                    }

                    $this->blockedStreamsBidiLimit = $limit;
                    $this->emitBlocked(self::BLOCKED_STREAMS_BIDI, $limit);
                    break;
                case WebTransportCapsule::STREAMS_BLOCKED_UNI:
                    $limit = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);

                    if ($limit > WebTransportCapsule::MAX_STREAM_COUNT) {
                        $this->protocolError(WebTransportCapsule::WT_FLOW_CONTROL_ERROR, 'WT_STREAMS_BLOCKED exceeds 2^60');
                    }

                    $this->blockedStreamsUniLimit = $limit;
                    $this->emitBlocked(self::BLOCKED_STREAMS_UNI, $limit);
                    break;
                case WebTransportCapsule::MAX_STREAM_DATA:
                case WebTransportCapsule::STREAM_DATA_BLOCKED:
                    $this->protocolError(WebTransportCapsule::WT_FLOW_CONTROL_ERROR, 'Per-stream WebTransport flow control capsules are prohibited in HTTP/3');
                    break;
                case WebTransportCapsule::CLOSE_SESSION:
                    [$errorCode, $reason] = $this->parseClosePayload($value);
                    $this->markRemoteClosed($errorCode, $reason, true);
                    break;
                case WebTransportCapsule::DRAIN_SESSION:
                    if ($value !== '') {
                        $this->protocolError(Http3ErrorCode::H3_MESSAGE_ERROR, 'WT_DRAIN_SESSION must have an empty payload');
                    }

                    $this->markRemoteDraining(null, '');
                    break;
                default:
                    break;
            }
        } catch (QuicException) {
            $this->protocolError(Http3ErrorCode::H3_MESSAGE_ERROR, 'Malformed WebTransport capsule');
        }
    }

    /**
     * Decodes a chunk of coalesced/partial session-stream capsules.
     */
    public function receiveCapsuleData(string $data): void
    {
        if ($this->closed) {
            if ($data !== '') {
                throw new Http3Exception('Data received after WebTransport session close', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $this->sessionId);
            }

            return;
        }

        if ($data === '') {
            return;
        }

        $decoder = $this->capsuleDecoder ??= new CapsuleDecoder();

        try {
            foreach ($decoder->push($data) as $capsule) {
                $this->handleCapsule($capsule);

                if ($this->closed) {
                    $decoder->reset();

                    return;
                }
            }
        } catch (Http3Exception $exception) {
            $decoder->reset();

            throw $exception;
        }
    }

    public function beforeSendData(int $length): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if ($this->sendDataSent + $length > $this->sendMaxData) {
            $this->sendDataBlocked();

            throw new Http3Exception('WebTransport session data limit exceeded');
        }

        $this->sendDataSent += $length;
    }

    public function resetStream(int $streamId, int $errorCode, int $reliableSize): void
    {
        $this->assertErrorCode($errorCode);
        $this->http3->resetWebTransportStream($this->sessionId, $streamId, $errorCode, $reliableSize);
    }

    public function close(int $errorCode = 0, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }

        $this->assertErrorCode($errorCode);
        $reasonBytes = $this->truncateReason($reason);
        $capsulePayload = \pack('N', $errorCode) . $reasonBytes;

        try {
            $this->http3->sendWebTransportCapsule(
                $this->sessionId,
                WebTransportCapsule::CLOSE_SESSION,
                $capsulePayload,
                true,
            );
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }

        $this->finishClose($errorCode, $reasonBytes, false);
    }

    private function protocolError(int $errorCode, string $message): void
    {
        $this->http3->failWebTransportSession($this->sessionId, $errorCode);
        $this->finishClose($errorCode, $message, true);

        throw new Http3Exception($message, 0, null, $errorCode, $this->sessionId);
    }

    private function enforceReceiveData(int $length): void
    {
        if ($length === 0) {
            return;
        }

        if ($this->recvDataReceived + $length > $this->recvMaxData) {
            $this->protocolError(WebTransportCapsule::WT_FLOW_CONTROL_ERROR, 'WebTransport session receive data limit exceeded');
        }

        $this->recvDataReceived += $length;
    }

    private function bufferDatagram(string $payload): void
    {
        if ($this->closed) {
            return;
        }

        $length = \strlen($payload);

        if (\count($this->pendingDatagrams) >= self::MAX_PENDING_DATAGRAMS
            || $this->pendingDatagramBytes + $length > self::MAX_PENDING_DATAGRAM_BYTES
        ) {
            return;
        }

        $this->pendingDatagrams[] = $payload;
        $this->pendingDatagramBytes += $length;
    }

    private function rejectBufferedStream(int $streamId): void
    {
        try {
            $this->http3->quic()->stopSending($streamId, WebTransportCapsule::WT_BUFFERED_STREAM_REJECTED);
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }

        try {
            $this->http3->quic()->resetStream($streamId, WebTransportCapsule::WT_BUFFERED_STREAM_REJECTED);
        } catch (QuicException $error) {
            \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
        }
    }

    private function abortSessionStreams(): void
    {
        foreach ($this->streams as $stream) {
            $streamId = $stream->streamId;

            if ($stream->canWrite()) {
                try {
                    if (!$this->http3->quic()->isStreamReset($streamId)) {
                        $this->http3->quic()->resetStreamAt($streamId, WebTransportCapsule::WT_SESSION_GONE, $stream->reliableSize());
                    }
                } catch (QuicException $error) {
                    \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
                }
            }

            try {
                $this->http3->quic()->stopSending($streamId, WebTransportCapsule::WT_SESSION_GONE);
            } catch (QuicException $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }

            $stream->markReset(WebTransportCapsule::httpToApplicationCode(WebTransportCapsule::WT_SESSION_GONE));
        }
    }

    private function emitBlocked(string $kind, int $limit): void
    {
        if ($this->blockedCallbacks === []) {
            if (\count($this->pendingBlockedEvents) < self::MAX_PENDING_BLOCKED_EVENTS) {
                $this->pendingBlockedEvents[] = [$kind, $limit];
            }

            return;
        }

        foreach ($this->blockedCallbacks as $callback) {
            $callback($kind, $limit);
        }
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function parseClosePayload(string $value): array
    {
        if (\strlen($value) < 4) {
            $this->protocolError(Http3ErrorCode::H3_MESSAGE_ERROR, 'Malformed WebTransport close payload');
        }

        $unpacked = \unpack('Ncode', \substr($value, 0, 4));

        if ($unpacked === false) {
            $this->protocolError(Http3ErrorCode::H3_MESSAGE_ERROR, 'Malformed WebTransport close payload');
            throw new Http3Exception('Malformed WebTransport close payload', 0, null, Http3ErrorCode::H3_MESSAGE_ERROR, $this->sessionId);
        }

        $reason = \substr($value, 4);

        if (\strlen($reason) > self::MAX_CLOSE_REASON_BYTES) {
            $this->protocolError(Http3ErrorCode::H3_MESSAGE_ERROR, 'WebTransport close reason exceeds 1024 bytes');
        }

        if ($reason !== '' && \preg_match('//u', $reason) !== 1) {
            $this->protocolError(Http3ErrorCode::H3_MESSAGE_ERROR, 'WebTransport close reason is not valid UTF-8');
        }

        return [(int) $unpacked['code'], $reason];
    }

    private function truncateReason(string $reason): string
    {
        if (\strlen($reason) <= self::MAX_CLOSE_REASON_BYTES) {
            return \preg_match('//u', $reason) === 1 ? $reason : '';
        }

        $cut = \substr($reason, 0, self::MAX_CLOSE_REASON_BYTES);

        while ($cut !== '' && \preg_match('//u', $cut) !== 1) {
            $cut = \substr($cut, 0, -1);
        }

        return $cut;
    }

    private function markDraining(?int $errorCode, string $reason): void
    {
        if ($this->closed) {
            return;
        }

        $wasDraining = $this->draining;
        $this->draining = true;
        $this->drainErrorCode = $errorCode;
        $this->drainReason = $reason;

        if ($wasDraining) {
            return;
        }

        foreach ($this->drainCallbacks as $callback) {
            $callback($this);
        }

        $this->drainCallbacks = [];
    }

    private function finishClose(?int $errorCode, string $reason, bool $byPeer, bool $abortStreams = true): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->closedByPeer = $byPeer;
        $this->closeErrorCode = $errorCode;
        $this->closeReason = $reason;

        if ($abortStreams) {
            $this->abortSessionStreams();
        }

        $this->http3->unregisterWebTransportSession($this->sessionId);
        $this->streams = [];
        $this->pendingDatagrams = [];
        $this->pendingDatagramBytes = 0;
        $this->pendingIncomingStreams = [];
        $this->pendingBlockedEvents = [];
        $this->pendingResets = [];

        foreach ($this->closedCallbacks as $callback) {
            $callback($this);
        }

        $this->closedCallbacks = [];
    }

    private function assertCapsuleEnd(int $offset, string $value): void
    {
        if ($offset !== \strlen($value)) {
            $this->protocolError(Http3ErrorCode::H3_MESSAGE_ERROR, 'Trailing bytes in WebTransport capsule');
        }
    }

    private function assertErrorCode(int $errorCode): void
    {
        if ($errorCode < 0 || $errorCode > WebTransportCapsule::MAX_APPLICATION_ERROR) {
            throw new Http3Exception('WebTransport error code must be an unsigned 32-bit integer');
        }
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if ($this->draining) {
            throw new Http3Exception('WebTransport session is draining');
        }
    }
}
