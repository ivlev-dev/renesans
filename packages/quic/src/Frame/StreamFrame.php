<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class StreamFrame implements Frame
{
    public function __construct(
        public int $streamId,
        public int $offset = 0,
        public string $data = '',
        public bool $fin = false,
        public bool $lengthPresent = true,
    ) {
        if ($streamId < 0 || $streamId > VarInt::MAX) {
            throw new InvalidArgumentException('Stream ID must fit QUIC varint');
        }

        if ($offset < 0 || $offset > VarInt::MAX) {
            throw new InvalidArgumentException('Stream offset must fit QUIC varint');
        }
    }

    public function frameType(): int
    {
        return 0x08
            | ($this->offset > 0 ? 0x04 : 0)
            | ($this->lengthPresent ? 0x02 : 0)
            | ($this->fin ? 0x01 : 0);
    }
}
