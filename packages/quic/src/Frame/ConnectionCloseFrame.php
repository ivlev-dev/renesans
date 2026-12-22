<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class ConnectionCloseFrame implements Frame
{
    public function __construct(
        public int $errorCode,
        public int $frameType = 0,
        public string $reason = '',
        public bool $application = false,
    ) {
        foreach ([$errorCode, $frameType] as $value) {
            if ($value < 0 || $value > VarInt::MAX) {
                throw new InvalidArgumentException('CONNECTION_CLOSE fields must fit QUIC varint');
            }
        }
    }
}
