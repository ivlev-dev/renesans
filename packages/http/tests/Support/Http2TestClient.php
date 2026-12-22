<?php

declare(strict_types=1);

namespace Renesans\Http\Tests\Support;

use Renesans\Http\Tests\TestHttpClient;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\RstStream;
use Renesans\Http2\WindowUpdate;
use RuntimeException;

final class Http2TestClient
{
    private HpackEncoder $encoder;

    private HpackDecoder $decoder;

    private int $nextStreamId = 1;

    /** @var list<Frame> */
    private array $pendingFrames = [];

    /** @var array<int, array{status: int, headers: array<string, list<string>>, body: string}> */
    private array $inflight = [];

    /** @var array<int, Http2Response> */
    private array $ready = [];

    /** @var array<int, int> */
    private array $resetCodes = [];

    /**
     * @var array<int, array{
     *     parentStreamId: int,
     *     headers: array<string, list<string>>,
     *     pairs: list<array{0: string, 1: string}>,
     *     pseudo: array<string, string>,
     *     flags: int,
     *     continuationCount: int
     * }>
     */
    private array $pushPromises = [];

    private ?int $pendingHeaderStreamId = null;

    private ?int $pendingPromisedStreamId = null;

    private string $pendingHeaderBlock = '';

    private bool $pendingHeaderEndStream = false;

    private int $pendingPushFlags = 0;

    private int $pendingPushContinuations = 0;

    public function __construct(
        private readonly TestHttpClient $transport,
        private readonly string $authority,
    ) {
        $this->encoder = new HpackEncoder();
        $this->decoder = new HpackDecoder();
    }

    public function getTransport(): TestHttpClient
    {
        return $this->transport;
    }

    public function nextStreamId(): int
    {
        $streamId = $this->nextStreamId;
        $this->nextStreamId += 2;

        return $streamId;
    }

    public function open(bool $sendPreface = true, ?Frame $settingsFrame = null): void
    {
        if ($sendPreface) {
            $settings = $settingsFrame ?? Frame::settings('');
            $this->transport->write(ConnectionPreface::BYTES . FrameCodec::encode($settings));
        }

        while (true) {
            $frame = $this->readFrame();

            if ($frame->is(FrameType::SETTINGS) && !$frame->hasFlag(Flags::ACK)) {
                $this->sendFrame(Frame::settings('', true));

                return;
            }

            $this->pendingFrames[] = $frame;
        }
    }

    public function sendFrame(Frame $frame): void
    {
        $this->transport->write(FrameCodec::encode($frame));
    }

    public function sendRstStream(int $streamId, ErrorCode|int $errorCode = ErrorCode::CANCEL): void
    {
        $this->sendFrame(RstStream::encode($streamId, $errorCode));
    }

    public function readFrame(): Frame
    {
        if ($this->pendingFrames !== []) {
            return \array_shift($this->pendingFrames);
        }

        $headerBytes = $this->transport->readBytes(FrameCodec::HEADER_SIZE);
        $header = FrameCodec::decodeHeader($headerBytes);
        $payload = $header['length'] > 0 ? $this->transport->readBytes($header['length']) : '';

        return new Frame($header['type'], $header['flags'], $header['streamId'], $payload);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function decodeHeaderBlock(string $block): array
    {
        return $this->decoder->decode($block);
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     */
    public function encodeHeaderBlock(array $pairs): string
    {
        return $this->encoder->encode($pairs);
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     */
    public function sendHeaders(int $streamId, array $pairs, bool $endStream = true): void
    {
        $block = $this->encoder->encode($pairs);
        $maxFrameSize = FrameCodec::DEFAULT_MAX_FRAME_SIZE;
        $blockLength = \strlen($block);
        $offset = 0;
        $endStreamFlag = $endStream ? Flags::END_STREAM : 0;

        if ($blockLength === 0) {
            $this->sendFrame(new Frame(
                FrameType::HEADERS->value,
                Flags::END_HEADERS | $endStreamFlag,
                $streamId,
                '',
            ));

            return;
        }

        $firstLength = \min($blockLength, $maxFrameSize);
        $first = \substr($block, 0, $firstLength);
        $offset = $firstLength;
        $flags = $endStreamFlag | ($offset >= $blockLength ? Flags::END_HEADERS : 0);
        $this->sendFrame(new Frame(FrameType::HEADERS->value, $flags, $streamId, $first));

        while ($offset < $blockLength) {
            $chunk = \substr($block, $offset, $maxFrameSize);
            $offset += \strlen($chunk);
            $flags = $offset >= $blockLength ? Flags::END_HEADERS : 0;
            $this->sendFrame(new Frame(FrameType::CONTINUATION->value, $flags, $streamId, $chunk));
        }
    }

    /**
     * @param array<string, mixed> $headers
     */
    public function sendRequest(
        int $streamId,
        string $method,
        string $path,
        array $headers = [],
        string $body = '',
        bool $endStream = true,
        string $scheme = 'http',
    ): void {
        $pairs = [
            [':method', $method],
            [':scheme', $scheme],
            [':authority', $this->authority],
            [':path', $path],
        ];

        foreach ($headers as $name => $values) {
            foreach ((array) $values as $value) {
                $pairs[] = [strtolower((string) $name), (string) $value];
            }
        }

        $headersEndStream = $endStream && $body === '';
        $this->sendHeaders($streamId, $pairs, $headersEndStream);

        if ($body !== '') {
            $this->sendData($streamId, $body, $endStream);
        }
    }

    public function sendData(int $streamId, string $data, bool $endStream = true): void
    {
        if ($data === '') {
            if ($endStream) {
                $this->sendFrame(Frame::data($streamId, '', true));
            }

            return;
        }

        $maxFrameSize = FrameCodec::DEFAULT_MAX_FRAME_SIZE;
        $length = \strlen($data);
        $offset = 0;

        while ($offset < $length) {
            $chunk = \substr($data, $offset, $maxFrameSize);
            $offset += \strlen($chunk);
            $isLast = $offset >= $length;
            $this->sendFrame(Frame::data($streamId, $chunk, $endStream && $isLast));
        }
    }

    public function sendWindowUpdate(int $streamId, int $increment): void
    {
        $this->sendFrame(WindowUpdate::encode($streamId, $increment));
    }

    public function getResetCode(int $streamId): ?int
    {
        return $this->resetCodes[$streamId] ?? null;
    }

    /**
     * @return array<int, array{
     *     parentStreamId: int,
     *     headers: array<string, list<string>>,
     *     pairs: list<array{0: string, 1: string}>,
     *     pseudo: array<string, string>,
     *     flags: int,
     *     continuationCount: int
     * }>
     */
    public function getPushPromises(): array
    {
        return $this->pushPromises;
    }

    /**
     * @return array<int, array{
     *     parentStreamId: int,
     *     headers: array<string, list<string>>,
     *     pairs: list<array{0: string, 1: string}>,
     *     pseudo: array<string, string>,
     *     flags: int,
     *     continuationCount: int
     * }>
     */
    public function waitForPushPromises(int $count, bool $autoWindowUpdate = true): array
    {
        while (\count($this->pushPromises) < $count) {
            $this->processFrame($autoWindowUpdate);
        }

        return $this->pushPromises;
    }

    public function readTrackedFrame(bool $autoWindowUpdate = true): Frame
    {
        return $this->processFrame($autoWindowUpdate);
    }

    public function readResponse(int $streamId, bool $autoWindowUpdate = true): Http2Response
    {
        return $this->readResponses([$streamId], $autoWindowUpdate)[$streamId];
    }

    /**
     * @param list<int> $streamIds
     * @return array<int, Http2Response>
     */
    public function readResponses(array $streamIds, bool $autoWindowUpdate = true): array
    {
        $targets = [];

        foreach ($streamIds as $streamId) {
            $targets[$streamId] = true;
        }

        $ordered = [];

        foreach ($streamIds as $streamId) {
            if (isset($this->ready[$streamId])) {
                $ordered[$streamId] = $this->ready[$streamId];
                unset($this->ready[$streamId]);
                continue;
            }

            if (isset($this->resetCodes[$streamId])) {
                throw new RuntimeException('Stream reset with error code ' . $this->resetCodes[$streamId]);
            }
        }

        while (\count($ordered) < \count($targets)) {
            $this->processFrame($autoWindowUpdate);

            foreach ($streamIds as $streamId) {
                if (isset($ordered[$streamId])) {
                    continue;
                }

                if (isset($this->ready[$streamId])) {
                    $ordered[$streamId] = $this->ready[$streamId];
                    unset($this->ready[$streamId]);
                    continue;
                }

                if (isset($this->resetCodes[$streamId])) {
                    throw new RuntimeException('Stream reset with error code ' . $this->resetCodes[$streamId]);
                }
            }
        }

        $result = [];

        foreach ($streamIds as $streamId) {
            $result[$streamId] = $ordered[$streamId];
        }

        return $result;
    }

    private function processFrame(bool $autoWindowUpdate): Frame
    {
        $frame = $this->readFrame();
        $type = FrameType::tryFrom($frame->type);

        if ($this->pendingHeaderStreamId !== null) {
            if ($type !== FrameType::CONTINUATION || $frame->streamId !== $this->pendingHeaderStreamId) {
                throw new RuntimeException('Expected CONTINUATION frame');
            }

            $this->pendingHeaderBlock .= $frame->payload;

            if ($this->pendingPromisedStreamId !== null) {
                $this->pendingPushContinuations++;
            }

            if ($frame->hasFlag(Flags::END_HEADERS)) {
                $this->finishPendingHeaders();
            }

            return $frame;
        }

        if ($type === null) {
            return $frame;
        }

        if ($type === FrameType::SETTINGS) {
            if (!$frame->hasFlag(Flags::ACK)) {
                $this->sendFrame(Frame::settings('', true));
            }

            return $frame;
        }

        if ($type === FrameType::PING) {
            if (!$frame->hasFlag(Flags::ACK)) {
                $this->sendFrame(Frame::ping($frame->payload, true));
            }

            return $frame;
        }

        if ($type === FrameType::GOAWAY) {
            throw new RuntimeException('Server sent GOAWAY');
        }

        if ($type === FrameType::PUSH_PROMISE) {
            $payload = $frame->payload;
            $length = \strlen($payload);
            $offset = 0;
            $padding = 0;

            if ($frame->hasFlag(Flags::PADDED)) {
                if ($length < 1) {
                    throw new RuntimeException('Missing PUSH_PROMISE padding length');
                }

                $padding = \ord($payload[0]);
                $offset = 1;
            }

            if ($length - $offset < 4) {
                throw new RuntimeException('Truncated PUSH_PROMISE payload');
            }

            $decoded = \unpack('N', \substr($payload, $offset, 4));

            if ($decoded === false) {
                throw new RuntimeException('Unable to decode promised stream ID');
            }

            $promisedStreamId = $decoded[1] & Frame::MAX_STREAM_ID;
            $offset += 4;

            if ($padding > $length - $offset) {
                throw new RuntimeException('Invalid PUSH_PROMISE padding');
            }

            $fragment = \substr($payload, $offset, $length - $offset - $padding);

            if ($frame->hasFlag(Flags::END_HEADERS)) {
                $this->storePushPromise($frame->streamId, $promisedStreamId, $fragment, $frame->flags, 0);
            } else {
                $this->pendingHeaderStreamId = $frame->streamId;
                $this->pendingPromisedStreamId = $promisedStreamId;
                $this->pendingHeaderBlock = $fragment;
                $this->pendingHeaderEndStream = false;
                $this->pendingPushFlags = $frame->flags;
                $this->pendingPushContinuations = 0;
            }

            return $frame;
        }

        if ($type === FrameType::HEADERS) {
            $payload = $frame->payload;
            $length = \strlen($payload);
            $offset = 0;
            $padding = 0;

            if ($frame->hasFlag(Flags::PADDED)) {
                $padding = \ord($payload[0]);
                $offset = 1;
            }

            if ($frame->hasFlag(Flags::PRIORITY)) {
                $offset += 5;
            }

            $fragment = \substr($payload, $offset, $length - $offset - $padding);
            $endStream = $frame->hasFlag(Flags::END_STREAM);

            if ($frame->hasFlag(Flags::END_HEADERS)) {
                $this->storeHeaders($frame->streamId, $fragment, $endStream);
            } else {
                $this->pendingHeaderStreamId = $frame->streamId;
                $this->pendingPromisedStreamId = null;
                $this->pendingHeaderBlock = $fragment;
                $this->pendingHeaderEndStream = $endStream;
            }

            return $frame;
        }

        if ($type === FrameType::DATA) {
            $payload = $frame->payload;
            $length = \strlen($payload);
            $data = $payload;

            if ($frame->hasFlag(Flags::PADDED) && $length > 0) {
                $padding = \ord($payload[0]);
                $data = \substr($payload, 1, $length - 1 - $padding);
            }

            if ($autoWindowUpdate && $length > 0) {
                $this->sendWindowUpdate(0, $length);
                $this->sendWindowUpdate($frame->streamId, $length);
            }

            if (!isset($this->ready[$frame->streamId])) {
                if (!isset($this->inflight[$frame->streamId])) {
                    $this->inflight[$frame->streamId] = [
                        'status' => 0,
                        'headers' => [],
                        'body' => '',
                    ];
                }

                $this->inflight[$frame->streamId]['body'] .= $data;
            }

            if ($frame->hasFlag(Flags::END_STREAM)) {
                $this->finishStream($frame->streamId);
            }

            return $frame;
        }

        if ($type === FrameType::RST_STREAM) {
            $code = \strlen($frame->payload) === 4
                ? (\unpack('N', $frame->payload)[1] ?? 0)
                : 0;
            $this->resetCodes[$frame->streamId] = $code;

            return $frame;
        }

        return $frame;
    }

    private function finishPendingHeaders(): void
    {
        $streamId = $this->pendingHeaderStreamId;
        $promisedStreamId = $this->pendingPromisedStreamId;
        $block = $this->pendingHeaderBlock;
        $endStream = $this->pendingHeaderEndStream;
        $pushFlags = $this->pendingPushFlags;
        $pushContinuations = $this->pendingPushContinuations;
        $this->pendingHeaderStreamId = null;
        $this->pendingPromisedStreamId = null;
        $this->pendingHeaderBlock = '';
        $this->pendingHeaderEndStream = false;
        $this->pendingPushFlags = 0;
        $this->pendingPushContinuations = 0;

        if ($streamId === null) {
            return;
        }

        if ($promisedStreamId !== null) {
            $this->storePushPromise($streamId, $promisedStreamId, $block, $pushFlags, $pushContinuations);

            return;
        }

        $this->storeHeaders($streamId, $block, $endStream);
    }

    private function storePushPromise(
        int $parentStreamId,
        int $promisedStreamId,
        string $block,
        int $flags,
        int $continuationCount,
    ): void {
        $pairs = $this->decoder->decode($block);
        $headers = [];
        $pseudo = [];

        foreach ($pairs as [$name, $value]) {
            if (\str_starts_with($name, ':')) {
                $pseudo[$name] = $value;
                continue;
            }

            $headers[$name][] = $value;
        }

        $this->pushPromises[$promisedStreamId] = [
            'parentStreamId' => $parentStreamId,
            'headers' => $headers,
            'pairs' => $pairs,
            'pseudo' => $pseudo,
            'flags' => $flags,
            'continuationCount' => $continuationCount,
        ];
    }

    private function storeHeaders(int $streamId, string $block, bool $endStream): void
    {
        $pairs = $this->decoder->decode($block);
        $status = 0;
        $headers = [];

        foreach ($pairs as [$name, $value]) {
            if ($name === ':status') {
                $status = (int) $value;
                continue;
            }

            if (\str_starts_with($name, ':')) {
                continue;
            }

            $headers[$name][] = $value;
        }

        $existingBody = $this->inflight[$streamId]['body'] ?? '';
        $this->inflight[$streamId] = [
            'status' => $status,
            'headers' => $headers,
            'body' => $existingBody,
        ];

        if ($endStream) {
            $this->finishStream($streamId);
        }
    }

    private function finishStream(int $streamId): void
    {
        $data = $this->inflight[$streamId] ?? ['status' => 0, 'headers' => [], 'body' => ''];
        $this->ready[$streamId] = new Http2Response($data['status'], $data['headers'], $data['body']);
        unset($this->inflight[$streamId]);
    }
}
