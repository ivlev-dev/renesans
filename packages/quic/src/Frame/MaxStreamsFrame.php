<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class MaxStreamsFrame implements Frame
{
    public function __construct(
        public int $maxStreams,
        public bool $bidirectional = true,
    ) {
        if ($maxStreams < 0 || $maxStreams > VarInt::MAX) {
            throw new InvalidArgumentException('MAX_STREAMS must fit QUIC varint');
        }
    }
}
