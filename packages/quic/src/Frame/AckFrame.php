<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\VarInt;

final readonly class AckFrame implements Frame
{
    /**
     * @param list<array{gap: int, length: int}> $ackRanges
     */
    public function __construct(
        public int $largestAcknowledged,
        public int $ackDelay = 0,
        public int $firstAckRange = 0,
        public array $ackRanges = [],
        public ?AckEcnCounts $ecn = null,
    ) {
        if ($largestAcknowledged < 0 || $largestAcknowledged > VarInt::MAX) {
            throw new InvalidArgumentException('Largest acknowledged packet number must fit QUIC varint');
        }

        if ($ackDelay < 0 || $ackDelay > VarInt::MAX || $firstAckRange < 0 || $firstAckRange > VarInt::MAX) {
            throw new InvalidArgumentException('ACK delay and range must fit QUIC varint');
        }

        foreach ($ackRanges as $range) {
            if ($range['gap'] < 0 || $range['gap'] > VarInt::MAX || $range['length'] < 0 || $range['length'] > VarInt::MAX) {
                throw new InvalidArgumentException('ACK range values must fit QUIC varint');
            }
        }
    }
}
