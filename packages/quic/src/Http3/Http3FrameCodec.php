<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final class Http3FrameCodec
{
    public static function encode(Http3Frame $frame): string
    {
        return self::encodeVarInt($frame->type) . self::encodeVarInt(\strlen($frame->payload)) . $frame->payload;
    }

    public static function encodeFrame(int $type, string $payload): string
    {
        return self::encodeVarInt($type) . self::encodeVarInt(\strlen($payload)) . $payload;
    }

    private static function encodeVarInt(int $value): string
    {
        if ($value >= 0 && $value < 64) {
            return \chr($value);
        }

        if ($value >= 0 && $value < 16_384) {
            return \chr((0x40 | ($value >> 8)) & 0xFF) . \chr($value & 0xFF);
        }

        return VarInt::encode($value);
    }

    public static function decode(string $data): Http3Frame
    {
        $offset = 0;
        $parser = new Http3FrameParser();
        $frames = $parser->push($data . '');

        if ($frames === []) {
            throw new InvalidArgumentException('Incomplete HTTP/3 frame');
        }

        $frame = $frames[0];
        $offset += \strlen(self::encode($frame));

        if ($offset !== \strlen($data)) {
            throw new InvalidArgumentException('Trailing bytes after HTTP/3 frame');
        }

        return $frame;
    }
}
