<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use InvalidArgumentException;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameParser;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Ping;
use Renesans\Http2\RstStream;
use Renesans\Http2\Settings;
use Renesans\Http2\WindowUpdate;

/**
 * Incremental HTTP/2 wire connection built directly on the renesans/http2
 * frame and HPACK codec.
 *
 * The connection performs the client/server preface and SETTINGS handshake,
 * tracks HPACK header blocks with CONTINUATION assembly, implements stream
 * and connection flow control, emits WINDOW_UPDATE/RST_STREAM/GOAWAY and
 * exposes frame callbacks for upper-layer protocols such as WebTransport.
 * Reads and writes are driven by explicit pump() calls over a non-blocking
 * duplex ByteTransport.
 */
final class Http2Connection
{
    private const int DEFAULT_WINDOW = 65535;

    private const int MAX_WINDOW = 0x7FFFFFFF;

    private const int UNLIMITED_CONCURRENT_STREAMS = 0xFFFFFFFF;

    private const int MAX_PRIORITY_ENTRIES = 256;

    private Settings $localSettings;

    private Settings $peerSettings;

    /** @var array<int, int> */
    private array $localExtraSettings = [];

    /** @var array<int, int> */
    private array $peerExtraSettings = [];

    /** @var array<int, int> */
    private array $ackedLocalExtraSettings = [];

    /** @var list<array<int, int>> */
    private array $pendingLocalExtraSnapshots = [];

    private readonly FrameParser $parser;

    private readonly HpackEncoder $encoder;

    private readonly HpackDecoder $decoder;

    /** @var array<int, Http2StreamState> */
    private array $streams = [];

    /** @var array<int, array{dependency: int, weight: int}> */
    private array $priorities = [];

    /** @var array<int, int> */
    private array $unackedReceiveBytes = [];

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

    private int $nextClientStreamId = 1;

    private int $lastClientStreamId = 0;

    private int $connectionSendWindow = self::DEFAULT_WINDOW;

    private int $connectionReceiveWindow = self::DEFAULT_WINDOW;

    private int $connectionPendingReceiveCredit = 0;

    private ?int $pendingHeadersStreamId = null;

    private string $pendingHeadersBlock = '';

    private bool $pendingHeadersEndStream = false;

    private int $pendingContinuationFrames = 0;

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
    private $closeListener = null;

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
        $standardOverrides = [];

        foreach ($extraSettings as $id => $value) {
            if ($id < 0 || $id > 0xFFFF) {
                throw new InvalidArgumentException('SETTINGS identifier must be in range 0..65535');
            }

            WebTransportHttp2Settings::validateValue($id, $value);

            if (WebTransportHttp2Settings::isStandardSetting($id)) {
                $standardOverrides[$id] = $value;
            } else {
                $this->localExtraSettings[$id] = $value;
            }
        }

        if ($standardOverrides !== []) {
            $baseSettings = self::withStandardSettingOverrides($baseSettings, $standardOverrides);
        }

        $this->localSettings = $baseSettings;
        $this->peerSettings = new Settings(maxConcurrentStreams: self::UNLIMITED_CONCURRENT_STREAMS);
        $this->parser = new FrameParser($this->localSettings->maxFrameSize);
        $this->encoder = new HpackEncoder();
        $this->decoder = new HpackDecoder($this->localSettings->headerTableSize);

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
        $this->closeListener = $listener;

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
        return $this->localSettings;
    }

    public function peerSettings(): Settings
    {
        return $this->peerSettings;
    }

    public function localSetting(int $id): int
    {
        if (WebTransportHttp2Settings::isStandardSetting($id)) {
            return match ($id) {
                Settings::HEADER_TABLE_SIZE => $this->localSettings->headerTableSize,
                Settings::ENABLE_PUSH => $this->localSettings->enablePush ? 1 : 0,
                Settings::MAX_CONCURRENT_STREAMS => $this->localSettings->maxConcurrentStreams,
                Settings::INITIAL_WINDOW_SIZE => $this->localSettings->initialWindowSize,
                Settings::MAX_FRAME_SIZE => $this->localSettings->maxFrameSize,
                Settings::MAX_HEADER_LIST_SIZE => $this->localSettings->maxHeaderListSize,
                default => 0,
            };
        }

        return $this->localExtraSettings[$id] ?? 0;
    }

    public function peerSetting(int $id): int
    {
        if (WebTransportHttp2Settings::isStandardSetting($id)) {
            return match ($id) {
                Settings::HEADER_TABLE_SIZE => $this->peerSettings->headerTableSize,
                Settings::ENABLE_PUSH => $this->peerSettings->enablePush ? 1 : 0,
                Settings::MAX_CONCURRENT_STREAMS => $this->peerSettings->maxConcurrentStreams,
                Settings::INITIAL_WINDOW_SIZE => $this->peerSettings->initialWindowSize,
                Settings::MAX_FRAME_SIZE => $this->peerSettings->maxFrameSize,
                Settings::MAX_HEADER_LIST_SIZE => $this->peerSettings->maxHeaderListSize,
                default => 0,
            };
        }

        return $this->peerExtraSettings[$id] ?? 0;
    }

    /**
     * Latest local extension SETTINGS values that the peer has acknowledged.
     *
     * @return array<int, int>
     */
    public function ackedLocalExtraSettings(): array
    {
        return $this->ackedLocalExtraSettings;
    }

    public function ackedLocalSetting(int $id): int
    {
        if (WebTransportHttp2Settings::isStandardSetting($id)) {
            return $this->localSetting($id);
        }

        return $this->ackedLocalExtraSettings[$id] ?? 0;
    }

    /**
     * @return array<int, int>
     */
    public function localExtraSettings(): array
    {
        return $this->localExtraSettings;
    }

    /**
     * @return array<int, int>
     */
    public function peerExtraSettings(): array
    {
        return $this->peerExtraSettings;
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

        $standardOverrides = [];

        foreach ($entries as $id => $value) {
            if ($id < 0 || $id > 0xFFFF) {
                throw new InvalidArgumentException('SETTINGS identifier must be in range 0..65535');
            }

            WebTransportHttp2Settings::validateValue($id, $value);

            if (WebTransportHttp2Settings::isStandardSetting($id)) {
                $standardOverrides[$id] = $value;
            }
        }

        if ($standardOverrides !== []) {
            $this->localSettings = self::withStandardSettingOverrides($this->localSettings, $standardOverrides);
        }

        foreach ($entries as $id => $value) {
            if (!WebTransportHttp2Settings::isStandardSetting($id)) {
                $this->localExtraSettings[$id] = $value;
            }
        }

        $this->pendingLocalExtraSnapshots[] = $this->localExtraSettings;
        $this->queueFrame(self::encodeSettingsFrame($entries));
        $this->stats['settings_sent']++;
        $this->flush();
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
        return $this->priorities;
    }

    public function streamSendWindow(int $streamId): ?int
    {
        return $this->streams[$streamId]->sendWindow ?? null;
    }

    public function streamReceiveWindow(int $streamId): ?int
    {
        return $this->streams[$streamId]->receiveWindow ?? null;
    }

    public function hasStream(int $streamId): bool
    {
        return isset($this->streams[$streamId]) && !$this->streams[$streamId]->reset;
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

        $unacked = $this->unackedReceiveBytes[$streamId] ?? 0;

        if ($unacked <= 0) {
            return;
        }

        $release = \min($bytes, $unacked);

        if ($release === $unacked) {
            unset($this->unackedReceiveBytes[$streamId]);
        } else {
            $this->unackedReceiveBytes[$streamId] = $unacked - $release;
        }

        $this->addConnectionCredit($release);
        $stream = $this->streams[$streamId] ?? null;

        if ($stream !== null && !$stream->reset && !$stream->endStreamReceived) {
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

        if ($this->nextClientStreamId > Frame::MAX_STREAM_ID - 1) {
            throw new Http2TransportException(ErrorCode::REFUSED_STREAM, 'HTTP/2 stream identifiers exhausted');
        }

        if ($this->peerSettingsReceived && $this->activeLocalStreamCount() >= $this->peerSettings->maxConcurrentStreams) {
            throw new Http2TransportException(ErrorCode::REFUSED_STREAM, 'HTTP/2 peer stream concurrency limit reached');
        }

        $streamId = $this->nextClientStreamId;
        $this->nextClientStreamId += 2;
        $this->createStream($streamId, true);

        return $streamId;
    }

    /**
     * @param array<int, array<int, mixed>> $headers
     */
    public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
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

            if (!HeaderValidator::isValidName($normalizedName)) {
                throw new InvalidArgumentException('Invalid HTTP/2 header name');
            }

            if (!HeaderValidator::isValidValue($header[1])) {
                throw new InvalidArgumentException('Invalid HTTP/2 header value');
            }

            $normalized[] = [$normalizedName, $header[1]];
        }

        $block = $this->encoder->encode($normalized);
        $maxFrameSize = $this->peerSettings->maxFrameSize;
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

        $stream->headersSent = true;

        if ($endStream) {
            $stream->endStreamSent = true;
            $stream->finQueued = false;
        }

        $this->flush();
        $this->maybeCleanupStream($streamId);
    }

    public function sendData(int $streamId, string $data, bool $endStream = false): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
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
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'RST_STREAM for unknown HTTP/2 stream');
        }

        if ($stream->reset) {
            return;
        }

        $stream->reset = true;
        $stream->endStreamSent = true;
        $stream->endStreamReceived = true;
        $stream->sendBuffer = '';
        $stream->finQueued = false;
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
        if ($streamId < 1 || $streamId > Frame::MAX_STREAM_ID) {
            throw new InvalidArgumentException('PRIORITY stream ID must be in range 1..2147483647');
        }

        if ($streamDependency < 0 || $streamDependency > Frame::MAX_STREAM_ID || $streamDependency === $streamId) {
            throw new InvalidArgumentException('Invalid PRIORITY stream dependency');
        }

        if ($weight < 1 || $weight > 256) {
            throw new InvalidArgumentException('PRIORITY weight must be in range 1..256');
        }

        $dependency = $streamDependency | ($exclusive ? 0x80000000 : 0);
        $payload = \pack('NC', $dependency, $weight - 1);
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

        $entries = self::settingsEntries($this->localSettings);

        foreach ($this->localExtraSettings as $id => $value) {
            $entries[$id] = $value;
        }

        $this->pendingLocalExtraSnapshots[] = $this->localExtraSettings;
        $this->queueFrame(self::encodeSettingsFrame($entries));
        $this->stats['settings_sent']++;
        $this->flush();
    }

    /**
     * @return array<int, int>
     */
    private static function settingsEntries(Settings $settings): array
    {
        return [
            Settings::HEADER_TABLE_SIZE => $settings->headerTableSize,
            Settings::ENABLE_PUSH => $settings->enablePush ? 1 : 0,
            Settings::MAX_CONCURRENT_STREAMS => $settings->maxConcurrentStreams,
            Settings::INITIAL_WINDOW_SIZE => $settings->initialWindowSize,
            Settings::MAX_FRAME_SIZE => $settings->maxFrameSize,
            Settings::MAX_HEADER_LIST_SIZE => $settings->maxHeaderListSize,
        ];
    }

    /**
     * @param array<int, int> $entries
     */
    private static function encodeSettingsFrame(array $entries): Frame
    {
        $payload = '';

        foreach ($entries as $id => $value) {
            $payload .= \pack('nN', $id, $value);
        }

        return Frame::settings($payload);
    }

    /**
     * @param array<int, int> $overrides
     */
    private static function withStandardSettingOverrides(Settings $settings, array $overrides): Settings
    {
        return new Settings(
            headerTableSize: $overrides[Settings::HEADER_TABLE_SIZE] ?? $settings->headerTableSize,
            enablePush: isset($overrides[Settings::ENABLE_PUSH])
                ? $overrides[Settings::ENABLE_PUSH] === 1
                : $settings->enablePush,
            maxConcurrentStreams: $overrides[Settings::MAX_CONCURRENT_STREAMS] ?? $settings->maxConcurrentStreams,
            initialWindowSize: $overrides[Settings::INITIAL_WINDOW_SIZE] ?? $settings->initialWindowSize,
            maxFrameSize: $overrides[Settings::MAX_FRAME_SIZE] ?? $settings->maxFrameSize,
            maxHeaderListSize: $overrides[Settings::MAX_HEADER_LIST_SIZE] ?? $settings->maxHeaderListSize,
        );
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
        } catch (Http2TransportException $error) {
            $this->failConnection($error->errorCode, $error->getMessage());
        }
    }

    private function processFrame(Frame $frame): void
    {
        if ($this->pendingHeadersStreamId !== null) {
            if ($frame->type !== FrameType::CONTINUATION->value || $frame->streamId !== $this->pendingHeadersStreamId) {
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
        if ($frame->streamId !== 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'SETTINGS frame must be on stream 0');
        }

        if (($frame->flags & Flags::ACK) !== 0) {
            if ($frame->payload !== '') {
                throw new Http2TransportException(ErrorCode::FRAME_SIZE_ERROR, 'SETTINGS ACK must have empty payload');
            }

            $this->stats['settings_ack_received']++;
            $this->settingsAcked = true;

            if ($this->pendingLocalExtraSnapshots !== []) {
                $this->ackedLocalExtraSettings = \array_shift($this->pendingLocalExtraSnapshots);
            }

            return;
        }

        if (\strlen($frame->payload) % 6 !== 0) {
            throw new Http2TransportException(ErrorCode::FRAME_SIZE_ERROR, 'SETTINGS payload length must be a multiple of 6');
        }

        try {
            $decodedSettings = Settings::fromFrame($frame);
        } catch (ProtocolException $error) {
            if (\str_contains($error->getMessage(), 'INITIAL_WINDOW_SIZE exceeds')) {
                throw new Http2TransportException(ErrorCode::FLOW_CONTROL_ERROR, $error->getMessage());
            }

            throw $error;
        }

        $present = [];
        $payloadLength = \strlen($frame->payload);

        for ($offset = 0; $offset < $payloadLength; $offset += 6) {
            $entry = \unpack('nid', $frame->payload, $offset);

            if ($entry === false) {
                throw new Http2TransportException(ErrorCode::FRAME_SIZE_ERROR, 'Unable to decode SETTINGS entry');
            }

            $present[$entry['id']] = true;
        }

        $newPeerExtraSettings = $this->peerExtraSettings;

        for ($offset = 0; $offset < $payloadLength; $offset += 6) {
            $entry = \unpack('nid/Nvalue', $frame->payload, $offset);

            if ($entry === false) {
                throw new Http2TransportException(ErrorCode::FRAME_SIZE_ERROR, 'Unable to decode SETTINGS entry');
            }

            $id = $entry['id'];
            $value = $entry['value'];

            if (WebTransportHttp2Settings::isStandardSetting($id)) {
                continue;
            }

            if ($id === WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL && $value > 1) {
                throw new Http2TransportException(
                    ErrorCode::PROTOCOL_ERROR,
                    'SETTINGS_ENABLE_CONNECT_PROTOCOL must be 0 or 1',
                );
            }

            if ($id === WebTransportHttp2Settings::WT_ENABLED && $value > 1) {
                throw new Http2TransportException(
                    ErrorCode::PROTOCOL_ERROR,
                    'SETTINGS_WT_ENABLED must be 0 or 1',
                );
            }

            $newPeerExtraSettings[$id] = $value;
        }

        $oldSettings = $this->peerSettings;
        $newSettings = new Settings(
            headerTableSize: isset($present[Settings::HEADER_TABLE_SIZE])
                ? $decodedSettings->headerTableSize
                : $oldSettings->headerTableSize,
            enablePush: isset($present[Settings::ENABLE_PUSH])
                ? $decodedSettings->enablePush
                : $oldSettings->enablePush,
            maxConcurrentStreams: isset($present[Settings::MAX_CONCURRENT_STREAMS])
                ? $decodedSettings->maxConcurrentStreams
                : $oldSettings->maxConcurrentStreams,
            initialWindowSize: isset($present[Settings::INITIAL_WINDOW_SIZE])
                ? $decodedSettings->initialWindowSize
                : $oldSettings->initialWindowSize,
            maxFrameSize: isset($present[Settings::MAX_FRAME_SIZE])
                ? $decodedSettings->maxFrameSize
                : $oldSettings->maxFrameSize,
            maxHeaderListSize: isset($present[Settings::MAX_HEADER_LIST_SIZE])
                ? $decodedSettings->maxHeaderListSize
                : $oldSettings->maxHeaderListSize,
        );

        $delta = $newSettings->initialWindowSize - $oldSettings->initialWindowSize;

        foreach ($this->streams as $stream) {
            if ($delta === 0) {
                break;
            }

            $stream->sendWindow += $delta;

            if ($stream->sendWindow > self::MAX_WINDOW) {
                throw new Http2TransportException(ErrorCode::FLOW_CONTROL_ERROR, 'Stream send window overflow');
            }
        }

        $this->peerSettings = $newSettings;
        $this->peerExtraSettings = $newPeerExtraSettings;

        if ($this->encoder->getMaxTableSize() !== $newSettings->headerTableSize) {
            $this->encoder->setMaxTableSize($newSettings->headerTableSize);
        }

        $this->stats['settings_received']++;
        $this->peerSettingsReceived = true;
        $this->queueFrame(Frame::settings('', true));
        $this->stats['settings_ack_sent']++;
        $this->flush();
    }

    private function handlePing(Frame $frame): void
    {
        if ($frame->streamId !== 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'PING frame must be on stream 0');
        }

        if (\strlen($frame->payload) !== Ping::PAYLOAD_SIZE) {
            throw new Http2TransportException(ErrorCode::FRAME_SIZE_ERROR, 'PING payload must be exactly 8 bytes');
        }

        $ping = Ping::decode($frame);

        if (!$ping['ack']) {
            $this->queueFrame(Ping::encode($ping['opaqueData'], true));
            $this->flush();
        }
    }

    private function handlePriority(int $streamId, string $payload): void
    {
        if ($streamId === 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'PRIORITY frame must not be on stream 0');
        }

        if (\strlen($payload) !== 5) {
            $this->failStream($streamId, ErrorCode::FRAME_SIZE_ERROR);

            return;
        }

        $unpacked = \unpack('Ndependency/Cweight', $payload);

        if ($unpacked === false) {
            $this->failStream($streamId, ErrorCode::PROTOCOL_ERROR);

            return;
        }

        $dependency = $unpacked['dependency'] & Frame::MAX_STREAM_ID;

        if ($dependency === $streamId) {
            $this->failStream($streamId, ErrorCode::PROTOCOL_ERROR);

            return;
        }

        $this->setPriority($streamId, $dependency, $unpacked['weight'] + 1);
        $this->stats['priority_frames_received']++;
    }

    private function handleHeadersStart(int $flags, int $streamId, string $payload): void
    {
        if ($streamId === 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'HEADERS frame must not be on stream 0');
        }

        $length = \strlen($payload);
        $offset = 0;
        $padding = 0;

        if (($flags & Flags::PADDED) !== 0) {
            if ($length < 1) {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Missing HEADERS padding length');
            }

            $padding = \ord($payload[0]);
            $offset = 1;
        }

        if (($flags & Flags::PRIORITY) !== 0) {
            if ($length - $offset < 5) {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Truncated HEADERS priority fields');
            }

            $unpacked = \unpack('Ndependency/Cweight', \substr($payload, $offset, 5));
            $offset += 5;

            if ($unpacked !== false) {
                $dependency = $unpacked['dependency'] & Frame::MAX_STREAM_ID;

                if ($dependency === $streamId) {
                    throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Stream cannot depend on itself');
                }

                $this->setPriority($streamId, $dependency, $unpacked['weight'] + 1);
            }
        }

        if ($padding > $length - $offset) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Invalid HEADERS padding');
        }

        $fragment = $padding > 0
            ? \substr($payload, $offset, $length - $offset - $padding)
            : \substr($payload, $offset);

        if (\strlen($fragment) > $this->maxHeaderBytes) {
            throw new Http2TransportException(ErrorCode::ENHANCE_YOUR_CALM, 'Header block is too large');
        }

        $endStream = ($flags & Flags::END_STREAM) !== 0;
        $this->stats['header_frames_received']++;

        if (($flags & Flags::END_HEADERS) !== 0) {
            $this->finishHeaders($streamId, $fragment, $endStream);

            return;
        }

        $this->pendingHeadersStreamId = $streamId;
        $this->pendingHeadersBlock = $fragment;
        $this->pendingHeadersEndStream = $endStream;
        $this->pendingContinuationFrames = 0;
    }

    private function handleContinuation(int $flags, string $payload): void
    {
        if ($this->pendingHeadersStreamId === null) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Unexpected CONTINUATION frame');
        }

        $this->pendingContinuationFrames++;
        $this->stats['continuation_frames_received']++;

        if ($this->pendingContinuationFrames > $this->maxContinuationFrames) {
            throw new Http2TransportException(ErrorCode::ENHANCE_YOUR_CALM, 'Too many CONTINUATION frames');
        }

        if (\strlen($this->pendingHeadersBlock) + \strlen($payload) > $this->maxHeaderBytes) {
            throw new Http2TransportException(ErrorCode::ENHANCE_YOUR_CALM, 'Header block is too large');
        }

        $this->pendingHeadersBlock .= $payload;

        if (($flags & Flags::END_HEADERS) === 0) {
            return;
        }

        $streamId = $this->pendingHeadersStreamId;
        $block = $this->pendingHeadersBlock;
        $endStream = $this->pendingHeadersEndStream;
        $this->pendingHeadersStreamId = null;
        $this->pendingHeadersBlock = '';
        $this->pendingHeadersEndStream = false;
        $this->pendingContinuationFrames = 0;
        $this->finishHeaders($streamId, $block, $endStream);
    }

    private function finishHeaders(int $streamId, string $block, bool $endStream): void
    {
        $this->inspectHeaderBlock($block);

        $decoded = $this->decoder->decode($block);

        if (
            $this->decoder->getLastHeaderCount() > $this->maxHeaderCount
            || $this->decoder->getLastHeaderSize() > $this->maxHeaderBytes
        ) {
            throw new Http2TransportException(ErrorCode::ENHANCE_YOUR_CALM, 'Decoded header list is too large');
        }

        $stream = $this->streams[$streamId] ?? null;
        $isNewStream = false;

        if ($stream === null) {
            if (!$this->isServer) {
                if ($this->isPreviouslyOpenedStreamId($streamId)) {
                    $this->queueResetFrame($streamId, ErrorCode::STREAM_CLOSED);

                    return;
                }

                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'HEADERS for unknown HTTP/2 stream');
            }

            if (($streamId % 2) !== 1 || $streamId <= $this->lastClientStreamId) {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Invalid client stream identifier');
            }

            $this->lastClientStreamId = $streamId;

            if ($this->activePeerStreamCount() >= $this->localSettings->maxConcurrentStreams) {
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

        $isTrailers = $stream->headersReceived;
        $isRequest = $this->isServer && !$stream->localInitiated;
        $isResponse = !$this->isServer && $stream->localInitiated;
        $validationError = $this->validateHeaderList($decoded, $isRequest, $isResponse, $isTrailers);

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

        $stream->headersReceived = true;

        if ($endStream) {
            $stream->endStreamReceived = true;
        }

        if ($this->headersListener !== null) {
            ($this->headersListener)($streamId, $headers, $endStream, $isNewStream);
        }

        $this->maybeCleanupStream($streamId);
    }

    /**
     * Lightweight HPACK block scanner that counts header fields before the
     * decoder allocates header arrays. This bounds indexed-reference
     * amplification and rejects truncated representations early.
     */
    private function inspectHeaderBlock(string $block): void
    {
        $length = \strlen($block);
        $offset = 0;
        $fieldCount = 0;

        while ($offset < $length) {
            $byte = \ord($block[$offset]);

            if (($byte & 0x80) !== 0) {
                $this->readHpackInteger($block, $offset, 7);
                $fieldCount++;
            } elseif (($byte & 0x40) !== 0) {
                $nameIndex = $this->readHpackInteger($block, $offset, 6);

                if ($nameIndex === 0) {
                    $this->skipHpackString($block, $offset);
                }

                $this->skipHpackString($block, $offset);
                $fieldCount++;
            } elseif (($byte & 0x20) !== 0) {
                $this->readHpackInteger($block, $offset, 5);
            } else {
                $nameIndex = $this->readHpackInteger($block, $offset, 4);

                if ($nameIndex === 0) {
                    $this->skipHpackString($block, $offset);
                }

                $this->skipHpackString($block, $offset);
                $fieldCount++;
            }

            if ($fieldCount > $this->maxHeaderCount) {
                throw new Http2TransportException(ErrorCode::ENHANCE_YOUR_CALM, 'Header list exceeds maximum header count');
            }
        }
    }

    private function readHpackInteger(string $block, int &$offset, int $prefixBits): int
    {
        $length = \strlen($block);

        if ($offset < 0 || $offset >= $length) {
            throw new CompressionException('Unexpected end of HPACK data while decoding integer');
        }

        $max = (1 << $prefixBits) - 1;
        $value = \ord($block[$offset++]) & $max;

        if ($value < $max) {
            return $value;
        }

        $shift = 0;

        while (true) {
            if ($offset >= $length) {
                throw new CompressionException('Unexpected end of HPACK data while decoding integer');
            }

            if ($shift > 56) {
                throw new CompressionException('HPACK integer overflow');
            }

            $byte = \ord($block[$offset++]);
            $chunk = $byte & 0x7F;
            $increment = $chunk << $shift;

            if ($increment > PHP_INT_MAX - $value) {
                throw new CompressionException('HPACK integer overflow');
            }

            $value += $increment;

            if (($byte & 0x80) === 0) {
                return $value;
            }

            $shift += 7;
        }
    }

    private function skipHpackString(string $block, int &$offset): void
    {
        $length = \strlen($block);

        if ($offset >= $length) {
            throw new CompressionException('Unexpected end of HPACK data while decoding string');
        }

        $byte = \ord($block[$offset]);
        $low = $byte & 0x7F;

        if ($low !== 0x7F) {
            $stringLength = $low;
            $offset++;
        } else {
            $stringLength = $this->readHpackInteger($block, $offset, 7);
        }

        if ($stringLength > $length - $offset) {
            throw new CompressionException('HPACK string length exceeds remaining data');
        }

        $offset += $stringLength;
    }

    /**
     * @param list<array<int, mixed>> $headers
     */
    private function validateHeaderList(array $headers, bool $isRequest, bool $isResponse, bool $isTrailers): ?string
    {
        $pseudo = [];
        $seenRegular = false;
        $hasHost = false;

        foreach ($headers as $header) {
            if (!isset($header[0], $header[1]) || !\is_string($header[0]) || !\is_string($header[1])) {
                return 'Malformed header entry';
            }

            $name = $header[0];
            $value = $header[1];

            if (!HeaderValidator::isValidName($name)) {
                return 'Invalid header name';
            }

            if (!HeaderValidator::isValidValue($value)) {
                return 'Invalid header value';
            }

            if ($name[0] === ':') {
                if ($seenRegular) {
                    return 'Pseudo-header after regular header';
                }

                if (!\in_array($name, [':method', ':scheme', ':authority', ':path', ':status', ':protocol'], true)) {
                    return 'Unknown pseudo-header';
                }

                if (isset($pseudo[$name])) {
                    return 'Duplicate pseudo-header';
                }

                $pseudo[$name] = $value;

                continue;
            }

            $seenRegular = true;

            if (\in_array($name, ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'], true)) {
                return 'Connection-specific header is forbidden';
            }

            if ($name === 'te' && \strtolower(\trim($value)) !== 'trailers') {
                return 'TE header may only contain trailers';
            }

            if ($name === 'host') {
                $hasHost = true;
            }
        }

        if ($isTrailers) {
            return $pseudo === [] ? null : 'Pseudo-header in trailing headers';
        }

        if ($isRequest) {
            if (isset($pseudo[':status'])) {
                return 'Response pseudo-header in request';
            }

            $method = $pseudo[':method'] ?? null;

            if ($method === null || $method === '') {
                return 'Missing :method pseudo-header';
            }

            if ($method === 'CONNECT') {
                $authority = $pseudo[':authority'] ?? null;

                if ($authority === null || $authority === '') {
                    return 'Missing :authority pseudo-header for CONNECT';
                }

                if (isset($pseudo[':protocol'])) {
                    if ($pseudo[':protocol'] === '') {
                        return 'Empty :protocol pseudo-header';
                    }

                    $scheme = $pseudo[':scheme'] ?? null;
                    $path = $pseudo[':path'] ?? null;

                    if ($scheme !== 'http' && $scheme !== 'https') {
                        return 'Missing or invalid :scheme pseudo-header for extended CONNECT';
                    }

                    if ($path === null || $path === '' || $path[0] !== '/') {
                        return 'Missing or invalid :path pseudo-header for extended CONNECT';
                    }
                } elseif (isset($pseudo[':scheme']) || isset($pseudo[':path'])) {
                    return 'CONNECT request must not include :scheme or :path without :protocol';
                }
            } else {
                if (isset($pseudo[':protocol'])) {
                    return 'Unexpected :protocol pseudo-header';
                }

                $scheme = $pseudo[':scheme'] ?? null;
                $path = $pseudo[':path'] ?? null;

                if ($scheme !== 'http' && $scheme !== 'https') {
                    return 'Missing or invalid :scheme pseudo-header';
                }

                if ($path === null || $path === '') {
                    return 'Missing :path pseudo-header';
                }

                if (!isset($pseudo[':authority']) && !$hasHost) {
                    return 'Missing :authority pseudo-header';
                }
            }

            return null;
        }

        if ($isResponse) {
            if (
                isset($pseudo[':method'])
                || isset($pseudo[':scheme'])
                || isset($pseudo[':authority'])
                || isset($pseudo[':path'])
                || isset($pseudo[':protocol'])
            ) {
                return 'Request pseudo-header in response';
            }

            $status = $pseudo[':status'] ?? null;

            if ($status === null || \preg_match('/^[1-5][0-9]{2}$/', $status) !== 1) {
                return 'Missing or invalid :status pseudo-header';
            }

            if ($status === '101') {
                return 'HTTP/2 forbids 101 Switching Protocols status';
            }

            return null;
        }

        return null;
    }

    private function handleData(int $flags, int $streamId, string $payload): void
    {
        if ($streamId === 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'DATA frame must not be on stream 0');
        }

        $length = \strlen($payload);
        $offset = 0;
        $padding = 0;

        if (($flags & Flags::PADDED) !== 0) {
            if ($length < 1) {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Missing DATA padding length');
            }

            $padding = \ord($payload[0]);
            $offset = 1;
        }

        if ($padding > $length - $offset) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'Invalid DATA padding');
        }

        $data = $padding > 0
            ? \substr($payload, $offset, $length - $offset - $padding)
            : \substr($payload, $offset);
        $flowLength = $length;

        if ($flowLength > $this->connectionReceiveWindow) {
            throw new Http2TransportException(ErrorCode::FLOW_CONTROL_ERROR, 'Connection receive window exceeded');
        }

        $this->connectionReceiveWindow -= $flowLength;
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            $this->addConnectionCredit($flowLength);

            if ($this->isPreviouslyOpenedStreamId($streamId)) {
                $this->queueResetFrame($streamId, ErrorCode::STREAM_CLOSED);
            } else {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'DATA frame on idle HTTP/2 stream');
            }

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

        if ($flowLength > $stream->receiveWindow) {
            $this->addConnectionCredit($flowLength);
            $this->sendStreamResetFrame($streamId, ErrorCode::FLOW_CONTROL_ERROR);

            return;
        }

        $stream->receiveWindow -= $flowLength;
        $dataBytes = \strlen($data);
        $paddingBytes = $flowLength - $dataBytes;

        if ($paddingBytes > 0) {
            $this->addConnectionCredit($paddingBytes);

            if (!$endStream) {
                $this->addStreamCredit($stream, $paddingBytes);
            }
        }

        if ($endStream) {
            $stream->endStreamReceived = true;
            $stream->pendingReceiveCredit = 0;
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
            $activeStream = $this->streams[$streamId] ?? null;

            if ($activeStream === null || $activeStream->reset) {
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
                    $this->unackedReceiveBytes[$streamId] = ($this->unackedReceiveBytes[$streamId] ?? 0) + $remaining;
                }
            }
        }

        $this->maybeCleanupStream($streamId);
    }

    private function handleRstStream(Frame $frame): void
    {
        $streamId = $frame->streamId;

        if ($streamId === 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'RST_STREAM stream ID must not be zero');
        }

        if (\strlen($frame->payload) !== 4) {
            throw new Http2TransportException(ErrorCode::FRAME_SIZE_ERROR, 'RST_STREAM payload must be exactly 4 bytes');
        }

        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            if ($this->isPreviouslyOpenedStreamId($streamId)) {
                return;
            }

            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'RST_STREAM on idle HTTP/2 stream');
        }

        $errorCode = RstStream::decode($frame);
        $this->stats['rst_streams_received']++;
        $stream->reset = true;
        $stream->endStreamSent = true;
        $stream->endStreamReceived = true;
        $stream->sendBuffer = '';
        $stream->finQueued = false;
        $this->notifyReset($streamId, $errorCode);
        $this->removeStream($streamId);
    }

    private function handleGoAway(Frame $frame): void
    {
        if ($frame->streamId !== 0) {
            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'GOAWAY frame must be on stream 0');
        }

        if (\strlen($frame->payload) < 8) {
            throw new Http2TransportException(ErrorCode::FRAME_SIZE_ERROR, 'GOAWAY payload must be at least 8 bytes');
        }

        $goAway = GoAway::decode($frame);
        $this->receivedGoAway = $goAway;
        $this->stats['go_away_received']++;

        if ($this->goAwayListener !== null) {
            ($this->goAwayListener)($goAway['lastStreamId'], $goAway['errorCode'], $goAway['debugData']);
        }

        $streams = $this->streams;

        foreach ($streams as $stream) {
            if ($stream->localInitiated && $stream->id > $goAway['lastStreamId'] && !$stream->reset) {
                $stream->reset = true;
                $stream->endStreamSent = true;
                $stream->endStreamReceived = true;
                $stream->sendBuffer = '';
                $stream->finQueued = false;
                $this->notifyReset($stream->id, ErrorCode::REFUSED_STREAM->value);
                $this->removeStream($stream->id);
            }
        }
    }

    private function handleWindowUpdate(Frame $frame): void
    {
        $streamId = $frame->streamId;

        if (\strlen($frame->payload) !== 4) {
            throw new Http2TransportException(ErrorCode::FRAME_SIZE_ERROR, 'WINDOW_UPDATE payload must be exactly 4 bytes');
        }

        try {
            $decoded = WindowUpdate::decode($frame);
        } catch (ProtocolException $error) {
            if ($streamId === 0) {
                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, $error->getMessage());
            }

            $stream = $this->streams[$streamId] ?? null;

            if ($stream === null) {
                if ($this->isPreviouslyOpenedStreamId($streamId)) {
                    return;
                }

                throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, $error->getMessage());
            }

            if ($stream->reset) {
                return;
            }

            $this->sendStreamResetFrame($streamId, ErrorCode::PROTOCOL_ERROR);

            return;
        }

        $increment = $decoded['increment'];

        if ($streamId === 0) {
            if ($this->connectionSendWindow + $increment > self::MAX_WINDOW) {
                throw new Http2TransportException(ErrorCode::FLOW_CONTROL_ERROR, 'Connection send window overflow');
            }

            $this->connectionSendWindow += $increment;
            $this->stats['window_updates_received']++;
            $this->flushData();
            $this->flush();

            return;
        }

        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            if ($this->isPreviouslyOpenedStreamId($streamId)) {
                return;
            }

            throw new Http2TransportException(ErrorCode::PROTOCOL_ERROR, 'WINDOW_UPDATE on idle HTTP/2 stream');
        }

        $this->stats['window_updates_received']++;

        if ($stream->reset) {
            return;
        }

        if ($stream->sendWindow + $increment > self::MAX_WINDOW) {
            $this->sendStreamResetFrame($streamId, ErrorCode::FLOW_CONTROL_ERROR);

            return;
        }

        $stream->sendWindow += $increment;
        $this->flushData();
        $this->flush();
    }

    private function addConnectionCredit(int $bytes): void
    {
        if ($bytes <= 0 || $this->closed) {
            return;
        }

        $this->connectionPendingReceiveCredit += $bytes;
        $threshold = \intdiv(self::DEFAULT_WINDOW, 2);

        if ($this->connectionPendingReceiveCredit < $threshold && $this->connectionReceiveWindow > $threshold) {
            return;
        }

        $increment = $this->connectionPendingReceiveCredit;
        $this->connectionPendingReceiveCredit = 0;
        $this->connectionReceiveWindow += $increment;
        $this->queueFrame(WindowUpdate::encode(0, $increment));
        $this->stats['window_updates_sent']++;
    }

    private function addStreamCredit(Http2StreamState $stream, int $bytes): void
    {
        if ($bytes <= 0 || $stream->reset || $this->closed) {
            return;
        }

        $stream->pendingReceiveCredit += $bytes;
        $threshold = \max(1, \intdiv($this->localSettings->initialWindowSize, 2));

        if ($stream->pendingReceiveCredit < $threshold && $stream->receiveWindow > $threshold) {
            return;
        }

        $increment = $stream->pendingReceiveCredit;
        $stream->pendingReceiveCredit = 0;
        $stream->receiveWindow += $increment;
        $this->queueFrame(WindowUpdate::encode($stream->id, $increment));
        $this->stats['window_updates_sent']++;
    }

    private function flushData(): void
    {
        if ($this->closed) {
            return;
        }

        $streams = $this->streams;
        \ksort($streams);

        foreach ($streams as $stream) {
            $this->flushStreamData($stream);
        }
    }

    private function flushStreamData(Http2StreamState $stream): void
    {
        if ($stream->reset || $stream->endStreamSent) {
            return;
        }

        while (!$stream->endStreamSent && $stream->sendBuffer !== '') {
            $available = \min(
                $this->peerSettings->maxFrameSize,
                $this->connectionSendWindow,
                $stream->sendWindow,
                \strlen($stream->sendBuffer),
            );

            if ($available <= 0) {
                break;
            }

            $chunk = \substr($stream->sendBuffer, 0, $available);
            $stream->sendBuffer = \substr($stream->sendBuffer, $available);
            $endStream = $stream->sendBuffer === '' && $stream->finQueued;
            $this->queueFrame(Frame::data($stream->id, $chunk, $endStream));
            $this->stats['data_frames_sent']++;
            $this->stats['data_payload_bytes_sent'] += $available;
            $this->connectionSendWindow -= $available;
            $stream->sendWindow -= $available;

            if ($endStream) {
                $stream->finQueued = false;
                $stream->endStreamSent = true;
            }
        }

        if (!$stream->endStreamSent && $stream->sendBuffer === '' && $stream->finQueued) {
            $this->queueFrame(Frame::data($stream->id, '', true));
            $this->stats['data_frames_sent']++;
            $stream->finQueued = false;
            $stream->endStreamSent = true;
        }

        if ($stream->endStreamReceived && $stream->sendBuffer === '') {
            $this->maybeCleanupStream($stream->id);
        }
    }

    private function createStream(int $streamId, bool $localInitiated): Http2StreamState
    {
        $stream = new Http2StreamState(
            $streamId,
            $this->peerSettings->initialWindowSize,
            $this->localSettings->initialWindowSize,
            $localInitiated,
        );
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    private function activeLocalStreamCount(): int
    {
        $count = 0;

        foreach ($this->streams as $stream) {
            if ($stream->localInitiated) {
                $count++;
            }
        }

        return $count;
    }

    private function activePeerStreamCount(): int
    {
        $count = 0;

        foreach ($this->streams as $stream) {
            if (!$stream->localInitiated) {
                $count++;
            }
        }

        return $count;
    }

    private function isPreviouslyOpenedStreamId(int $streamId): bool
    {
        if ($this->isServer) {
            return ($streamId % 2) === 1 && $streamId <= $this->lastClientStreamId;
        }

        return ($streamId % 2) === 1 && $streamId < $this->nextClientStreamId;
    }

    private function setPriority(int $streamId, int $dependency, int $weight): void
    {
        if (!isset($this->priorities[$streamId]) && \count($this->priorities) >= self::MAX_PRIORITY_ENTRIES) {
            $oldest = \array_key_first($this->priorities);
            unset($this->priorities[$oldest]);
        }

        $this->priorities[$streamId] = [
            'dependency' => $dependency,
            'weight' => $weight,
        ];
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
        if (!isset($this->streams[$streamId])) {
            $this->queueResetFrame($streamId, $errorCode);

            return;
        }

        $this->sendStreamResetFrame($streamId, $errorCode);
    }

    private function sendStreamResetFrame(int $streamId, ErrorCode $errorCode): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null || $stream->reset) {
            return;
        }

        $stream->reset = true;
        $stream->endStreamSent = true;
        $stream->endStreamReceived = true;
        $stream->sendBuffer = '';
        $stream->finQueued = false;
        $this->queueResetFrame($streamId, $errorCode);
        $this->notifyReset($streamId, $errorCode->value);
        $this->removeStream($streamId);
    }

    private function removeStream(int $streamId): void
    {
        if (!isset($this->streams[$streamId])) {
            return;
        }

        unset($this->streams[$streamId], $this->priorities[$streamId]);

        if (isset($this->unackedReceiveBytes[$streamId])) {
            $bytes = $this->unackedReceiveBytes[$streamId];
            unset($this->unackedReceiveBytes[$streamId]);
            $this->addConnectionCredit($bytes);
        }

        if ($this->streamClosedListener !== null) {
            ($this->streamClosedListener)($streamId);
        }
    }

    private function maybeCleanupStream(int $streamId): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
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
        return $this->isServer ? $this->lastClientStreamId : 0;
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
        $this->pendingHeadersStreamId = null;
        $this->pendingHeadersBlock = '';
        $this->pendingHeadersEndStream = false;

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
        $this->streams = [];
        $this->priorities = [];
        $this->unackedReceiveBytes = [];
        $this->pendingHeadersStreamId = null;
        $this->pendingHeadersBlock = '';
        $this->pendingHeadersEndStream = false;
        $this->pendingContinuationFrames = 0;
        $this->transport->close();
        $this->notifyClosed();
    }

    private function notifyClosed(): void
    {
        if ($this->closeListener !== null) {
            $listener = $this->closeListener;
            $this->closeListener = null;
            $listener();
        }
    }
}
