<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;

/**
 * Shared HEADERS / PUSH_PROMISE + CONTINUATION assembly with padding/priority
 * stripping and hardened size / continuation limits.
 */
final class HeaderBlockAssembler
{
    private ?int $pendingStreamId = null;

    /** @var list<string> */
    private array $pendingChunks = [];

    private int $pendingLength = 0;

    private bool $pendingEndStream = false;

    private HeaderBlockType $pendingType = HeaderBlockType::Headers;

    private ?int $pendingPromisedStreamId = null;

    private int $pendingContinuationFrames = 0;

    /** @var array{dependency: int, weight: int, exclusive: bool}|null */
    private ?array $lastPriority = null;

    public function __construct(
        private readonly int $maxContinuationFrames = 32,
    ) {
        if ($maxContinuationFrames < 0) {
            throw new \InvalidArgumentException('maxContinuationFrames must not be negative');
        }
    }

    public function pendingStreamId(): ?int
    {
        return $this->pendingStreamId;
    }

    public function pendingType(): ?HeaderBlockType
    {
        return $this->pendingStreamId === null ? null : $this->pendingType;
    }

    public function pendingPromisedStreamId(): ?int
    {
        return $this->pendingPromisedStreamId;
    }

    public function pendingContinuationFrames(): int
    {
        return $this->pendingContinuationFrames;
    }

    public function hasPending(): bool
    {
        return $this->pendingStreamId !== null;
    }

    /**
     * @return array{dependency: int, weight: int, exclusive: bool}|null
     */
    public function lastPriority(): ?array
    {
        return $this->lastPriority;
    }

    /**
     * @return array{streamId: int, block: string, endStream: bool}|null
     */
    public function start(Frame $frame, int $maxHeaderBytes): ?array
    {
        $block = '';
        $endStream = false;

        if (!$this->startFlat($frame->streamId, $frame->flags, $frame->payload, $maxHeaderBytes, $block, $endStream)) {
            return null;
        }

        return [
            'streamId' => $frame->streamId,
            'block' => $block ?? '',
            'endStream' => $endStream,
        ];
    }

    public function startFlat(
        int $streamId,
        int $flags,
        string $payload,
        int $maxHeaderBytes,
        ?string &$block,
        bool &$endStream,
    ): bool {
        if ($this->pendingStreamId !== null) {
            throw ConnectionError::connection(
                ErrorCode::PROTOCOL_ERROR,
                'Header block start while a continuation block is pending',
            );
        }

        $this->lastPriority = null;
        $length = \strlen($payload);
        $offset = 0;
        $padding = 0;

        if (($flags & Flags::PADDED) !== 0) {
            if ($length < 1) {
                throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Missing padding length');
            }

            $padding = \ord($payload[0]);
            $offset = 1;
        }

        if (($flags & Flags::PRIORITY) !== 0) {
            if ($length - $offset < 5) {
                throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Truncated priority fields');
            }

            $this->lastPriority = FrameValidator::decodePriorityPayload(
                \substr($payload, $offset, 5),
                $streamId,
            );
            $offset += 5;
        }

        if ($padding > $length - $offset) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Invalid HEADERS padding');
        }

        if ($offset === 0) {
            $fragment = $payload;
        } elseif ($padding === 0) {
            $fragment = \substr($payload, $offset);
        } else {
            $fragment = \substr($payload, $offset, $length - $offset - $padding);
        }

        if (\strlen($fragment) > $maxHeaderBytes) {
            throw ConnectionError::connection(ErrorCode::ENHANCE_YOUR_CALM, 'Header block is too large');
        }

        $endStream = ($flags & Flags::END_STREAM) !== 0;

        if (($flags & Flags::END_HEADERS) !== 0) {
            $block = $fragment;

            return true;
        }

        $this->pendingStreamId = $streamId;
        $this->pendingChunks = [$fragment];
        $this->pendingLength = \strlen($fragment);
        $this->pendingEndStream = $endStream;
        $this->pendingType = HeaderBlockType::Headers;
        $this->pendingPromisedStreamId = null;
        $this->pendingContinuationFrames = 0;
        $block = null;

        return false;
    }

    /**
     * @return array{streamId: int, block: string, endStream: bool}|null
     */
    public function append(Frame $frame, int $maxHeaderBytes): ?array
    {
        $block = '';
        $endStream = false;
        $streamId = $this->appendFlat($frame->flags, $frame->payload, $maxHeaderBytes, $block, $endStream);

        if ($streamId === null) {
            return null;
        }

        return [
            'streamId' => $streamId,
            'block' => $block ?? '',
            'endStream' => $endStream,
        ];
    }

    public function appendFlat(
        int $flags,
        string $payload,
        int $maxHeaderBytes,
        ?string &$block,
        bool &$endStream,
    ): ?int {
        if ($this->pendingStreamId === null) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Unexpected CONTINUATION frame');
        }

        $this->pendingContinuationFrames++;

        if ($this->pendingContinuationFrames > $this->maxContinuationFrames) {
            throw ConnectionError::connection(ErrorCode::ENHANCE_YOUR_CALM, 'Too many CONTINUATION frames');
        }

        $length = $this->pendingLength + \strlen($payload);

        if ($length > $maxHeaderBytes) {
            throw ConnectionError::connection(ErrorCode::ENHANCE_YOUR_CALM, 'Header block is too large');
        }

        $this->pendingChunks[] = $payload;
        $this->pendingLength = $length;

        if (($flags & Flags::END_HEADERS) === 0) {
            $block = null;

            return null;
        }

        $block = \count($this->pendingChunks) === 1 ? $this->pendingChunks[0] : \implode('', $this->pendingChunks);
        $streamId = $this->pendingStreamId;
        $endStream = $this->pendingEndStream;
        $this->pendingStreamId = null;
        $this->pendingChunks = [];
        $this->pendingLength = 0;
        $this->pendingEndStream = false;
        $this->pendingType = HeaderBlockType::Headers;
        $this->pendingPromisedStreamId = null;
        $this->pendingContinuationFrames = 0;

        return $streamId;
    }

    public function startPushPromise(
        int $streamId,
        int $flags,
        string $payload,
        int $maxHeaderBytes,
        ?string &$block,
        int &$promisedStreamId,
    ): bool {
        if ($this->pendingStreamId !== null) {
            throw ConnectionError::connection(
                ErrorCode::PROTOCOL_ERROR,
                'Header block start while a continuation block is pending',
            );
        }

        $this->lastPriority = null;

        if (($flags & Flags::PADDED) !== 0) {
            if ($payload === '') {
                throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Missing PUSH_PROMISE padding length');
            }

            $padding = \ord($payload[0]);
            $payload = \substr($payload, 1);

            if ($padding > \strlen($payload)) {
                throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Invalid PUSH_PROMISE padding');
            }

            if ($padding > 0) {
                $payload = \substr($payload, 0, \strlen($payload) - $padding);
            }
        }

        if (\strlen($payload) < 4) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'PUSH_PROMISE promised stream ID is missing');
        }

        $unpacked = \unpack('Nid', \substr($payload, 0, 4));

        if ($unpacked === false) {
            throw ConnectionError::connection(
                ErrorCode::PROTOCOL_ERROR,
                'Unable to decode PUSH_PROMISE promised stream ID',
            );
        }

        $promisedStreamId = ((int) $unpacked['id']) & Frame::MAX_STREAM_ID;

        if ($promisedStreamId <= 0 || ($promisedStreamId % 2) !== 0) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Invalid PUSH_PROMISE promised stream ID');
        }

        $blockFragment = \substr($payload, 4);

        if (\strlen($blockFragment) > $maxHeaderBytes) {
            throw ConnectionError::connection(ErrorCode::ENHANCE_YOUR_CALM, 'Pushed request header size limit exceeded');
        }

        if (($flags & Flags::END_HEADERS) !== 0) {
            $block = $blockFragment;

            return true;
        }

        $this->pendingStreamId = $streamId;
        $this->pendingChunks = [$blockFragment];
        $this->pendingLength = \strlen($blockFragment);
        $this->pendingEndStream = false;
        $this->pendingType = HeaderBlockType::PushPromise;
        $this->pendingPromisedStreamId = $promisedStreamId;
        $this->pendingContinuationFrames = 0;
        $block = null;

        return false;
    }

    public function startFrame(Frame $frame, int $maxHeaderBytes): ?HeaderBlock
    {
        if ($frame->is(FrameType::HEADERS)) {
            $block = '';
            $endStream = false;

            if (!$this->startFlat($frame->streamId, $frame->flags, $frame->payload, $maxHeaderBytes, $block, $endStream)) {
                return null;
            }

            return new HeaderBlock($frame->streamId, $block ?? '', $endStream);
        }

        if ($frame->is(FrameType::PUSH_PROMISE)) {
            $block = '';
            $promisedStreamId = 0;

            if (
                !$this->startPushPromise(
                    $frame->streamId,
                    $frame->flags,
                    $frame->payload,
                    $maxHeaderBytes,
                    $block,
                    $promisedStreamId,
                )
            ) {
                return null;
            }

            return new HeaderBlock(
                $frame->streamId,
                $block ?? '',
                false,
                HeaderBlockType::PushPromise,
                $promisedStreamId,
            );
        }

        throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Expected HEADERS or PUSH_PROMISE frame');
    }

    public function appendFrame(Frame $frame, int $maxHeaderBytes): ?HeaderBlock
    {
        if ($this->pendingStreamId === null) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Unexpected CONTINUATION frame');
        }

        if (!$frame->is(FrameType::CONTINUATION) || $frame->streamId !== $this->pendingStreamId) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Expected CONTINUATION frame');
        }

        $type = $this->pendingType;
        $promisedStreamId = $this->pendingPromisedStreamId;
        $block = '';
        $endStream = false;
        $streamId = $this->appendFlat($frame->flags, $frame->payload, $maxHeaderBytes, $block, $endStream);

        if ($streamId === null) {
            return null;
        }

        if ($type === HeaderBlockType::PushPromise) {
            return new HeaderBlock(
                $streamId,
                $block ?? '',
                false,
                HeaderBlockType::PushPromise,
                $promisedStreamId ?? 0,
            );
        }

        return new HeaderBlock($streamId, $block ?? '', $endStream);
    }

    public function reset(): void
    {
        $this->pendingStreamId = null;
        $this->pendingChunks = [];
        $this->pendingLength = 0;
        $this->pendingEndStream = false;
        $this->pendingType = HeaderBlockType::Headers;
        $this->pendingPromisedStreamId = null;
        $this->pendingContinuationFrames = 0;
        $this->lastPriority = null;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function fitsHeaderListLimits(array $headers, int $maxCount, int $maxBytes): bool
    {
        return HeaderValidator::fitsHeaderListLimits($headers, $maxCount, $maxBytes);
    }
}
