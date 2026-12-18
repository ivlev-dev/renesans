<?php

declare(strict_types=1);

namespace Renesans\Http2;

use InvalidArgumentException;
use Renesans\Http2\Exception\ProtocolException;

final class WindowUpdate
{
    public const int MAX_INCREMENT = 0x7FFFFFFF;

    public static function encode(int $streamId, int $increment): Frame
    {
        if ($increment < 1 || $increment > self::MAX_INCREMENT) {
            throw new InvalidArgumentException('WINDOW_UPDATE increment must be in range 1..2147483647');
        }

        return Frame::windowUpdate($streamId, pack('N', $increment));
    }

    /**
     * @return array{streamId: int, increment: int}
     */
    public static function decode(Frame $frame): array
    {
        if (!$frame->is(FrameType::WINDOW_UPDATE)) {
            throw new ProtocolException('Expected WINDOW_UPDATE frame');
        }
        if (strlen($frame->payload) !== 4) {
            throw new ProtocolException('WINDOW_UPDATE payload must be exactly 4 bytes');
        }
        $value = unpack('N', $frame->payload);
        if ($value === false) {
            throw new ProtocolException('Unable to decode WINDOW_UPDATE increment');
        }
        $increment = $value[1] & self::MAX_INCREMENT;
        if ($increment === 0) {
            throw new ProtocolException('WINDOW_UPDATE increment must not be zero');
        }

        return ['streamId' => $frame->streamId, 'increment' => $increment];
    }
}
