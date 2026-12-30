<?php

declare(strict_types=1);

namespace Renesans\Http2;

use InvalidArgumentException;
use Renesans\Http2\Exception\FrameSizeException;

final class FrameParser
{
    private string $header = '';

    private int $remaining = 0;

    private int $frameType = 0;

    private int $frameFlags = 0;

    private int $frameStreamId = 0;

    /** @var list<string> */
    private array $payloadChunks = [];

    private int $payloadLength = 0;

    private string $pendingInput = '';

    public function __construct(
        private readonly int $maxFrameSize = FrameCodec::DEFAULT_MAX_FRAME_SIZE,
    ) {
        if ($maxFrameSize < 0 || $maxFrameSize > FrameCodec::MAX_FRAME_SIZE) {
            throw new InvalidArgumentException('Max frame size must be in range 0..16777215');
        }
    }

    /**
     * @return list<Frame>
     */
    public function push(string $data): array
    {
        if ($data === '' && $this->pendingInput === '') {
            return [];
        }

        if ($this->pendingInput !== '') {
            $data = $this->pendingInput . $data;
            $this->pendingInput = '';
        }

        $total = \strlen($data);
        $offset = 0;
        $frames = [];

        while ($offset < $total) {
            if ($this->remaining > 0) {
                $take = \min($this->remaining, $total - $offset);

                $chunk = \substr($data, $offset, $take);
                $this->payloadChunks[] = $chunk;
                $this->payloadLength += $take;

                $offset += $take;
                $this->remaining -= $take;

                if ($this->remaining > 0) {
                    break;
                }

                $payload = \count($this->payloadChunks) === 1
                    ? $this->payloadChunks[0]
                    : \implode('', $this->payloadChunks);
                $this->payloadChunks = [];
                $this->payloadLength = 0;
                $frames[] = new Frame(
                    $this->frameType,
                    $this->frameFlags,
                    $this->frameStreamId,
                    $payload,
                );

                continue;
            }

            $need = FrameCodec::HEADER_SIZE - \strlen($this->header);
            $take = \min($need, $total - $offset);

            if ($this->header === '' && $take === FrameCodec::HEADER_SIZE) {
                $header = \substr($data, $offset, FrameCodec::HEADER_SIZE);
            } else {
                $this->header .= \substr($data, $offset, $take);

                if (\strlen($this->header) < FrameCodec::HEADER_SIZE) {
                    break;
                }

                $header = $this->header;
                $this->header = '';
            }

            $offset += $take;
            $length = (\ord($header[0]) << 16)
                | (\ord($header[1]) << 8)
                | \ord($header[2]);

            if ($length > $this->maxFrameSize) {
                $this->header = $header;

                throw new FrameSizeException(
                    \sprintf('Frame payload length %d exceeds max frame size %d', $length, $this->maxFrameSize),
                );
            }

            $type = \ord($header[3]);
            $flags = \ord($header[4]);
            $streamId = ((\ord($header[5]) << 24)
                | (\ord($header[6]) << 16)
                | (\ord($header[7]) << 8)
                | \ord($header[8])) & Frame::MAX_STREAM_ID;

            if ($length === 0) {
                $frames[] = new Frame($type, $flags, $streamId, '');

                continue;
            }

            $this->frameType = $type;
            $this->frameFlags = $flags;
            $this->frameStreamId = $streamId;
            $this->payloadChunks = [];
            $this->payloadLength = 0;
            $this->remaining = $length;
        }

        return $frames;
    }

    /**
     * @param callable(int, int, int, string): bool $onFrame
     */
    public function parse(string $data, callable $onFrame): void
    {
        if ($data === '' && $this->pendingInput === '') {
            return;
        }

        if ($this->pendingInput !== '') {
            $data = $this->pendingInput . $data;
            $this->pendingInput = '';
        }

        $total = \strlen($data);
        $offset = 0;

        while ($offset < $total) {
            if ($this->remaining > 0) {
                $take = \min($this->remaining, $total - $offset);

                $this->payloadChunks[] = \substr($data, $offset, $take);
                $this->payloadLength += $take;

                $offset += $take;
                $this->remaining -= $take;

                if ($this->remaining > 0) {
                    break;
                }

                $payload = \count($this->payloadChunks) === 1
                    ? $this->payloadChunks[0]
                    : \implode('', $this->payloadChunks);
                $this->payloadChunks = [];
                $this->payloadLength = 0;
                $continue = $onFrame($this->frameType, $this->frameFlags, $this->frameStreamId, $payload);

                if ($continue === false) {
                    if ($offset < $total) {
                        $this->pendingInput .= \substr($data, $offset);
                    }

                    break;
                }

                continue;
            }

            $need = FrameCodec::HEADER_SIZE - \strlen($this->header);
            $take = \min($need, $total - $offset);

            if ($this->header === '' && $take === FrameCodec::HEADER_SIZE) {
                $header = \substr($data, $offset, FrameCodec::HEADER_SIZE);
            } else {
                $this->header .= \substr($data, $offset, $take);

                if (\strlen($this->header) < FrameCodec::HEADER_SIZE) {
                    break;
                }

                $header = $this->header;
                $this->header = '';
            }

            $offset += $take;
            $length = (\ord($header[0]) << 16)
                | (\ord($header[1]) << 8)
                | \ord($header[2]);

            if ($length > $this->maxFrameSize) {
                $this->header = $header;

                throw new FrameSizeException(
                    \sprintf('Frame payload length %d exceeds max frame size %d', $length, $this->maxFrameSize),
                );
            }

            $type = \ord($header[3]);
            $flags = \ord($header[4]);
            $streamId = ((\ord($header[5]) << 24)
                | (\ord($header[6]) << 16)
                | (\ord($header[7]) << 8)
                | \ord($header[8])) & Frame::MAX_STREAM_ID;

            if ($length === 0) {
                $continue = $onFrame($type, $flags, $streamId, '');

                if ($continue === false) {
                    if ($offset < $total) {
                        $this->pendingInput .= \substr($data, $offset);
                    }

                    break;
                }

                continue;
            }

            $this->frameType = $type;
            $this->frameFlags = $flags;
            $this->frameStreamId = $streamId;
            $this->payloadChunks = [];
            $this->payloadLength = 0;
            $this->remaining = $length;
        }
    }

    public function getBufferedBytes(): int
    {
        return (\strlen($this->header)
            + $this->payloadLength
            + \strlen($this->pendingInput))
            + ($this->remaining > 0 ? FrameCodec::HEADER_SIZE : 0);
    }

    public function hasBufferedData(): bool
    {
        return $this->header !== ''
            || $this->payloadChunks !== []
            || $this->pendingInput !== ''
            || $this->remaining > 0;
    }

    public function reset(): void
    {
        $this->header = '';
        $this->remaining = 0;
        $this->frameType = 0;
        $this->frameFlags = 0;
        $this->frameStreamId = 0;
        $this->payloadChunks = [];
        $this->payloadLength = 0;
        $this->pendingInput = '';
    }
}
