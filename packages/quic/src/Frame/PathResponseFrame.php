<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;

final readonly class PathResponseFrame implements Frame
{
    public function __construct(public string $data)
    {
        if (\strlen($data) !== 8) {
            throw new InvalidArgumentException('PATH_RESPONSE data must be 8 bytes');
        }
    }
}
