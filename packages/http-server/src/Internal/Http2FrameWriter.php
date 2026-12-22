<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Renesans\Coroutine\Mutex;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Server\Connection;
use Renesans\Server\Exception\ConnectionClosedException;
use Throwable;

final class Http2FrameWriter
{
    private readonly Mutex $mutex;

    private int $peerMaxFrameSize;

    private string $pending = '';

    public function __construct(
        private readonly Connection $connection,
        int $peerMaxFrameSize = FrameCodec::DEFAULT_MAX_FRAME_SIZE,
    ) {
        $this->mutex = new Mutex();
        $this->peerMaxFrameSize = $peerMaxFrameSize;
    }

    public function setPeerMaxFrameSize(int $size): void
    {
        $this->peerMaxFrameSize = $size;
    }

    public function getPeerMaxFrameSize(): int
    {
        return $this->peerMaxFrameSize;
    }

    public function lockHeaders(): void
    {
        $this->mutex->lock();
        $this->pending = '';
    }

    public function unlockHeaders(): void
    {
        $pending = $this->pending;
        $this->pending = '';

        try {
            if ($pending !== '') {
                $this->connection->write($pending);
            }
        } catch (Throwable $error) {
            try {
                $this->mutex->unlock();
            } catch (Throwable) {
                // Best-effort unlock after write failure; the original error is rethrown.
            }

            throw $error;
        }

        try {
            $this->mutex->unlock();
        } catch (Throwable) {
            // Best-effort unlock; the write path has already completed.
        }
    }

    public function writeFrame(Frame $frame): void
    {
        $this->lockHeaders();

        try {
            $this->appendEncoded($frame->type, $frame->flags, $frame->streamId, $frame->payload);
        } finally {
            $this->unlockHeaders();
        }
    }

    public function writeDataFrame(int $streamId, int $flags, string $payload): void
    {
        $this->lockHeaders();

        try {
            $this->appendEncoded(FrameType::DATA->value, $flags, $streamId, $payload);
        } finally {
            $this->unlockHeaders();
        }
    }

    public function writeDataFrameLocked(int $streamId, int $flags, string $payload): void
    {
        $this->appendEncoded(FrameType::DATA->value, $flags, $streamId, $payload);
    }

    public function writeHeadersLocked(int $streamId, string $block, int $endStreamFlags): void
    {
        $length = \strlen($block);
        $maxFrameSize = $this->peerMaxFrameSize;

        if ($length <= $maxFrameSize) {
            $this->appendEncoded(
                FrameType::HEADERS->value,
                Flags::END_HEADERS | $endStreamFlags,
                $streamId,
                $block,
            );

            return;
        }

        $this->appendEncoded(
            FrameType::HEADERS->value,
            $endStreamFlags,
            $streamId,
            \substr($block, 0, $maxFrameSize),
        );
        $offset = $maxFrameSize;

        while ($offset < $length) {
            $remaining = $length - $offset;

            if ($remaining <= $maxFrameSize) {
                $this->appendEncoded(
                    FrameType::CONTINUATION->value,
                    Flags::END_HEADERS,
                    $streamId,
                    \substr($block, $offset, $remaining),
                );

                return;
            }

            $this->appendEncoded(
                FrameType::CONTINUATION->value,
                0,
                $streamId,
                \substr($block, $offset, $maxFrameSize),
            );
            $offset += $maxFrameSize;
        }
    }

    public function writePushPromiseLocked(int $parentStreamId, int $promisedStreamId, string $block): void
    {
        $maxFrameSize = $this->peerMaxFrameSize;
        $maxFirstFragment = $maxFrameSize - 4;
        $blockLength = \strlen($block);
        $prefix = \pack('N', $promisedStreamId);

        if ($blockLength <= $maxFirstFragment) {
            $this->appendEncoded(
                FrameType::PUSH_PROMISE->value,
                Flags::END_HEADERS,
                $parentStreamId,
                $prefix . $block,
            );

            return;
        }

        $this->appendEncoded(
            FrameType::PUSH_PROMISE->value,
            0,
            $parentStreamId,
            $prefix . \substr($block, 0, $maxFirstFragment),
        );
        $offset = $maxFirstFragment;

        while ($offset < $blockLength) {
            $remaining = $blockLength - $offset;

            if ($remaining <= $maxFrameSize) {
                $this->appendEncoded(
                    FrameType::CONTINUATION->value,
                    Flags::END_HEADERS,
                    $parentStreamId,
                    \substr($block, $offset, $remaining),
                );

                return;
            }

            $this->appendEncoded(
                FrameType::CONTINUATION->value,
                0,
                $parentStreamId,
                \substr($block, $offset, $maxFrameSize),
            );
            $offset += $maxFrameSize;
        }
    }

    public function writeWindowUpdate(int $streamId, int $increment): void
    {
        if ($increment <= 0) {
            return;
        }

        $this->writeWindowUpdates([$streamId => $increment]);
    }

    /**
     * @param array<int, int> $updates streamId => increment
     */
    public function writeWindowUpdates(array $updates): void
    {
        $hasUpdates = false;

        foreach ($updates as $increment) {
            if ($increment > 0) {
                $hasUpdates = true;

                break;
            }
        }

        if (!$hasUpdates) {
            return;
        }

        $this->lockHeaders();

        try {
            foreach ($updates as $streamId => $increment) {
                if ($increment <= 0) {
                    continue;
                }

                $this->appendEncoded(
                    FrameType::WINDOW_UPDATE->value,
                    0,
                    $streamId,
                    \pack('N', $increment),
                );
            }
        } finally {
            $this->unlockHeaders();
        }
    }

    public function sendRstStream(int $streamId, ErrorCode $code): void
    {
        try {
            $this->lockHeaders();

            try {
                $this->appendEncoded(FrameType::RST_STREAM->value, 0, $streamId, \pack('N', $code->value));
            } finally {
                $this->unlockHeaders();
            }
        } catch (Throwable) {
            // Best-effort RST_STREAM; the stream may already be closed.
        }
    }

    private function appendEncoded(int $type, int $flags, int $streamId, string $payload): void
    {
        if ($this->connection->isClosed()) {
            throw new ConnectionClosedException('Connection is closed');
        }

        $length = \strlen($payload);

        if ($length > $this->peerMaxFrameSize) {
            throw new FrameSizeException(
                \sprintf('Frame payload length %d exceeds max frame size %d', $length, $this->peerMaxFrameSize),
            );
        }

        $this->pending .= \pack(
            'CCCCCN',
            ($length >> 16) & 0xFF,
            ($length >> 8) & 0xFF,
            $length & 0xFF,
            $type & 0xFF,
            $flags & 0xFF,
            $streamId & Frame::MAX_STREAM_ID,
        ) . $payload;
    }
}
