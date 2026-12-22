<?php

declare(strict_types=1);

namespace Renesans\Quic\Frame;

use InvalidArgumentException;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\VarInt;

final readonly class NewConnectionIdFrame implements Frame
{
    public function __construct(
        public int $sequenceNumber,
        public int $retirePriorTo,
        public ConnectionId $connectionId,
        public string $statelessResetToken,
    ) {
        if ($sequenceNumber < 0 || $sequenceNumber > VarInt::MAX || $retirePriorTo < 0 || $retirePriorTo > VarInt::MAX) {
            throw new InvalidArgumentException('NEW_CONNECTION_ID sequence numbers must fit QUIC varint');
        }

        if ($retirePriorTo > $sequenceNumber) {
            throw new InvalidArgumentException('NEW_CONNECTION_ID retire_prior_to must not exceed sequence_number');
        }

        if ($connectionId->isEmpty()) {
            throw new InvalidArgumentException('NEW_CONNECTION_ID connection ID must not be empty');
        }

        if (\strlen($statelessResetToken) !== 16) {
            throw new InvalidArgumentException('NEW_CONNECTION_ID stateless reset token must be 16 bytes');
        }
    }
}
