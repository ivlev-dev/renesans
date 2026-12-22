<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;

final readonly class PaddingFrame implements Frame
{
    public function __construct(public int $length)
    {
        if ($length < 1) {
            throw new InvalidArgumentException('PADDING frame length must be positive');
        }
    }
}
