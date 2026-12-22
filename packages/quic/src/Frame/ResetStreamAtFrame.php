<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class ResetStreamAtFrame implements Frame
{
    public function __construct(
        public int $streamId,
        public int $errorCode,
        public int $finalSize,
        public int $reliableSize,
    ) {
        foreach ([$streamId, $errorCode, $finalSize, $reliableSize] as $value) {
            if ($value < 0 || $value > VarInt::MAX) {
                throw new InvalidArgumentException('RESET_STREAM_AT fields must fit QUIC varint');
            }
        }

        if ($reliableSize > $finalSize) {
            throw new InvalidArgumentException('RESET_STREAM_AT reliable size must not exceed final size');
        }
    }
}
