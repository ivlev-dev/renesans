<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\ConnectionId;
use Renesans\Quic\Crypto\PacketCipher;
use Renesans\Quic\Crypto\PacketKeys;
use Renesans\Quic\Packet\LongPacketType;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

/**
 * QUIC packet header construction and AEAD protection helpers.
 *
 * @internal
 */
final class PacketProtection
{
    private const int LEVEL_INITIAL = 0;
    private const int LEVEL_HANDSHAKE = 1;
    private const int LEVEL_EARLY = 3;

    public static function protect(
        int $level,
        int $packetNumber,
        string $payload,
        PacketKeys $keys,
        bool $isClient,
        ConnectionId $localConnectionId,
        ?ConnectionId $peerConnectionId,
        ?ConnectionId $initialDestinationId,
        string $initialToken,
        bool $applicationKeyPhase,
    ): string {
        $payloadLength = \strlen($payload) + 16;

        if ($level === self::LEVEL_INITIAL) {
            $destination = $isClient
                ? self::requireInitialDestinationId($initialDestinationId)
                : self::requirePeerConnectionId($peerConnectionId);
            $token = $isClient ? $initialToken : '';
            $headerBytes = PacketCodec::longHeaderBytes(
                LongPacketType::Initial,
                PacketCodec::VERSION_1,
                $destination,
                $localConnectionId,
                $token,
                $packetNumber,
                4,
                $payloadLength,
            );

            return PacketCipher::protectRaw($headerBytes, $payload, $packetNumber, 4, true, $keys);
        }

        if ($level === self::LEVEL_HANDSHAKE) {
            $headerBytes = PacketCodec::longHeaderBytes(
                LongPacketType::Handshake,
                PacketCodec::VERSION_1,
                self::requirePeerConnectionId($peerConnectionId),
                $localConnectionId,
                null,
                $packetNumber,
                4,
                $payloadLength,
            );

            return PacketCipher::protectRaw($headerBytes, $payload, $packetNumber, 4, true, $keys);
        }

        if ($level === self::LEVEL_EARLY) {
            $headerBytes = PacketCodec::longHeaderBytes(
                LongPacketType::ZeroRtt,
                PacketCodec::VERSION_1,
                $peerConnectionId ?? self::requireInitialDestinationId($initialDestinationId),
                $localConnectionId,
                null,
                $packetNumber,
                4,
                $payloadLength,
            );

            return PacketCipher::protectRaw($headerBytes, $payload, $packetNumber, 4, true, $keys);
        }

        $peer = self::requirePeerConnectionId($peerConnectionId);
        $firstByte = 0x43 | ($applicationKeyPhase ? 0x04 : 0);
        $headerBytes = \chr($firstByte)
            . $peer->bytes
            . \pack('N', $packetNumber & 0xFFFF_FFFF);

        return PacketCipher::protectRaw($headerBytes, $payload, $packetNumber, 4, false, $keys);
    }

    public static function padClientInitialPayload(
        string $payload,
        ConnectionId $destination,
        ConnectionId $local,
        string $token,
    ): string {
        $fixedLength = 1 + 4 + 1 + $destination->length() + 1 + $local->length()
            + \strlen(VarInt::encode(\strlen($token))) + \strlen($token) + 4;
        $payloadLength = \strlen($payload);

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $lengthFieldLength = \strlen(VarInt::encode(4 + $payloadLength + 16));
            $total = $fixedLength + $lengthFieldLength + $payloadLength + 16;

            if ($total >= 1200) {
                break;
            }

            $payload .= \str_repeat("\0", 1200 - $total);
            $payloadLength = \strlen($payload);
        }

        return $payload;
    }

    private static function requireInitialDestinationId(?ConnectionId $initialDestinationId): ConnectionId
    {
        if ($initialDestinationId === null) {
            throw new \LogicException('Initial destination connection ID is not set');
        }

        return $initialDestinationId;
    }

    private static function requirePeerConnectionId(?ConnectionId $peerConnectionId): ConnectionId
    {
        if ($peerConnectionId === null) {
            throw new QuicException('Peer connection ID is not known');
        }

        return $peerConnectionId;
    }
}
