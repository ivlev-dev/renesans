<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use InvalidArgumentException;
use Renesans\Http2\Connection\ConnectionCore;
use Renesans\Http2\Connection\ConnectionError;
use Renesans\Http2\Connection\FlowControl;
use Renesans\Http2\Connection\FlowControlConfig;
use Renesans\Http2\Connection\FrameValidator;
use Renesans\Http2\Connection\HeaderValidator as SharedHeaderValidator;
use Renesans\Http2\Connection\PriorityStore;
use Renesans\Http2\Connection\Role;
use Renesans\Http2\Connection\SettingsState;
use Renesans\Http2\Connection\StreamRegistry;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Exception\HeaderListLimitException;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameParser;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\RstStream;
use Renesans\Http2\Settings;
use Renesans\Http2\WindowUpdate;
use Renesans\Quic\Http3\Http3Priority;

/**
 * Incremental HTTP/2 wire connection built on the shared renesans/http2
 * connection layer (SETTINGS state, stream registry, flow control, header
 * block assembly and frame validation).
 */
final class Http2Connection
{
    private const int DEFAULT_WINDOW = 65535;

    private const int UNLIMITED_CONCURRENT_STREAMS = 0xFFFFFFFF;

    private readonly ConnectionCore $core;

    private readonly SettingsState $settingsState;

    private readonly FlowControl $flow;

    private readonly StreamRegistry $streams;

    private readonly PriorityStore $priorities;

    private FrameParser $parser;

    private readonly HpackEncoder $encoder;

    private readonly HpackDecoder $decoder;

    private int $localParserMaxFrameSize;

    private int $localDecoderTableSize;

    /** @var array<int, Http3Priority> */
    private array $priorityUpdates = [];

    private string $outbound = '';

    private string $prefaceBuffer = '';

    private bool $prefaceReceived = false;

    private bool $firstPeerFrameChecked = false;

    private bool $settingsAcked = false;

    private bool $peerSettingsReceived = false;

    private bool $closed = false;

    private bool $closing = false;

    private bool $failed = false;

    private bool $closeTransportWhenFlushed = false;

    private bool $goAwaySent = false;

    /** @var array{lastStreamId: int, errorCode: int, debugData: string}|null */
    private ?array $receivedGoAway = null;

    private ?ErrorCode $failureCode = null;

    private string $failureMessage = '';

    /** @var array<string, int> */
    private array $stats = [];

    /** @var (callable(int, list<array{0: string, 1: string}>, bool, bool): void)|null */
    private $headersListener = null;

    /** @var (callable(int, string, bool): mixed)|null */
    private $dataListener = null;

    /** @var (callable(int, int): void)|null */
    private $resetListener = null;

    /** @var (callable(int, int, string): void)|null */
    private $goAwayListener = null;

    /** @var (callable(): void)|null */
    /** @var list<callable(): void> */
    private array $closeListeners = [];

    /** @var (callable(int): void)|null */
    private $streamClosedListener = null;

    /**
     * @param array<int, int> $extraSettings Raw SETTINGS entries (WebTransport,
     *                                        extended CONNECT, or other extensions)
     *                                        advertised in the initial SETTINGS frame.
     */
    public function __construct(
        private readonly ByteTransport $transport,
        private readonly bool $isServer,
        ?Settings $localSettings = null,
        private readonly int $maxHeaderBytes = 262144,
        private readonly int $maxHeaderCount = 512,
        private readonly int $maxContinuationFrames = 64,
        array $extraSettings = [],
    ) {
        $baseSettings = $localSettings ?? new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 128,
            initialWindowSize: self::DEFAULT_WINDOW,
            maxFrameSize: FrameCodec::DEFAULT_MAX_FRAME_SIZE,
            maxHeaderListSize: $this->maxHeaderBytes,
        );
        $role = $this->isServer ? Role::WebTransportServer : Role::WebTransportClient;
        $extensionValidator = static function (int $id, int $value): void {
            WebTransportHttp2Settings::validateValue($id, $value);
        };
        $effectiveLocal = SettingsState::effectiveLocalSettings($baseSettings, $extraSettings, $extensionValidator);
        $streamCreditThreshold = \max(1, \intdiv($effectiveLocal->initialWindowSize, 2));
        $connectionCreditThreshold = \intdiv(self::DEFAULT_WINDOW, 2);
        $this->core = new ConnectionCore(
            $role,
            $baseSettings,
            $extraSettings,
            $extensionValidator,
            new FlowControlConfig(
                localInitialWindowSize: $effectiveLocal->initialWindowSize,
                peerInitialWindowSize: self::DEFAULT_WINDOW,
                connectionSendWindow: self::DEFAULT_WINDOW,
                connectionReceiveWindow: self::DEFAULT_WINDOW,
                connectionCreditThreshold: $connectionCreditThreshold,
                connectionCreditLowWatermark: $connectionCreditThreshold,
                streamCreditThreshold: $streamCreditThreshold,
                streamCreditLowWatermark: $streamCreditThreshold,
            ),
            new Settings(maxConcurrentStreams: self::UNLIMITED_CONCURRENT_STREAMS),
            $this->maxContinuationFrames,
        );
        $this->settingsState = $this->core->settings;
        $this->flow = $this->core->flow;
        $this->streams = $this->core->streams;
        $this->priorities = $this->core->priorities;
        $this->parser = new FrameParser($effectiveLocal->maxFrameSize);
        $this->localParserMaxFrameSize = $effectiveLocal->maxFrameSize;
        $this->encoder = new HpackEncoder();
        $this->decoder = new HpackDecoder($effectiveLocal->headerTableSize);
        $this->localDecoderTableSize = $effectiveLocal->headerTableSize;

        $this->stats = [
            'frames_sent' => 0,
            'frames_received' => 0,
            'data_frames_sent' => 0,
            'data_frames_received' => 0,
            'header_frames_sent' => 0,
            'header_frames_received' => 0,
            'continuation_frames_sent' => 0,
            'continuation_frames_received' => 0,
            'settings_sent' => 0,
            'settings_ack_sent' => 0,
            'settings_received' => 0,
            'settings_ack_received' => 0,
            'window_updates_sent' => 0,
            'window_updates_received' => 0,
            'rst_streams_sent' => 0,
            'rst_streams_received' => 0,
            'go_away_sent' => 0,
            'go_away_received' => 0,
            'priority_frames_sent' => 0,
            'priority_frames_received' => 0,
            'bytes_sent' => 0,
            'bytes_received' => 0,
            'data_payload_bytes_sent' => 0,
            'data_payload_bytes_received' => 0,
        ];

        $this->start();
    }

    /**
     * @param callable(int, list<array{0: string, 1: string}>, bool, bool): void $listener
     */
    public function onHeaders(callable $listener): self
    {
        $this->headersListener = $listener;

        return $this;
    }

    /**
     * The listener may return false when it buffered the payload without
     * consuming it; flow-control credit is then withheld until release.
     *
     * @param callable(int, string, bool): mixed $listener
     */
    public function onData(callable $listener): self
    {
        $this->dataListener = $listener;

        return $this;
    }

    /**
     * @param callable(int, int): void $listener
     */
    public function onReset(callable $listener): self
    {
        $this->resetListener = $listener;

        return $this;
    }

    /**
     * @param callable(int, int, string): void $listener
     */
    public function onGoAway(callable $listener): self
    {
        $this->goAwayListener = $listener;

        return $this;
    }

    /**
     * @param callable(): void $listener
     */
    public function onClose(callable $listener): self
    {
        $this->closeListeners[] = $listener;

        return $this;
    }

    /**
     * Called when a stream leaves the active stream table (fully closed or
     * reset). Buffered application data is not discarded by the connection.
     *
     * @param callable(int): void $listener
     */
    public function onStreamClosed(callable $listener): self
    {
        $this->streamClosedListener = $listener;

        return $this;
    }

    public function isServer(): bool
    {
        return $this->isServer;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function isClosing(): bool
    {
        return $this->closing;
    }

    public function isFailed(): bool
    {
        return $this->failed;
    }

    public function failureCode(): ?ErrorCode
    {
        return $this->failureCode;
    }

    public function failureMessage(): string
    {
        return $this->failureMessage;
    }

    public function localSettings(): Settings
    {
        return $this->settingsState->local();
    }

    public function peerSettings(): Settings
    {
        return $this->settingsState->peer();
    }

    public function localSetting(int $id): int
    {
        return $this->settingsState->localSetting($id);
    }

    public function peerSetting(int $id): int
    {
        return $this->settingsState->peerSetting($id);
    }

    /**
     * Latest local extension SETTINGS values that the peer has acknowledged.
     *
     * @return array<int, int>
     */
    public function ackedLocalExtraSettings(): array
    {
        return $this->settingsState->ackedLocalExtraSettings();
    }

    public function ackedLocalSetting(int $id): int
    {
        return $this->settingsState->ackedLocalSetting($id);
    }

    /**
     * @return array<int, int>
     */
    public function localExtraSettings(): array
    {
        return $this->settingsState->localExtraSettings();
    }

    /**
     * @return array<int, int>
     */
    public function peerExtraSettings(): array
    {
        return $this->settingsState->peerExtraSettings();
    }

    public function flowControl(): FlowControl
    {
        return $this->flow;
    }

    /**
     * Sends a SETTINGS update containing only the supplied entries and keeps
     * an ACK-ordered snapshot of extension settings for initial session limits.
     *
     * @param array<int, int> $entries
     */
    public function updateLocalSettings(array $entries): void
    {
        if ($this->closed || $this->closing || $this->failed) {
            throw new Http2TransportException(ErrorCode::CANCEL, 'HTTP/2 connection is closed');
        }

        if ($entries === []) {
            throw new InvalidArgumentException('SETTINGS update must contain at least one entry');
        }

        $frame = $this->settingsState->updateLocal($entries);
        $this->queueFrame($frame);
        $this->stats['settings_sent']++;
        $this->applyLocalRuntimeSettings($this->settingsState->local());
        $this->flush();
    }

    public function ackedLocalSettings(): Settings
    {
        return $this->settingsState->ackedLocalSettings();
    }

    /**
     * @return array<int, Http3Priority>
     */
    public function priorityUpdates(): array
    {
        return $this->priorityUpdates;
    }

    private function applyLocalRuntimeSettings(Settings $local, bool $acked = false): void
    {
        if ($local->maxFrameSize > $this->localParserMaxFrameSize || ($acked && $local->maxFrameSize !== $this->localParserMaxFrameSize)) {
            $this->localParserMaxFrameSize = $local->maxFrameSize;
            $this->parser = new FrameParser($local->maxFrameSize);
        }

        if ($local->headerTableSize > $this->localDecoderTableSize || ($acked && $local->headerTableSize !== $this->localDecoderTableSize)) {
            $this->localDecoderTableSize = $local->headerTableSize;
            $this->decoder->setMaxTableSize($local->headerTableSize);
        }
    }

    public function endStream(int $streamId): void
    {
        $this->sendData($streamId, '', true);
    }

    public function isHandshakeComplete(): bool
    {
        return $this->peerSettingsReceived && $this->settingsAcked;
    }

    /**
     * @return array{lastStreamId: int, errorCode: int, debugData: string}|null
     */
    public function receivedGoAway(): ?array
    {
        return $this->receivedGoAway;
    }

    /**
     * @return array<string, int>
     */
    public function stats(): array
    {
        return $this->stats;
    }

    /**
     * @return array<int, array{dependency: int, weight: int}>
     */
    public function priorities(): array
    {
        return $this->priorities->all();
    }

    public function streamSendWindow(int $streamId): ?int
    {
        return $this->streams->get($streamId)?->sendWindow;
    }

    public function streamReceiveWindow(int $streamId): ?int
    {
        return $this->streams->get($streamId)?->receiveWindow;
    }

    public function hasStream(int $streamId): bool
    {
        $stream = $this->streams->get($streamId);

        return $stream !== null && !$stream->reset;
    }

    /**
     * Releases flow-control credit for data that was delivered to the
     * application and buffered there before being consumed.
     */
    public function releaseStreamCredit(int $streamId, int $bytes): void
    {
        if ($bytes <= 0 || $this->closed) {
            return;
        }

        $release = $this->flow->releaseStreamCredit($streamId, $bytes);

        if ($release <= 0) {
            return;
        }

        $this->addConnectionCredit($release);
        $stream = $this->streams->get($streamId);

        if ($stream instanceof Http2StreamState && !$stream->reset && !$stream->endStreamReceived) {
            $this->addStreamCredit($stream, $release);
        }

        $this->flush();
    }

    public function openStream(): int
    {
        if ($this->isServer) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'HTTP/2 servers cannot initiate streams');
        }

        if ($this->closed || $this->closing || $this->failed) {
            throw new Http2TransportException(ErrorCode::CANCEL, 'HTTP/2 connection is closed');
        }

        if ($this->receivedGoAway !== null) {
            throw new Http2TransportException(ErrorCode::REFUSED_STREAM, 'HTTP/2 connection received GOAWAY');
        }

        $next = $this->streams->peekNextLocalStreamId();

        if ($next === null) {
            throw new Http2TransportException(ErrorCode::REFUSED_STREAM, 'HTTP/2 stream identifiers exhausted');
        }

        if (
            $this->peerSettingsReceived
            && $this->streams->activeLocalCount() >= $this->settingsState->peer()->maxConcurrentStreams
        ) {
            throw new Http2TransportException(ErrorCode::REFUSED_STREAM, 'HTTP/2 peer stream concurrency limit reached');
        }

        $streamId = $this->streams->allocateLocalStreamId();

        if ($streamId === null) {
            throw new Http2TransportException(ErrorCode::REFUSED_STREAM, 'HTTP/2 stream identifiers exhausted');
        }

        $this->createStream($streamId, true);

        return $streamId;
    }

    /**
     * @param array<int, array<int, mixed>> $headers
     */
    public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void
    {
        $stream = $this->streams->get($streamId);

        if (!$stream instanceof Http2StreamState) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'HEADERS for unknown HTTP/2 stream');
        }

        if ($stream->reset || $stream->endStreamSent) {
            throw new Http2TransportException(ErrorCode::STREAM_CLOSED, 'HTTP/2 stream is closed for sending');
        }

        $normalized = [];

        foreach ($headers as $header) {
            if (!isset($header[0], $header[1]) || !\is_string($header[0]) || !\is_string($header[1])) {
                throw new InvalidArgumentException('Invalid HTTP/2 header pair');
            }

            $normalizedName = \strtolower($header[0]);

            if (!SharedHeaderValidator::isValidName($normalizedName)) {
                throw new InvalidArgumentException('Invalid HTTP/2 header name');
            }

            if (!SharedHeaderValidator::isValidValue($header[1])) {
                throw new InvalidArgumentException('Invalid HTTP/2 header value');
            }

            $normalized[] = [$normalizedName, $header[1]];
        }

        $block = $this->encoder->encode($normalized);
        $maxFrameSize = $this->settingsState->peer()->maxFrameSize;
        $blockLength = \strlen($block);
        $endStreamFlag = $endStream ? Flags::END_STREAM : 0;

        if ($blockLength <= $maxFrameSize) {
            $this->queueFrame(Frame::headers($streamId, $block, Flags::END_HEADERS | $endStreamFlag));
            $this->stats['header_frames_sent']++;
        } else {
            $this->queueFrame(Frame::headers($streamId, \substr($block, 0, $maxFrameSize), $endStreamFlag));
            $this->stats['header_frames_sent']++;
            $offset = $maxFrameSize;

            while ($offset < $blockLength) {
                $remaining = $blockLength - $offset;
                $fragment = \substr($block, $offset, \min($remaining, $maxFrameSize));
                $offset += \strlen($fragment);
                $flags = $offset >= $blockLength ? Flags::END_HEADERS : 0;
                $this->queueFrame(new Frame(
                    FrameType::CONTINUATION->value,
                    $flags,
                    $streamId,
                    $fragment,
                ));
                $this->stats['continuation_frames_sent']++;
            }
        }

        $stream->markHeadersSent();

        if ($endStream) {
            $stream->markLocalEnd();
            $stream->finQueued = false;
        }

        $this->flush();
        $this->maybeCleanupStream($streamId);
    }

    public function sendData(int $streamId, string $data, bool $endStream = false): void
    {
        $stream = $this->streams->get($streamId);

        if (!$stream instanceof Http2StreamState) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'DATA for unknown HTTP/2 stream');
        }

        if ($stream->reset || $stream->endStreamSent) {
            throw new Http2TransportException(ErrorCode::STREAM_CLOSED, 'HTTP/2 stream is closed for sending');
        }

        if (!$stream->headersSent) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'HEADERS must be sent before DATA');
        }

        if ($data !== '') {
            $stream->sendBuffer .= $data;
        }

        if ($endStream) {
            $stream->finQueued = true;
        }

        $this->flushData();
        $this->flush();
    }

    public function resetStream(int $streamId, int $errorCode): void
    {
        $stream = $this->streams->get($streamId);

        if (!$stream instanceof Http2StreamState) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'RST_STREAM for unknown HTTP/2 stream');
        }

        if ($stream->reset) {
            return;
        }

        $stream->markReset();
        $stream->sendBuffer = '';
        $stream->finQueued = false;
        $this->flow->discardStreamCredit($stream);
        $this->queueResetFrame($streamId, $errorCode);
        $this->notifyReset($streamId, $errorCode);
        $this->removeStream($streamId);
        $this->flush();
    }

    public function sendPriority(
        int $streamId,
        int $streamDependency,
        int $weight = 16,
        bool $exclusive = false,
    ): void {
        $payload = FrameValidator::encodePriorityPayload($streamId, $streamDependency, $weight, $exclusive);
        $this->queueFrame(new Frame(FrameType::PRIORITY->value, 0, $streamId, $payload));
        $this->stats['priority_frames_sent']++;
        $this->flush();
    }

    public function close(ErrorCode|int $errorCode = ErrorCode::NO_ERROR, string $debugData = ''): void
    {
        if ($this->closed || $this->closing) {
            return;
        }

        $code = $errorCode instanceof ErrorCode ? $errorCode : ErrorCode::tryFrom($errorCode);

        if ($code === null) {
            $code = ErrorCode::INTERNAL_ERROR;
        }

        if (!$this->goAwaySent) {
            $this->queueFrame(GoAway::encode($this->lastPeerStreamId(), $code, $debugData));
            $this->stats['go_away_sent']++;
            $this->goAwaySent = true;
        }

        $this->closing = true;
        $this->closeTransportWhenFlushed = true;
        $this->flush();

        if ($this->shouldFinalizeClose()) {
            $this->finalizeClose();
        }
    }

    public function pump(): bool
    {
        if ($this->closed) {
            return false;
        }

        $activity = false;

        for ($reads = 0; $reads < 8 && !$this->closed && !$this->closing; $reads++) {
            $chunk = $this->transport->read();

            if ($chunk === '') {
                break;
            }

            $activity = true;
            $this->stats['bytes_received'] += \strlen($chunk);
            $this->receiveBytes($chunk);
        }

        if (!$this->closed && !$this->closing && $this->transport->isEof()) {
            $activity = true;
            $this->handleTransportEof();
        }

        if (!$this->closed && $this->closing && ($this->transport->isEof() || $this->transport->isClosed())) {
            $this->finalizeClose();

            return true;
        }

        if (!$this->closed && $this->flush()) {
            $activity = true;
        }

        if (!$this->closed && $this->closeTransportWhenFlushed && $this->shouldFinalizeClose()) {
            $activity = true;
            $this->finalizeClose();
        }

        return $activity;
    }

    private function start(): void
    {
        if (!$this->isServer) {
            $this->outbound .= ConnectionPreface::BYTES;
            $this->stats['bytes_sent'] += \strlen(ConnectionPreface::BYTES);
        }

        $this->queueFrame($this->settingsState->initialLocalFrame());
        $this->stats['settings_sent']++;
        $this->flush();
    }

    private function flush(): bool
    {
        $activity = false;

        while ($this->outbound !== '' && !$this->transport->isEof() && !$this->transport->isClosed()) {
            $written = $this->transport->write($this->outbound);

            if ($written <= 0) {
                break;
            }

            $this->outbound = \substr($this->outbound, $written);
            $activity = true;
        }

        return $activity;
    }

    private function receiveBytes(string $data): void
    {
        if ($this->closed || $this->closing) {
            return;
        }

        if ($this->isServer && !$this->prefaceReceived) {
            $this->prefaceBuffer .= $data;

            if (\strlen($this->prefaceBuffer) < \strlen(ConnectionPreface::BYTES)) {
                return;
            }

            if (!\str_starts_with($this->prefaceBuffer, ConnectionPreface::BYTES)) {
                $this->failConnection(ErrorCode::PROTOCOL_ERROR, 'Invalid HTTP/2 connection preface');

                return;
            }

            $data = \substr($this->prefaceBuffer, \strlen(ConnectionPreface::BYTES));
            $this->prefaceBuffer = '';
            $this->prefaceReceived = true;

            if ($data === '') {
                return;
            }
        }

        try {
            $frames = $this->parser->push($data);

            foreach ($frames as $frame) {
                if ($this->closed || $this->closing) {
                    break;
                }

                $this->processFrame($frame);
            }

            if (!$this->closed && !$this->closing) {
                $this->flushData();
            }
        } catch (FrameSizeException $error) {
            $this->failConnection(ErrorCode::FRAME_SIZE_ERROR, $error->getMessage());
        } catch (CompressionException $error) {
            $this->failConnection(ErrorCode::COMPRESSION_ERROR, $error->getMessage());
        } catch (ProtocolException $error) {
            $this->failConnection(ErrorCode::PROTOCOL_ERROR, $error->getMessage());
        } catch (ConnectionError $error) {
            $this->failConnection($error->errorCode, $error->getMessage());
        } catch (Http2TransportException $error) {
            $this->failConnection($error->errorCode, $error->getMessage());
        }
    }

    private function processFrame(Frame $frame): void
    {
        $pendingHeadersStreamId = $this->core->headers->pendingStreamId();

        if ($pendingHeadersStreamId !== null) {
            if ($frame->type !== FrameType::CONTINUATION->value || $frame->streamId !== $pendingHeadersStreamId) {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Expected CONTINUATION frame');
            }

            $this->handleContinuation($frame->flags, $frame->payload);

            return;
        }

        if (!$this->firstPeerFrameChecked) {
            if ($frame->type !== FrameType::SETTINGS->value || ($frame->flags & Flags::ACK) !== 0) {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Peer preface must start with SETTINGS');
            }
        }

        $this->firstPeerFrameChecked = true;
        $this->stats['frames_received']++;

        if ($frame->type === 0x10) {
            $this->handlePriorityUpdateFrame($frame);

            return;
        }

        match ($frame->type) {
            FrameType::DATA->value => $this->handleData($frame->flags, $frame->streamId, $frame->payload),
            FrameType::HEADERS->value => $this->handleHeadersStart($frame->flags, $frame->streamId, $frame->payload),
            FrameType::PRIORITY->value => $this->handlePriority($frame->streamId, $frame->payload),
            FrameType::RST_STREAM->value => $this->handleRstStream($frame),
            FrameType::SETTINGS->value => $this->handleSettings($frame),
            FrameType::PUSH_PROMISE->value => throw new Http2TransportException(
                ErrorCode::PROTOCOL_ERROR,
                'HTTP/2 PUSH_PROMISE is not supported',
            ),
            FrameType::PING->value => $this->handlePing($frame),
            FrameType::GOAWAY->value => $this->handleGoAway($frame),
            FrameType::WINDOW_UPDATE->value => $this->handleWindowUpdate($frame),
            FrameType::CONTINUATION->value => throw new Http2TransportException(
                ErrorCode::PROTOCOL_ERROR,
                'Unexpected CONTINUATION frame',
            ),
            default => null,
        };
    }

    private function handleSettings(Frame $frame): void
    {
        try {
            $update = $this->settingsState->applyPeerFrame($frame);
        } catch (ConnectionError $error) {
            throw new Http2TransportException($error->errorCode, $error->getMessage());
        }

        if ($update->acknowledged) {
            $this->stats['settings_ack_received']++;
            $this->settingsAcked = true;

            if ($update->ackedLocal !== null) {
                $this->applyLocalRuntimeSettings($update->ackedLocal->settings, true);
            }

            return;
        }

        try {
            $this->flow->applyPeerInitialWindowSize($update->next->initialWindowSize, $this->streams->all());
        } catch (ConnectionError $error) {
            throw new Http2TransportException($error->errorCode, $error->getMessage());
        }

        if ($this->encoder->getMaxTableSize() !== $update->next->headerTableSize) {
            $this->encoder->setMaxTableSize($update->next->headerTableSize);
        }

        $this->stats['settings_received']++;
        $this->peerSettingsReceived = true;
        $this->queueFrame(Frame::settings('', true));
        $this->stats['settings_ack_sent']++;
        $this->flush();
    }

    private function handlePing(Frame $frame): void
    {
        try {
            $ping = FrameValidator::decodePing($frame);
        } catch (ConnectionError $error) {
            throw new Http2TransportException($error->errorCode, $error->getMessage());
        }

        if (!$ping['ack']) {
            $this->queueFrame(Frame::ping($ping['opaqueData'], true));
            $this->flush();
        }
    }

    private function handlePriorityUpdateFrame(Frame $frame): void
    {
        if ($frame->streamId !== 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'PRIORITY_UPDATE frame must use stream 0');
        }

        if (!$this->isServer) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Servers must not send PRIORITY_UPDATE frames');
        }

        $payload = $frame->payload;

        if (\strlen($payload) < 4) {
            throw new Http2TransportException(ErrorCode::FRAME_SIZE_ERROR, 'PRIORITY_UPDATE frame is too short');
        }

        $first = \ord($payload[0]);

        if (($first & 0x80) !== 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'PRIORITY_UPDATE reserved bit must be zero');
        }

        $streamId = (($first << 24) | (\ord($payload[1]) << 16) | (\ord($payload[2]) << 8) | \ord($payload[3])) & 0x7FFF_FFFF;

        if ($streamId === 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'PRIORITY_UPDATE stream ID must not be zero');
        }

        $priority = Http3Priority::parse(\substr($payload, 4));

        if (!isset($this->priorityUpdates[$streamId]) && \count($this->priorityUpdates) >= 1024) {
            $oldest = \array_key_first($this->priorityUpdates);
            unset($this->priorityUpdates[$oldest]);
        }

        $this->priorityUpdates[$streamId] = $priority;
        $this->stats['priority_frames_received']++;
    }

    private function handlePriority(int $streamId, string $payload): void
    {
        if ($streamId === 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'PRIORITY frame must not be on stream 0');
        }

        try {
            $priority = FrameValidator::decodePriorityPayload($payload, $streamId);
        } catch (ConnectionError $error) {
            $this->failStream($streamId, $error->errorCode);

            return;
        }

        $this->priorities->update($streamId, $priority['dependency'], $priority['weight']);
        $this->stats['priority_frames_received']++;
    }

    private function handleHeadersStart(int $flags, int $streamId, string $payload): void
    {
        if ($streamId === 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'HEADERS frame must not be on stream 0');
        }

        $block = null;
        $endStream = false;
        $completed = $this->core->headers->startFlat(
            $streamId,
            $flags,
            $payload,
            $this->maxHeaderBytes,
            $block,
            $endStream,
        );
        $priority = $this->core->headers->lastPriority();

        if ($priority !== null) {
            if ($priority['dependency'] === $streamId) {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Stream cannot depend on itself');
            }

            $this->priorities->update($streamId, $priority['dependency'], $priority['weight']);
        }

        $this->stats['header_frames_received']++;

        if ($completed) {
            $this->finishHeaders($streamId, $block ?? '', $endStream);
        }
    }

    private function handleContinuation(int $flags, string $payload): void
    {
        $pendingStreamId = $this->core->headers->pendingStreamId();

        if ($pendingStreamId === null) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Unexpected CONTINUATION frame');
        }

        $this->stats['continuation_frames_received']++;
        $block = $this->core->headers->appendFrame(
            new Frame(FrameType::CONTINUATION->value, $flags, $pendingStreamId, $payload),
            $this->maxHeaderBytes,
        );

        if ($block === null) {
            return;
        }

        $this->finishHeaders($block->streamId, $block->block, $block->endStream);
    }

    private function finishHeaders(int $streamId, string $block, bool $endStream): void
    {
        try {
            $decoded = $this->decoder->decode($block, $this->maxHeaderCount, $this->maxHeaderBytes);
        } catch (HeaderListLimitException $error) {
            throw new Http2TransportException(
                ErrorCode::ENHANCE_YOUR_CALM,
                $error->countExceeded
                    ? 'Header list exceeds maximum header count'
                    : 'Header list exceeds maximum size',
            );
        }

        if (
            $this->decoder->getLastHeaderCount() > $this->maxHeaderCount
            || $this->decoder->getLastHeaderSize() > $this->maxHeaderBytes
        ) {
            throw new Http2TransportException(ErrorCode::ENHANCE_YOUR_CALM, 'Decoded header list is too large');
        }

        $stream = $this->streams->get($streamId);
        $isNewStream = false;

        if ($stream === null) {
            if (!$this->isServer) {
                if ($this->streams->isPreviouslyOpened($streamId)) {
                    $this->queueResetFrame($streamId, ErrorCode::STREAM_CLOSED);

                    return;
                }

                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'HEADERS for unknown HTTP/2 stream');
            }

            if (!$this->streams->isValidNewPeerStreamId($streamId)) {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Invalid client stream identifier');
            }

            $this->streams->markPeerStreamId($streamId);

            if ($this->streams->activePeerCount() >= $this->settingsState->local()->maxConcurrentStreams) {
                $this->queueResetFrame($streamId, ErrorCode::REFUSED_STREAM);

                return;
            }

            $stream = $this->createStream($streamId, false);
            $isNewStream = true;
        } else {
            if ($stream->reset) {
                return;
            }

            if ($stream->endStreamReceived) {
                $this->failStream($streamId, ErrorCode::STREAM_CLOSED);

                return;
            }
        }

        $streamState = $stream instanceof Http2StreamState ? $stream : null;

        if ($streamState === null) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Invalid HTTP/2 stream state');
        }

        $isTrailers = $streamState->headersReceived;
        $isRequest = $this->isServer && !$streamState->localInitiated;
        $isResponse = !$this->isServer && $streamState->localInitiated;
        $validationError = SharedHeaderValidator::validateHeaderList(
            $decoded,
            $isRequest,
            $isResponse,
            $isTrailers,
            $this->core->role->allowsExtendedConnect(),
        );

        if ($validationError !== null) {
            $this->failStream($streamId, ErrorCode::PROTOCOL_ERROR);

            return;
        }

        $headers = [];

        foreach ($decoded as [$name, $value]) {
            $headers[] = [$name, $value];
        }

        if ($isResponse && !$isTrailers) {
            foreach ($decoded as [$name, $value]) {
                if ($name === ':status' && $value !== '' && $value[0] === '1') {
                    if ($endStream) {
                        $this->failStream($streamId, ErrorCode::PROTOCOL_ERROR);

                        return;
                    }

                    if ($this->headersListener !== null) {
                        ($this->headersListener)($streamId, $headers, false, $isNewStream);
                    }

                    return;
                }
            }
        }

        $streamState->markHeadersReceived();

        if ($endStream) {
            $streamState->markRemoteEnd();
        }

        if ($this->headersListener !== null) {
            ($this->headersListener)($streamId, $headers, $endStream, $isNewStream);
        }

        $this->maybeCleanupStream($streamId);
    }

    private function handleData(int $flags, int $streamId, string $payload): void
    {
        if ($streamId === 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'DATA frame must not be on stream 0');
        }

        $flowLength = \strlen($payload);

        try {
            $data = FrameValidator::extractDataPayload($flags, $payload);
        } catch (ConnectionError $error) {
            throw new Http2TransportException($error->errorCode, $error->getMessage());
        }

        try {
            $this->flow->receiveConnection($flowLength);
        } catch (ConnectionError $error) {
            throw new Http2TransportException($error->errorCode, $error->getMessage());
        }

        $stream = $this->streams->get($streamId);

        if ($stream === null) {
            $this->addConnectionCredit($flowLength);

            if ($this->streams->isPreviouslyOpened($streamId)) {
                $this->queueResetFrame($streamId, ErrorCode::STREAM_CLOSED);
            } else {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'DATA frame on idle HTTP/2 stream');
            }

            return;
        }

        if (!$stream instanceof Http2StreamState) {
            $this->addConnectionCredit($flowLength);

            return;
        }

        $endStream = ($flags & Flags::END_STREAM) !== 0;
        $this->stats['data_frames_received']++;
        $this->stats['data_payload_bytes_received'] += \strlen($data);

        if ($stream->reset) {
            $this->addConnectionCredit($flowLength);

            return;
        }

        if (!$stream->headersReceived) {
            $this->addConnectionCredit($flowLength);
            $this->sendStreamResetFrame($streamId, ErrorCode::STREAM_CLOSED);

            return;
        }

        if ($stream->endStreamReceived) {
            $this->addConnectionCredit($flowLength);
            $this->sendStreamResetFrame($streamId, ErrorCode::STREAM_CLOSED);

            return;
        }

        if (!$this->flow->receiveStream($stream, $flowLength)) {
            $this->addConnectionCredit($flowLength);
            $this->sendStreamResetFrame($streamId, ErrorCode::FLOW_CONTROL_ERROR);

            return;
        }

        $dataBytes = \strlen($data);
        $paddingBytes = $flowLength - $dataBytes;

        if ($paddingBytes > 0) {
            $this->addConnectionCredit($paddingBytes);

            if (!$endStream) {
                $this->addStreamCredit($stream, $paddingBytes);
            }
        }

        if ($endStream) {
            $stream->markRemoteEnd();
            $this->flow->discardStreamCredit($stream);
        }

        $consumedBytes = $dataBytes;

        if ($this->dataListener !== null && ($dataBytes > 0 || $endStream)) {
            $result = ($this->dataListener)($streamId, $data, $endStream);

            if (\is_int($result)) {
                $consumedBytes = \max(0, \min($dataBytes, $result));
            } elseif ($result === false) {
                $consumedBytes = 0;
            }
        }

        if ($dataBytes > 0) {
            $activeStream = $this->streams->get($streamId);

            if (!$activeStream instanceof Http2StreamState || $activeStream->reset) {
                $this->addConnectionCredit($dataBytes);
            } else {
                if ($consumedBytes > 0) {
                    $this->addConnectionCredit($consumedBytes);

                    if (!$activeStream->endStreamReceived) {
                        $this->addStreamCredit($activeStream, $consumedBytes);
                    }
                }

                $remaining = $dataBytes - $consumedBytes;

                if ($remaining > 0) {
                    $this->flow->withholdStreamCredit($streamId, $remaining);
                }
            }
        }

        $this->maybeCleanupStream($streamId);
    }

    private function handleRstStream(Frame $frame): void
    {
        try {
            $errorCode = FrameValidator::decodeRstStream($frame);
        } catch (ConnectionError $error) {
            throw new Http2TransportException($error->errorCode, $error->getMessage());
        }

        $stream = $this->streams->get($frame->streamId);

        if ($stream === null) {
            if ($this->streams->isPreviouslyOpened($frame->streamId)) {
                return;
            }

            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'RST_STREAM on idle HTTP/2 stream');
        }

        if ($stream instanceof Http2StreamState) {
            $stream->markReset();
            $stream->sendBuffer = '';
            $stream->finQueued = false;
            $this->flow->discardStreamCredit($stream);
        }

        $this->stats['rst_streams_received']++;
        $this->notifyReset($frame->streamId, $errorCode);
        $this->removeStream($frame->streamId);
    }

    private function handleGoAway(Frame $frame): void
    {
        try {
            $goAway = FrameValidator::decodeGoAway($frame);
        } catch (ConnectionError $error) {
            throw new Http2TransportException($error->errorCode, $error->getMessage());
        }

        $this->receivedGoAway = $goAway;
        $this->stats['go_away_received']++;

        if ($this->goAwayListener !== null) {
            ($this->goAwayListener)($goAway['lastStreamId'], $goAway['errorCode'], $goAway['debugData']);
        }

        $streams = $this->streams->all();

        foreach ($streams as $stream) {
            if (!$stream instanceof Http2StreamState) {
                continue;
            }

            if ($stream->localInitiated && $stream->id > $goAway['lastStreamId'] && !$stream->reset) {
                $stream->markReset();
                $stream->sendBuffer = '';
                $stream->finQueued = false;
                $this->flow->discardStreamCredit($stream);
                $this->notifyReset($stream->id, ErrorCode::REFUSED_STREAM->value);
                $this->removeStream($stream->id);
            }
        }
    }

    private function handleWindowUpdate(Frame $frame): void
    {
        $streamId = $frame->streamId;

        try {
            $increment = FrameValidator::decodeWindowUpdateIncrement($streamId, $frame->payload);
        } catch (ConnectionError $error) {
            if ($error->errorCode === ErrorCode::FRAME_SIZE_ERROR) {
                throw new Http2TransportException($error->errorCode, $error->getMessage());
            }

            if ($streamId === 0) {
                throw new Http2TransportException($error->errorCode, $error->getMessage());
            }

            $stream = $this->streams->get($streamId);

            if ($stream === null) {
                if ($this->streams->isPreviouslyOpened($streamId)) {
                    return;
                }

                throw new Http2TransportException($error->errorCode, $error->getMessage());
            }

            if ($stream->reset) {
                return;
            }

            $this->sendStreamResetFrame($streamId, ErrorCode::PROTOCOL_ERROR);

            return;
        }

        if ($streamId === 0) {
            if (!$this->flow->tryAddConnectionSendWindow($increment)) {
                throw new Http2TransportException(ErrorCode::FLOW_CONTROL_ERROR, 'Connection send window overflow');
            }

            $this->stats['window_updates_received']++;
            $this->flushData();
            $this->flush();

            return;
        }

        $stream = $this->streams->get($streamId);

        if ($stream === null) {
            if ($this->streams->isPreviouslyOpened($streamId)) {
                return;
            }

            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'WINDOW_UPDATE on idle HTTP/2 stream');
        }

        $this->stats['window_updates_received']++;

        if ($stream->reset) {
            return;
        }

        if (!$this->flow->tryAddStreamSendWindow($stream, $increment)) {
            $this->sendStreamResetFrame($streamId, ErrorCode::FLOW_CONTROL_ERROR);

            return;
        }

        $this->flushData();
        $this->flush();
    }

    private function addConnectionCredit(int $bytes): void
    {
        if ($bytes <= 0 || $this->closed) {
            return;
        }

        try {
            $increment = $this->flow->creditConnection($bytes);
        } catch (ConnectionError $error) {
            throw new Http2TransportException($error->errorCode, $error->getMessage());
        }

        if ($increment === null) {
            return;
        }

        $this->queueFrame(WindowUpdate::encode(0, $increment));
        $this->stats['window_updates_sent']++;
    }

    private function addStreamCredit(Http2StreamState $stream, int $bytes): void
    {
        if ($bytes <= 0 || $stream->reset || $this->closed) {
            return;
        }

        try {
            $increment = $this->flow->creditStream($stream, $bytes);
        } catch (ConnectionError $error) {
            $this->sendStreamResetFrame($stream->id, $error->errorCode);

            return;
        }

        if ($increment === null) {
            return;
        }

        $this->queueFrame(WindowUpdate::encode($stream->id, $increment));
        $this->stats['window_updates_sent']++;
    }

    private function flushData(): void
    {
        if ($this->closed) {
            return;
        }

        $streams = $this->streams->all();
        \ksort($streams);

        foreach ($streams as $stream) {
            if ($stream instanceof Http2StreamState) {
                $this->flushStreamData($stream);
            }
        }
    }

    private function flushStreamData(Http2StreamState $stream): void
    {
        if ($stream->reset || $stream->endStreamSent) {
            return;
        }

        while (!$stream->endStreamSent && $stream->sendBuffer !== '') {
            $available = \min(
                $this->flow->availableSend($stream, $this->settingsState->peer()->maxFrameSize),
                \strlen($stream->sendBuffer),
            );

            if ($available <= 0) {
                break;
            }

            $chunk = \substr($stream->sendBuffer, 0, $available);
            $stream->sendBuffer = \substr($stream->sendBuffer, $available);
            $endStream = $stream->sendBuffer === '' && $stream->finQueued;
            $this->flow->consumeSend($stream, $available);
            $this->queueFrame(Frame::data($stream->id, $chunk, $endStream));
            $this->stats['data_frames_sent']++;
            $this->stats['data_payload_bytes_sent'] += $available;

            if ($endStream) {
                $stream->finQueued = false;
                $stream->markLocalEnd();
            }
        }

        if (!$stream->endStreamSent && $stream->sendBuffer === '' && $stream->finQueued) {
            $this->queueFrame(Frame::data($stream->id, '', true));
            $this->stats['data_frames_sent']++;
            $stream->finQueued = false;
            $stream->markLocalEnd();
        }

        if ($stream->endStreamReceived && $stream->sendBuffer === '') {
            $this->maybeCleanupStream($stream->id);
        }
    }

    private function createStream(int $streamId, bool $localInitiated): Http2StreamState
    {
        $stream = new Http2StreamState(
            $streamId,
            $this->settingsState->peer()->initialWindowSize,
            $this->settingsState->local()->initialWindowSize,
            $localInitiated,
        );
        $this->streams->add($stream);

        return $stream;
    }

    private function queueResetFrame(int $streamId, ErrorCode|int $errorCode): void
    {
        $this->queueFrame(RstStream::encode($streamId, $errorCode));
        $this->stats['rst_streams_sent']++;
    }

    private function notifyReset(int $streamId, int $errorCode): void
    {
        if ($this->resetListener !== null) {
            ($this->resetListener)($streamId, $errorCode);
        }
    }

    private function failStream(int $streamId, ErrorCode $errorCode): void
    {
        if (!$this->streams->has($streamId)) {
            $this->queueResetFrame($streamId, $errorCode);

            return;
        }

        $this->sendStreamResetFrame($streamId, $errorCode);
    }

    private function sendStreamResetFrame(int $streamId, ErrorCode $errorCode): void
    {
        $stream = $this->streams->get($streamId);

        if (!$stream instanceof Http2StreamState || $stream->reset) {
            return;
        }

        $stream->markReset();
        $stream->sendBuffer = '';
        $stream->finQueued = false;
        $this->flow->discardStreamCredit($stream);
        $this->queueResetFrame($streamId, $errorCode);
        $this->notifyReset($streamId, $errorCode->value);
        $this->removeStream($streamId);
    }

    private function removeStream(int $streamId): void
    {
        $stream = $this->streams->get($streamId);

        if ($stream === null) {
            return;
        }

        $this->streams->removeId($streamId);
        $this->priorities->remove($streamId);
        unset($this->priorityUpdates[$streamId]);

        if ($stream instanceof Http2StreamState) {
            $this->flow->discardStreamCredit($stream);
        }

        $bytes = $this->flow->clearStreamCredit($streamId);

        if ($bytes > 0) {
            $this->addConnectionCredit($bytes);
        }

        if ($this->streamClosedListener !== null) {
            ($this->streamClosedListener)($streamId);
        }
    }

    private function maybeCleanupStream(int $streamId): void
    {
        $stream = $this->streams->get($streamId);

        if (!$stream instanceof Http2StreamState) {
            return;
        }

        if ($stream->reset || ($stream->endStreamSent && $stream->endStreamReceived && $stream->sendBuffer === '')) {
            $this->removeStream($streamId);
        }
    }

    private function queueFrame(Frame $frame): void
    {
        $encoded = FrameCodec::encode($frame);
        $this->outbound .= $encoded;
        $this->stats['frames_sent']++;
        $this->stats['bytes_sent'] += \strlen($encoded);
    }

    private function lastPeerStreamId(): int
    {
        return $this->isServer ? $this->streams->getLastPeerStreamId() : 0;
    }

    private function shouldFinalizeClose(): bool
    {
        return $this->outbound === '' || $this->transport->isEof() || $this->transport->isClosed();
    }

    private function failConnection(ErrorCode $code, string $message): void
    {
        if ($this->closed) {
            return;
        }

        $this->failed = true;
        $this->failureCode = $code;
        $this->failureMessage = $message;
        $this->closing = true;
        $this->core->headers->reset();

        if (!$this->goAwaySent) {
            $this->queueFrame(GoAway::encode($this->lastPeerStreamId(), $code, $message));
            $this->stats['go_away_sent']++;
            $this->goAwaySent = true;
        }

        $this->closeTransportWhenFlushed = true;
        $this->flush();

        if ($this->shouldFinalizeClose()) {
            $this->finalizeClose();
        }
    }

    private function handleTransportEof(): void
    {
        if ($this->closed) {
            return;
        }

        $this->finalizeClose();
    }

    private function finalizeClose(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->closing = false;
        $this->outbound = '';
        $this->streams->clear();
        $this->priorities->clear();
        $this->priorityUpdates = [];
        $this->flow->clearWithheldStreamCredits();
        $this->core->headers->reset();
        $this->transport->close();
        $this->notifyClosed();
    }

    private function notifyClosed(): void
    {
        if ($this->closeListeners === []) {
            return;
        }

        $listeners = $this->closeListeners;
        $this->closeListeners = [];

        foreach ($listeners as $listener) {
            $listener();
        }
    }
}
