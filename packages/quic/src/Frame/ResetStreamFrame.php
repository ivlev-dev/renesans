<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class ResetStreamFrame implements Frame
{
    public function __construct(
        public int $streamId,
        public int $errorCode,
        public int $finalSize,
    ) {
        foreach ([$streamId, $errorCode, $finalSize] as $value) {
            if ($value < 0 || $value > VarInt::MAX) {
                throw new InvalidArgumentException('RESET_STREAM fields must fit QUIC varint');
            }
        }
    }
}
