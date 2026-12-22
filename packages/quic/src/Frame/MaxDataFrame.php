<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class MaxDataFrame implements Frame
{
    public function __construct(public int $maxData)
    {
        if ($maxData < 0 || $maxData > VarInt::MAX) {
            throw new InvalidArgumentException('MAX_DATA must fit QUIC varint');
        }
    }
}
