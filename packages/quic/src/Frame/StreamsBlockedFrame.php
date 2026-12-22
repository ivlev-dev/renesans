<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class StreamsBlockedFrame implements Frame
{
    public function __construct(
        public int $limit,
        public bool $bidirectional = true,
    ) {
        if ($limit < 0 || $limit > VarInt::MAX) {
            throw new InvalidArgumentException('STREAMS_BLOCKED limit must fit QUIC varint');
        }
    }
}
