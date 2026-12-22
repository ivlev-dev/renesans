<?php

declare(strict_types=1);

namespace Renesans\Quic\Packet;

enum LongPacketType: int
{
    case Initial = 0;
    case ZeroRtt = 1;
    case Handshake = 2;
    case Retry = 3;

    public static function fromHeaderByte(int $headerByte): self
    {
        return self::from(($headerByte >> 4) & 0x03);
    }
}
