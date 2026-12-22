<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final class Http3FrameCodec
{
    public static function encode(Http3Frame $frame): string
    {
        return VarInt::encode($frame->type) . VarInt::encode(\strlen($frame->payload)) . $frame->payload;
    }

    public static function encodeFrame(int $type, string $payload): string
    {
        return VarInt::encode($type) . VarInt::encode(\strlen($payload)) . $payload;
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
