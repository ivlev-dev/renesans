<?php

declare(strict_types=1);

namespace Renesans\Http2;

use InvalidArgumentException;
use Renesans\Http2\Exception\ProtocolException;

final class Ping
{
    public const int PAYLOAD_SIZE = 8;

    public static function encode(string $opaqueData = '', bool $ack = false): Frame
    {
        if ($opaqueData === '') {
            $opaqueData = str_repeat("\0", self::PAYLOAD_SIZE);
        } elseif (strlen($opaqueData) !== self::PAYLOAD_SIZE) {
            throw new InvalidArgumentException('PING opaque data must be exactly 8 bytes');
        }

        return Frame::ping($opaqueData, $ack);
    }

    /**
     * @return array{opaqueData: string, ack: bool}
     */
    public static function decode(Frame $frame): array
    {
        if (!$frame->is(FrameType::PING)) {
            throw new ProtocolException('Expected PING frame');
        }
        if ($frame->streamId !== 0) {
            throw new ProtocolException('PING frame must be on stream 0');
        }
        if (strlen($frame->payload) !== self::PAYLOAD_SIZE) {
            throw new ProtocolException('PING payload must be exactly 8 bytes');
        }

        return [
            'opaqueData' => $frame->payload,
            'ack' => $frame->hasFlag(Flags::ACK),
        ];
    }
}
