<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class StreamDataBlockedFrame implements Frame
{
    public function __construct(
        public int $streamId,
        public int $limit,
    ) {
        foreach ([$streamId, $limit] as $value) {
            if ($value < 0 || $value > VarInt::MAX) {
                throw new InvalidArgumentException('STREAM_DATA_BLOCKED fields must fit QUIC varint');
            }
        }
    }
}
