<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Internal;

use Renesans\WebSocket\Opcode;

final class Frame
{
    public function __construct(
        public readonly Opcode $opcode,
        public readonly string $payload,
        public readonly bool $fin = true,
    ) {
    }
}
