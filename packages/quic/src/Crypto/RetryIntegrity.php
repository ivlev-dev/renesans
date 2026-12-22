<?php

declare(strict_types=1);

namespace Renesans\Quic\Crypto;

use InvalidArgumentException;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Packet\RetryPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicException;

/**
 * QUIC v1 Retry integrity tag (RFC 9000 Section 5.8).
 */
final class RetryIntegrity
{
    private const string KEY_HEX = 'be0c690b9f66575a1d766b54e368c84e';
    private const string NONCE_HEX = '461599d35d632bf2239825bb';

    public static function computeTag(ConnectionId $originalDestinationId, string $retryPacketWithoutTag): string
    {
        $key = \hex2bin(self::KEY_HEX);
        $nonce = \hex2bin(self::NONCE_HEX);

        if ($key === false || $nonce === false) {
            throw new \LogicException('Invalid Retry integrity constant');
        }

        $pseudoPacket = \pack('C', $originalDestinationId->length())
            . $originalDestinationId->bytes
            . $retryPacketWithoutTag;
        $tag = '';
        $result = \openssl_encrypt('', 'aes-128-gcm', $key, \OPENSSL_RAW_DATA, $nonce, $tag, $pseudoPacket, 16);

        if ($result === false || \strlen($tag) !== 16) {
            throw new QuicException('Failed to compute Retry integrity tag');
        }

        return $tag;
    }

    public static function sign(
        ConnectionId $originalDestinationId,
        ConnectionId $destinationConnectionId,
        ConnectionId $sourceConnectionId,
        string $retryToken,
        int $version = PacketCodec::VERSION_1,
    ): RetryPacket {
        if ($version !== PacketCodec::VERSION_1) {
            throw new InvalidArgumentException('Retry integrity constants are only implemented for QUIC v1');
        }

        $withoutTag = self::retryWithoutTag($version, $destinationConnectionId, $sourceConnectionId, $retryToken);
        $tag = self::computeTag($originalDestinationId, $withoutTag);

        return new RetryPacket($version, $destinationConnectionId, $sourceConnectionId, $retryToken, $tag);
    }

    public static function verify(ConnectionId $originalDestinationId, RetryPacket $packet): bool
    {
        if ($packet->version !== PacketCodec::VERSION_1) {
            return false;
        }

        $withoutTag = self::retryWithoutTag(
            $packet->version,
            $packet->destinationConnectionId,
            $packet->sourceConnectionId,
            $packet->retryToken,
        );
        $expected = self::computeTag($originalDestinationId, $withoutTag);

        return \hash_equals($expected, $packet->integrityTag);
    }

    private static function retryWithoutTag(
        int $version,
        ConnectionId $destinationConnectionId,
        ConnectionId $sourceConnectionId,
        string $retryToken,
    ): string {
        if ($retryToken === '') {
            throw new InvalidArgumentException('Retry token must not be empty');
        }

        return \chr(0xF0) . \pack('N', $version)
            . \pack('C', $destinationConnectionId->length()) . $destinationConnectionId->bytes
            . \pack('C', $sourceConnectionId->length()) . $sourceConnectionId->bytes
            . $retryToken;
    }
}
