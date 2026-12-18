<?php

declare(strict_types=1);

namespace Renesans\Http2;

use InvalidArgumentException;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Exception\ProtocolException;

final class FrameCodec
{
    public const int DEFAULT_MAX_FRAME_SIZE = 16384;
    public const int MAX_FRAME_SIZE = 16777215;
    public const int HEADER_SIZE = 9;

    public static function encode(Frame $frame, int $maxFrameSize = self::MAX_FRAME_SIZE): string
    {
        if ($maxFrameSize < 0 || $maxFrameSize > self::MAX_FRAME_SIZE) {
            throw new InvalidArgumentException('Max frame size must be in range 0..16777215');
        }
        $length = strlen($frame->payload);
        if ($length > $maxFrameSize) {
            throw new FrameSizeException(
                sprintf('Frame payload length %d exceeds max frame size %d', $length, $maxFrameSize),
            );
        }
        return \pack(
            'CCCCCN',
            ($length >> 16) & 0xFF,
            ($length >> 8) & 0xFF,
            $length & 0xFF,
            $frame->type,
            $frame->flags,
            $frame->streamId,
        ) . $frame->payload;
    }

    /**
     * @return array{length: int, type: int, flags: int, streamId: int}
     */
    public static function decodeHeader(string $header): array
    {
        if (strlen($header) < self::HEADER_SIZE) {
            throw new ProtocolException('Frame header must be at least 9 bytes');
        }
        $length = (ord($header[0]) << 16) | (ord($header[1]) << 8) | ord($header[2]);
        $streamId = ((ord($header[5]) << 24) | (ord($header[6]) << 16) | (ord($header[7]) << 8) | ord($header[8])) & Frame::MAX_STREAM_ID;

        return [
            'length' => $length,
            'type' => ord($header[3]),
            'flags' => ord($header[4]),
            'streamId' => $streamId,
        ];
    }

    public static function decode(string $data): Frame
    {
        $actual = \strlen($data);
        if ($actual < self::HEADER_SIZE) {
            throw new ProtocolException('Frame must be at least 9 bytes');
        }
        $length = (\ord($data[0]) << 16) | (\ord($data[1]) << 8) | \ord($data[2]);
        if ($actual !== self::HEADER_SIZE + $length) {
            throw new ProtocolException(
                \sprintf('Frame length mismatch: header declares %d bytes, got %d', $length, $actual - self::HEADER_SIZE),
            );
        }
        $streamId = ((\ord($data[5]) << 24) | (\ord($data[6]) << 16) | (\ord($data[7]) << 8) | \ord($data[8])) & Frame::MAX_STREAM_ID;

        return new Frame(
            \ord($data[3]),
            \ord($data[4]),
            $streamId,
            $length === 0 ? '' : \substr($data, self::HEADER_SIZE, $length),
        );
    }
}
