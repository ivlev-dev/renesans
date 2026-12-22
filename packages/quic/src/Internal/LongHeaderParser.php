<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\ConnectionId;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

/**
 * Stateless parser for QUIC v1 long-header connection IDs and Initial tokens.
 *
 * @internal
 */
final class LongHeaderParser
{
    /**
     * @return array{version: int, destination: ConnectionId, source: ConnectionId}
     */
    public static function parseLongHeaderIds(string $datagram): array
    {
        $length = \strlen($datagram);

        if ($length < 7) {
            throw new QuicException('Truncated QUIC long header');
        }

        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('N', $datagram, 1) ?: [1 => 0];
        $version = $unpacked[1];
        $offset = 5;
        $destinationLength = \ord($datagram[$offset++]);

        if ($destinationLength > ConnectionId::MAX_LENGTH || $offset + $destinationLength >= $length) {
            throw new QuicException('Invalid QUIC destination connection ID');
        }

        $destination = new ConnectionId(\substr($datagram, $offset, $destinationLength));
        $offset += $destinationLength;
        $sourceLength = \ord($datagram[$offset++]);

        if ($sourceLength > ConnectionId::MAX_LENGTH || $offset + $sourceLength > $length) {
            throw new QuicException('Invalid QUIC source connection ID');
        }

        $source = new ConnectionId(\substr($datagram, $offset, $sourceLength));

        return ['version' => $version, 'destination' => $destination, 'source' => $source];
    }

    public static function readInitialToken(string $datagram): string
    {
        $ids = self::parseLongHeaderIds($datagram);
        $length = \strlen($datagram);
        $offset = 5 + 1 + $ids['destination']->length() + 1 + $ids['source']->length();

        if ($offset > $length) {
            throw new QuicException('Truncated QUIC Initial header');
        }

        $tokenLength = VarInt::decode($datagram, $offset);

        if ($offset + $tokenLength > $length) {
            throw new QuicException('Truncated QUIC Initial token');
        }

        return \substr($datagram, $offset, $tokenLength);
    }
}
