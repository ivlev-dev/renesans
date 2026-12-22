<?php

declare(strict_types=1);

namespace Renesans\Quic\Packet;

final readonly class PacketHeader
{
    public function __construct(
        public string $bytes,
        public int $packetNumberOffset,
        public int $packetNumberLength,
    ) {
    }
}
