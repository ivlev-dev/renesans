<?php

declare(strict_types=1);

namespace Renesans\Quic\Crypto;

use InvalidArgumentException;

final readonly class PacketKeys
{
    public function __construct(
        public string $key,
        public string $iv,
        public string $hpKey,
    ) {
        if (\strlen($key) !== 16) {
            throw new InvalidArgumentException('AES-128-GCM QUIC key must be 16 bytes');
        }

        if (\strlen($iv) !== 12) {
            throw new InvalidArgumentException('QUIC packet IV must be 12 bytes');
        }

        if (\strlen($hpKey) !== 16) {
            throw new InvalidArgumentException('QUIC header protection key must be 16 bytes');
        }
    }
}
