<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class StopSendingFrame implements Frame
{
    public function __construct(
        public int $streamId,
        public int $errorCode,
    ) {
        foreach ([$streamId, $errorCode] as $value) {
            if ($value < 0 || $value > VarInt::MAX) {
                throw new InvalidArgumentException('STOP_SENDING fields must fit QUIC varint');
            }
        }
    }
}
