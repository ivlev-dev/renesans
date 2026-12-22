<?php

declare(strict_types=1);

namespace Renesans\Quic\Packet;

use InvalidArgumentException;
use Renesans\Quic\ConnectionId;

final readonly class InitialPacket implements Packet
{
    public function __construct(
        public int $version,
        public ConnectionId $destinationConnectionId,
        public ConnectionId $sourceConnectionId,
        public string $token = '',
        public int $packetNumber = 0,
        public string $payload = '',
        public int $packetNumberLength = 4,
    ) {
        if ($this->packetNumber < 0 || $this->packetNumberLength < 1 || $this->packetNumberLength > 4) {
            throw new InvalidArgumentException('Invalid packet number or length');
        }
    }
}
