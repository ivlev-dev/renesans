<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class RetireConnectionIdFrame implements Frame
{
    public function __construct(public int $sequenceNumber)
    {
        if ($sequenceNumber < 0 || $sequenceNumber > VarInt::MAX) {
            throw new InvalidArgumentException('RETIRE_CONNECTION_ID sequence number must fit QUIC varint');
        }
    }
}
