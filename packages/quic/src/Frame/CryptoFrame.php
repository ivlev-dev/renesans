<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class CryptoFrame implements Frame
{
    public function __construct(
        public int $offset,
        public string $data,
    ) {
        if ($offset < 0 || $offset > VarInt::MAX) {
            throw new InvalidArgumentException('CRYPTO offset must fit QUIC varint');
        }
    }
}
