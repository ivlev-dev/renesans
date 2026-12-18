<?php

declare(strict_types=1);

namespace Renesans\Http2;

use InvalidArgumentException;
use Renesans\Http2\Exception\FrameSizeException;

final class FrameParser
{
    private string $buffer = '';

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
        if ($data === '') {
            return [];
        }
        $buffer = $this->buffer === '' ? $data : $this->buffer . $data;
        $total = \strlen($buffer);
        $pos = 0;
        $frames = [];

        while ($total - $pos >= FrameCodec::HEADER_SIZE) {
            $length = (\ord($buffer[$pos]) << 16)
                | (\ord($buffer[$pos + 1]) << 8)
                | \ord($buffer[$pos + 2]);
            if ($length > $this->maxFrameSize) {
                $this->buffer = $buffer;

                throw new FrameSizeException(
                    \sprintf('Frame payload length %d exceeds max frame size %d', $length, $this->maxFrameSize),
                );
            }
            $end = $pos + FrameCodec::HEADER_SIZE + $length;
            if ($end > $total) {
                break;
            }
            $frames[] = new Frame(
                \ord($buffer[$pos + 3]),
                \ord($buffer[$pos + 4]),
                ((\ord($buffer[$pos + 5]) << 24)
                    | (\ord($buffer[$pos + 6]) << 16)
                    | (\ord($buffer[$pos + 7]) << 8)
                    | \ord($buffer[$pos + 8])) & Frame::MAX_STREAM_ID,
                $length === 0 ? '' : \substr($buffer, $pos + FrameCodec::HEADER_SIZE, $length),
            );
            $pos = $end;
        }

        if ($pos === 0) {
            $this->buffer = $buffer;
        } elseif ($pos === $total) {
            $this->buffer = '';
        } else {
            $this->buffer = \substr($buffer, $pos);
        }

        return $frames;
    }

    /**
     * @param callable(int, int, int, string): bool $onFrame
     */
    public function parse(string $data, callable $onFrame): void
    {
        if ($data === '') {
            return;
        }
        $buffer = $this->buffer === '' ? $data : $this->buffer . $data;
        $total = \strlen($buffer);
        $pos = 0;

        while ($total - $pos >= FrameCodec::HEADER_SIZE) {
            $length = (\ord($buffer[$pos]) << 16)
                | (\ord($buffer[$pos + 1]) << 8)
                | \ord($buffer[$pos + 2]);
            if ($length > $this->maxFrameSize) {
                $this->buffer = $buffer;

                throw new FrameSizeException(
                    \sprintf('Frame payload length %d exceeds max frame size %d', $length, $this->maxFrameSize),
                );
            }
            $end = $pos + FrameCodec::HEADER_SIZE + $length;
            if ($end > $total) {
                break;
            }
            $continue = $onFrame(
                \ord($buffer[$pos + 3]),
                \ord($buffer[$pos + 4]),
                ((\ord($buffer[$pos + 5]) << 24)
                    | (\ord($buffer[$pos + 6]) << 16)
                    | (\ord($buffer[$pos + 7]) << 8)
                    | \ord($buffer[$pos + 8])) & Frame::MAX_STREAM_ID,
                $length === 0 ? '' : \substr($buffer, $pos + FrameCodec::HEADER_SIZE, $length),
            );
            $pos = $end;
            if ($continue === false) {
                break;
            }
        }

        if ($pos === 0) {
            $this->buffer = $buffer;
        } elseif ($pos === $total) {
            $this->buffer = '';
        } else {
            $this->buffer = \substr($buffer, $pos);
        }
    }

    public function getBufferedBytes(): int
    {
        return \strlen($this->buffer);
    }

    public function hasBufferedData(): bool
    {
        return $this->buffer !== '';
    }

    public function reset(): void
    {
        $this->buffer = '';
    }
}
