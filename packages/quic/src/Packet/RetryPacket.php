<?php

declare(strict_types=1);

namespace Renesans\Quic\Packet;

use InvalidArgumentException;
use Renesans\Quic\ConnectionId;

final readonly class RetryPacket implements Packet
{
    public string $integrityTag;

    public function __construct(
        public int $version,
        public ConnectionId $destinationConnectionId,
        public ConnectionId $sourceConnectionId,
        public string $retryToken,
        string $integrityTag,
    ) {
        if ($retryToken === '') {
            throw new InvalidArgumentException('Retry token must not be empty');
        }

        if (\strlen($integrityTag) !== 16) {
            throw new InvalidArgumentException('Retry integrity tag must be exactly 16 bytes');
        }

        $this->integrityTag = $integrityTag;
    }
}
