<?php

declare(strict_types=1);

namespace Renesans\Quic;

use InvalidArgumentException;
use Renesans\Quic\Packet\HandshakePacket;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\Packet\LongPacketType;
use Renesans\Quic\Packet\Packet;
use Renesans\Quic\Packet\PacketHeader;
use Renesans\Quic\Packet\RetryPacket;
use Renesans\Quic\Packet\ShortPacket;
use Renesans\Quic\Packet\VersionNegotiationPacket;
use Renesans\Quic\Packet\ZeroRttPacket;

/**
 * QUIC v1 packet header codec (RFC 9000 Section 17).
 *
 * Operates on unprotected packet numbers and payloads; TLS/header protection
 * and packet encryption are layered above this codec.
 */
final class PacketCodec
{
    public const int VERSION_1 = 0x0000_0001;
    public const int VERSION_2 = 0x6B33_43CF;

    public static function encode(Packet $packet): string
    {
        if ($packet instanceof RetryPacket) {
            return self::encodeRetry($packet);
        }

        if ($packet instanceof VersionNegotiationPacket) {
            return self::encodeVersionNegotiation($packet);
        }

        $header = self::header($packet);

        return $header->bytes . self::payloadOf($packet);
    }

    /**
     * Builds the unprotected header including the packet number field.
     * For long-header packets $payloadLength must include the AEAD tag when
     * the packet will be protected.
     */
    public static function header(Packet $packet, ?int $payloadLength = null): PacketHeader
    {
        $packetNumberLength = match (true) {
            $packet instanceof InitialPacket,
            $packet instanceof ZeroRttPacket,
            $packet instanceof HandshakePacket,
            $packet instanceof ShortPacket => $packet->packetNumberLength,
            default => throw new InvalidArgumentException('Packet type has no protected header'),
        };

        $bytes = self::headerBytes($packet, $payloadLength);

        return new PacketHeader($bytes, \strlen($bytes) - $packetNumberLength, $packetNumberLength);
    }

    public static function headerBytes(Packet $packet, ?int $payloadLength = null): string
    {
        return match (true) {
            $packet instanceof InitialPacket => self::longHeaderBytes(
                LongPacketType::Initial,
                $packet->version,
                $packet->destinationConnectionId,
                $packet->sourceConnectionId,
                $packet->token,
                $packet->packetNumber,
                $packet->packetNumberLength,
                $payloadLength ?? \strlen($packet->payload),
            ),
            $packet instanceof ZeroRttPacket => self::longHeaderBytes(
                LongPacketType::ZeroRtt,
                $packet->version,
                $packet->destinationConnectionId,
                $packet->sourceConnectionId,
                null,
                $packet->packetNumber,
                $packet->packetNumberLength,
                $payloadLength ?? \strlen($packet->payload),
            ),
            $packet instanceof HandshakePacket => self::longHeaderBytes(
                LongPacketType::Handshake,
                $packet->version,
                $packet->destinationConnectionId,
                $packet->sourceConnectionId,
                null,
                $packet->packetNumber,
                $packet->packetNumberLength,
                $payloadLength ?? \strlen($packet->payload),
            ),
            $packet instanceof ShortPacket => self::shortHeaderBytes($packet),
            default => throw new InvalidArgumentException('Packet type has no protected header'),
        };
    }

    public static function decode(string $datagram, int &$offset = 0, int $shortDestinationIdLength = 0): Packet
    {
        $length = \strlen($datagram);

        if ($offset < 0 || $offset >= $length) {
            throw new QuicException('Truncated QUIC packet');
        }

        if ((\ord($datagram[$offset]) & 0x80) !== 0) {
            return self::decodeLong($datagram, $offset);
        }

        return self::decodeShort($datagram, $offset, $shortDestinationIdLength);
    }

    /**
     * @return list<string>
     */
    public static function splitDatagram(string $datagram, int $shortDestinationIdLength = 0): array
    {
        if ($shortDestinationIdLength < 0 || $shortDestinationIdLength > ConnectionId::MAX_LENGTH) {
            throw new InvalidArgumentException('Short header destination connection ID length must be between 0 and 20');
        }

        $length = \strlen($datagram);

        if ($length === 0) {
            return [];
        }

        $firstByte = \ord($datagram[0]);

        if (($firstByte & 0x80) === 0) {
            if (1 + $shortDestinationIdLength > $length) {
                throw new QuicException('Truncated QUIC short header');
            }

            return [$datagram];
        }

        if (self::longPacketEndOffset($datagram, 0) === $length) {
            return [$datagram];
        }

        $packets = [];
        $offset = 0;

        while ($offset < $length) {
            $firstByte = \ord($datagram[$offset]);

            if (($firstByte & 0x80) === 0) {
                if ($offset + 1 + $shortDestinationIdLength > $length) {
                    throw new QuicException('Truncated QUIC short header');
                }

                $packets[] = \substr($datagram, $offset);
                break;
            }

            $packetEnd = self::longPacketEndOffset($datagram, $offset);
            $packets[] = \substr($datagram, $offset, $packetEnd - $offset);
            $offset = $packetEnd;
        }

        return $packets;
    }

    /**
     * @return list<Packet>
     */
    public static function decodeDatagram(string $datagram, int $shortDestinationIdLength = 0): array
    {
        $packets = [];

        foreach (self::splitDatagram($datagram, $shortDestinationIdLength) as $packetBytes) {
            $offset = 0;
            $packet = self::decode($packetBytes, $offset, $shortDestinationIdLength);

            if ($offset !== \strlen($packetBytes)) {
                throw new QuicException('QUIC packet decoder did not consume full packet');
            }

            $packets[] = $packet;
        }

        return $packets;
    }

    private static function longPacketEndOffset(string $datagram, int $offset): int
    {
        $length = \strlen($datagram);

        if ($offset + 5 > $length) {
            throw new QuicException('Truncated QUIC long header');
        }

        $version = self::readUint32($datagram, $offset + 1);

        if ($version === 0) {
            return $length;
        }

        if ($version !== self::VERSION_1 && $version !== self::VERSION_2) {
            return $length;
        }

        $position = $offset + 5;
        self::readConnectionId($datagram, $position);
        self::readConnectionId($datagram, $position);
        $type = LongPacketType::fromHeaderByte(\ord($datagram[$offset]));

        if ($type === LongPacketType::Retry) {
            return $length;
        }

        if ($type === LongPacketType::Initial) {
            $tokenLength = VarInt::decode($datagram, $position);

            if ($position + $tokenLength > $length) {
                throw new QuicException('Truncated QUIC Initial token');
            }

            $position += $tokenLength;
        }

        $lengthField = VarInt::decode($datagram, $position);

        if ($lengthField < 1) {
            throw new QuicException('QUIC packet length smaller than packet number');
        }

        if ($lengthField > $length - $position) {
            throw new QuicException('Truncated QUIC packet payload');
        }

        return $position + $lengthField;
    }

    public static function longHeaderBytes(
        LongPacketType $type,
        int $version,
        ConnectionId $destinationConnectionId,
        ConnectionId $sourceConnectionId,
        ?string $token,
        int $packetNumber,
        int $packetNumberLength,
        int $payloadLength,
    ): string {
        if ($version !== self::VERSION_1 && $version !== self::VERSION_2) {
            throw new InvalidArgumentException('Unsupported QUIC version');
        }

        if ($packetNumberLength < 1 || $packetNumberLength > 4) {
            throw new InvalidArgumentException('Packet number length must be between 1 and 4 bytes');
        }

        if ($payloadLength < 0) {
            throw new InvalidArgumentException('Payload length must not be negative');
        }

        $firstByte = 0xC0 | ($type->value << 4) | ($packetNumberLength - 1);
        $destinationBytes = $destinationConnectionId->bytes;
        $sourceBytes = $sourceConnectionId->bytes;
        $bytes = \pack('CN', $firstByte, $version)
            . \pack('C', \strlen($destinationBytes)) . $destinationBytes
            . \pack('C', \strlen($sourceBytes)) . $sourceBytes;

        if ($token !== null) {
            $tokenLength = \strlen($token);

            if ($tokenLength <= 0x3F) {
                $bytes .= \chr($tokenLength) . $token;
            } elseif ($tokenLength <= 0x3FFF) {
                $bytes .= \pack('n', 0x4000 | $tokenLength) . $token;
            } else {
                $bytes .= VarInt::encode($tokenLength) . $token;
            }
        }

        $lengthField = $packetNumberLength + $payloadLength;

        if ($lengthField <= 0x3F) {
            $bytes .= \chr($lengthField);
        } elseif ($lengthField <= 0x3FFF) {
            $bytes .= \pack('n', 0x4000 | $lengthField);
        } elseif ($lengthField <= 0x3FFF_FFFF) {
            $bytes .= \pack('N', 0x8000_0000 | $lengthField);
        } else {
            $bytes .= VarInt::encode($lengthField);
        }

        if ($packetNumber < 0 || $packetNumber > PacketNumber::MAX) {
            throw new InvalidArgumentException('Packet number must be between 0 and 2^62 - 1');
        }

        $packedNumber = \pack('N', $packetNumber & 0xFFFF_FFFF);

        return $bytes . ($packetNumberLength === 4 ? $packedNumber : \substr($packedNumber, -$packetNumberLength));
    }

    private static function shortHeaderBytes(ShortPacket $packet): string
    {
        return self::shortHeaderBytesFor(
            $packet->destinationConnectionId,
            $packet->packetNumber,
            $packet->packetNumberLength,
            $packet->spinBit,
            $packet->keyPhase,
            $packet->reserved,
        );
    }

    public static function shortHeaderBytesFor(
        ConnectionId $destinationConnectionId,
        int $packetNumber,
        int $packetNumberLength,
        bool $spinBit = false,
        bool $keyPhase = false,
        int $reserved = 0,
    ): string {
        if ($packetNumberLength < 1 || $packetNumberLength > 4) {
            throw new InvalidArgumentException('Packet number length must be between 1 and 4 bytes');
        }

        $firstByte = 0x40
            | ($spinBit ? 0x20 : 0)
            | (($reserved & 0x03) << 3)
            | ($keyPhase ? 0x04 : 0)
            | ($packetNumberLength - 1);

        return \pack('C', $firstByte)
            . $destinationConnectionId->bytes
            . self::packetNumberBytes($packetNumber, $packetNumberLength);
    }

    private static function packetNumberBytes(int $packetNumber, int $packetNumberLength): string
    {
        if ($packetNumber < 0 || $packetNumber > PacketNumber::MAX) {
            throw new InvalidArgumentException('Packet number must be between 0 and 2^62 - 1');
        }

        $packed = \pack('N', $packetNumber & 0xFFFF_FFFF);

        return $packetNumberLength === 4 ? $packed : \substr($packed, -$packetNumberLength);
    }

    private static function payloadOf(Packet $packet): string
    {
        return match (true) {
            $packet instanceof InitialPacket,
            $packet instanceof ZeroRttPacket,
            $packet instanceof HandshakePacket,
            $packet instanceof ShortPacket => $packet->payload,
            default => throw new InvalidArgumentException('Packet type has no payload'),
        };
    }

    private static function encodeRetry(RetryPacket $packet): string
    {
        self::assertVersion($packet->version);

        return \chr(0xF0) . \pack('N', $packet->version)
            . \pack('C', $packet->destinationConnectionId->length()) . $packet->destinationConnectionId->bytes
            . \pack('C', $packet->sourceConnectionId->length()) . $packet->sourceConnectionId->bytes
            . $packet->retryToken . $packet->integrityTag;
    }

    private static function encodeVersionNegotiation(VersionNegotiationPacket $packet): string
    {
        $bytes = \chr(0x80) . \pack('N', 0)
            . \pack('C', $packet->destinationConnectionId->length()) . $packet->destinationConnectionId->bytes
            . \pack('C', $packet->sourceConnectionId->length()) . $packet->sourceConnectionId->bytes;

        foreach ($packet->versions as $version) {
            $bytes .= \pack('N', $version);
        }

        return $bytes;
    }

    private static function decodeLong(string $datagram, int &$offset): Packet
    {
        $length = \strlen($datagram);
        $start = $offset;

        if ($start + 5 > $length) {
            throw new QuicException('Truncated QUIC long header');
        }

        $firstByte = \ord($datagram[$start]);
        $version = self::readUint32($datagram, $start + 1);

        if ($version === 0) {
            $position = $start + 5;
            $destinationConnectionId = self::readConnectionId($datagram, $position);
            $sourceConnectionId = self::readConnectionId($datagram, $position);
            $remaining = $length - $position;

            if ($remaining < 4 || $remaining % 4 !== 0) {
                throw new QuicException('Invalid Version Negotiation packet length');
            }

            $versions = [];

            for (; $position < $length; $position += 4) {
                $versions[] = self::readUint32($datagram, $position);
            }

            $offset = $length;

            return new VersionNegotiationPacket($destinationConnectionId, $sourceConnectionId, $versions);
        }

        self::assertVersion($version);

        $position = $start + 5;
        $destinationConnectionId = self::readConnectionId($datagram, $position);
        $sourceConnectionId = self::readConnectionId($datagram, $position);
        $type = LongPacketType::fromHeaderByte($firstByte);

        if ($type === LongPacketType::Retry) {
            $remaining = $length - $position;

            if ($remaining <= 16) {
                throw new QuicException('Truncated QUIC Retry packet');
            }

            $retryToken = \substr($datagram, $position, $remaining - 16);
            $integrityTag = \substr($datagram, $position + $remaining - 16, 16);
            $offset = $length;

            return new RetryPacket($version, $destinationConnectionId, $sourceConnectionId, $retryToken, $integrityTag);
        }

        $token = '';

        if ($type === LongPacketType::Initial) {
            $tokenLength = VarInt::decode($datagram, $position);

            if ($position + $tokenLength > $length) {
                throw new QuicException('Truncated QUIC Initial token');
            }

            $token = $tokenLength === 0 ? '' : \substr($datagram, $position, $tokenLength);
            $position += $tokenLength;
        }

        $lengthField = VarInt::decode($datagram, $position);

        if ($lengthField > $length - $position) {
            throw new QuicException('Truncated QUIC packet payload');
        }

        $packetEnd = $position + $lengthField;
        $packetNumberLength = ($firstByte & 0x03) + 1;

        if ($lengthField < $packetNumberLength) {
            throw new QuicException('QUIC packet length smaller than packet number');
        }

        $packetNumber = self::readPacketNumber($datagram, $position, $packetNumberLength);
        $position += $packetNumberLength;
        $payloadLength = $packetEnd - $position;
        $payload = $payloadLength === 0 ? '' : \substr($datagram, $position, $payloadLength);
        $offset = $packetEnd;

        return match ($type) {
            LongPacketType::Initial => new InitialPacket(
                $version,
                $destinationConnectionId,
                $sourceConnectionId,
                $token,
                $packetNumber,
                $payload,
                $packetNumberLength,
            ),
            LongPacketType::ZeroRtt => new ZeroRttPacket(
                $version,
                $destinationConnectionId,
                $sourceConnectionId,
                $packetNumber,
                $payload,
                $packetNumberLength,
            ),
            default => new HandshakePacket(
                $version,
                $destinationConnectionId,
                $sourceConnectionId,
                $packetNumber,
                $payload,
                $packetNumberLength,
            ),
        };
    }

    private static function decodeShort(string $datagram, int &$offset, int $destinationIdLength): ShortPacket
    {
        if ($destinationIdLength < 0 || $destinationIdLength > ConnectionId::MAX_LENGTH) {
            throw new InvalidArgumentException('Short header destination connection ID length must be between 0 and 20');
        }

        $length = \strlen($datagram);

        if ($offset + 1 + $destinationIdLength > $length) {
            throw new QuicException('Truncated QUIC short header');
        }

        $firstByte = \ord($datagram[$offset]);
        $position = $offset + 1;
        $destinationConnectionId = new ConnectionId(\substr($datagram, $position, $destinationIdLength));
        $position += $destinationIdLength;
        $packetNumberLength = ($firstByte & 0x03) + 1;

        if ($position + $packetNumberLength > $length) {
            throw new QuicException('Truncated QUIC short packet number');
        }

        $packetNumber = self::readPacketNumber($datagram, $position, $packetNumberLength);
        $position += $packetNumberLength;
        $payload = $position === $length ? '' : \substr($datagram, $position);
        $offset = $length;

        return new ShortPacket(
            $destinationConnectionId,
            $packetNumber,
            $payload,
            $packetNumberLength,
            ($firstByte & 0x20) !== 0,
            ($firstByte & 0x04) !== 0,
            ($firstByte >> 3) & 0x03,
        );
    }

    private static function readConnectionId(string $datagram, int &$position): ConnectionId
    {
        $total = \strlen($datagram);

        if ($position >= $total) {
            throw new QuicException('Truncated QUIC connection ID length');
        }

        $length = \ord($datagram[$position++]);

        if ($length > ConnectionId::MAX_LENGTH) {
            throw new QuicException('QUIC connection ID exceeds 20 bytes');
        }

        if ($position + $length > $total) {
            throw new QuicException('Truncated QUIC connection ID');
        }

        $bytes = $length === 0 ? '' : \substr($datagram, $position, $length);
        $position += $length;

        return new ConnectionId($bytes);
    }

    private static function readPacketNumber(string $datagram, int $position, int $length): int
    {
        $value = 0;

        for ($index = 0; $index < $length; $index++) {
            $value = ($value << 8) | \ord($datagram[$position + $index]);
        }

        return $value;
    }

    private static function readUint32(string $datagram, int $position): int
    {
        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('N', $datagram, $position);

        return $unpacked[1];
    }

    private static function assertVersion(int $version): void
    {
        if ($version !== self::VERSION_1 && $version !== self::VERSION_2) {
            throw new InvalidArgumentException('Unsupported QUIC version');
        }
    }
}
