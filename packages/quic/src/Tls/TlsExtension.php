<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;

final readonly class TlsExtension
{
    public function __construct(
        public int $type,
        public string $data,
    ) {
        if ($type < 0 || $type > 0xFFFF) {
            throw new InvalidArgumentException('TLS extension type must be an unsigned 16-bit integer');
        }

        if (\strlen($data) > 0xFFFF) {
            throw new InvalidArgumentException('TLS extension data exceeds 65535 bytes');
        }
    }
}
