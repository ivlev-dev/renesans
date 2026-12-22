<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class AckEcnCounts
{
    public function __construct(
        public int $ect0,
        public int $ect1,
        public int $ce,
    ) {
        foreach ([$this->ect0, $this->ect1, $this->ce] as $count) {
            if ($count < 0 || $count > VarInt::MAX) {
                throw new InvalidArgumentException('ECN counts must fit QUIC varint');
            }
        }
    }
}
