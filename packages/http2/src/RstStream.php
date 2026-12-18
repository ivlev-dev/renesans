<?php

declare(strict_types=1);

namespace Renesans\Http2;

use InvalidArgumentException;
use Renesans\Http2\Exception\ProtocolException;

final class RstStream
{
    private const int MAX_ERROR_CODE = 0xFFFFFFFF;

    public static function encode(int $streamId, ErrorCode|int $errorCode): Frame
    {
        if ($streamId < 1 || $streamId > Frame::MAX_STREAM_ID) {
            throw new InvalidArgumentException('RST_STREAM stream ID must be in range 1..2147483647');
        }
        $code = $errorCode instanceof ErrorCode ? $errorCode->value : $errorCode;
        if ($code < 0 || $code > self::MAX_ERROR_CODE) {
            throw new InvalidArgumentException('Error code must be in range 0..4294967295');
        }

        return Frame::rstStream($streamId, pack('N', $code));
    }

    public static function decode(Frame $frame): int
    {
        if (!$frame->is(FrameType::RST_STREAM)) {
            throw new ProtocolException('Expected RST_STREAM frame');
        }
        if ($frame->streamId === 0) {
            throw new ProtocolException('RST_STREAM stream ID must not be zero');
        }
        if (strlen($frame->payload) !== 4) {
            throw new ProtocolException('RST_STREAM payload must be exactly 4 bytes');
        }
        $value = unpack('N', $frame->payload);
        if ($value === false) {
            throw new ProtocolException('Unable to decode RST_STREAM error code');
        }

        return $value[1];
    }
}
