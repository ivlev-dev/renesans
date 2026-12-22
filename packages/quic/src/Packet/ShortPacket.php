<?php

declare(strict_types=1);

namespace Renesans\Quic\Packet;

use InvalidArgumentException;
use Renesans\Quic\ConnectionId;

final readonly class ShortPacket implements Packet
{
    public function __construct(
        public ConnectionId $destinationConnectionId,
        public int $packetNumber = 0,
        public string $payload = '',
        public int $packetNumberLength = 4,
        public bool $spinBit = false,
        public bool $keyPhase = false,
        public int $reserved = 0,
    ) {
        if ($this->packetNumber < 0 || $this->packetNumberLength < 1 || $this->packetNumberLength > 4) {
            throw new InvalidArgumentException('Invalid packet number or length');
        }

        if ($this->reserved < 0 || $this->reserved > 0x03) {
            throw new InvalidArgumentException('Reserved bits must be between 0 and 3');
        }
    }
}
