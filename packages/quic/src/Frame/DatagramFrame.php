<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

final readonly class DatagramFrame implements Frame
{
    public function __construct(
        public string $data,
        public bool $lengthPresent = true,
    ) {
    }
}
