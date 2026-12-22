<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class MaxStreamDataFrame implements Frame
{
    public function __construct(
        public int $streamId,
        public int $maxStreamData,
    ) {
        foreach ([$streamId, $maxStreamData] as $value) {
            if ($value < 0 || $value > VarInt::MAX) {
                throw new InvalidArgumentException('MAX_STREAM_DATA fields must fit QUIC varint');
            }
        }
    }
}
