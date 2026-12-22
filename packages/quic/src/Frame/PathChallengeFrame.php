<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;

final readonly class PathChallengeFrame implements Frame
{
    public function __construct(public string $data)
    {
        if (\strlen($data) !== 8) {
            throw new InvalidArgumentException('PATH_CHALLENGE data must be 8 bytes');
        }
    }
}
