<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class DataBlockedFrame implements Frame
{
    public function __construct(public int $limit)
    {
        if ($limit < 0 || $limit > VarInt::MAX) {
            throw new InvalidArgumentException('DATA_BLOCKED limit must fit QUIC varint');
        }
    }
}
