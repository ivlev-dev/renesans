<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\Crypto\PacketKeys;

final readonly class TrafficSecrets
{
    public function __construct(
        public string $clientSecret,
        public string $serverSecret,
        public PacketKeys $clientKeys,
        public PacketKeys $serverKeys,
    ) {
    }
}
