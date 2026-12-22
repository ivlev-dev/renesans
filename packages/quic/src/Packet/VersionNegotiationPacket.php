<?php

declare(strict_types=1);

namespace Renesans\Quic\Packet;

use InvalidArgumentException;
use Renesans\Quic\ConnectionId;

final readonly class VersionNegotiationPacket implements Packet
{
    /** @var list<int> */
    public array $versions;

    /**
     * @param list<int> $versions
     */
    public function __construct(
        public ConnectionId $destinationConnectionId,
        public ConnectionId $sourceConnectionId,
        array $versions,
    ) {
        if ($versions === []) {
            throw new InvalidArgumentException('Version Negotiation must advertise at least one version');
        }

        foreach ($versions as $version) {
            if ($version < 0 || $version > 0xFFFF_FFFF) {
                throw new InvalidArgumentException('QUIC versions must be unsigned 32-bit integers');
            }
        }

        $this->versions = $versions;
    }
}
