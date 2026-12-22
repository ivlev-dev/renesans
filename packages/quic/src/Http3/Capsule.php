<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

final readonly class Capsule
{
    public function __construct(
        public int $type,
        public string $value,
    ) {
    }
}
