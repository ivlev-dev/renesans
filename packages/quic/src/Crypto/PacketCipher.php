<?php

declare(strict_types=1);

namespace Renesans\Quic\Crypto;

use InvalidArgumentException;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Packet\HandshakePacket;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\Packet\LongPacketType;
use Renesans\Quic\Packet\Packet;
use Renesans\Quic\Packet\ShortPacket;
use Renesans\Quic\Packet\ZeroRttPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\PacketNumber;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

/**
 * AES-128-GCM QUIC v1 packet protection and header protection (RFC 9001 Section 5).
 */
final class PacketCipher
{
    private const int TAG_LENGTH = 16;
    private const int SAMPLE_LENGTH = 16;

    public static function protect(Packet $packet, PacketKeys $keys): string
    {
        if (
            $packet instanceof InitialPacket
            || $packet instanceof HandshakePacket
            || $packet instanceof ZeroRttPacket
        ) {
            $payload = $packet->payload;
            $packetNumber = $packet->packetNumber;
            $packetNumberLength = $packet->packetNumberLength;
            $headerBytes = PacketCodec::headerBytes($packet, \strlen($payload) + self::TAG_LENGTH);
        } elseif ($packet instanceof ShortPacket) {
            $payload = $packet->payload;
            $packetNumber = $packet->packetNumber;
            $packetNumberLength = $packet->packetNumberLength;
            $headerBytes = PacketCodec::headerBytes($packet);
        } else {
            throw new InvalidArgumentException('Packet type cannot be protected');
        }

        return self::protectRaw(
            $headerBytes,
            $payload,
            $packetNumber,
            $packetNumberLength,
            !$packet instanceof ShortPacket,
            $keys,
        );
    }

    public static function protectRaw(
        string $headerBytes,
        string $payload,
        int $packetNumber,
        int $packetNumberLength,
        bool $isLong,
        PacketKeys $keys,
    ): string {
        if ($packetNumber < 0 || $packetNumber > PacketNumber::MAX) {
            throw new InvalidArgumentException('Packet number is out of range');
        }

        if ($packetNumberLength < 1 || $packetNumberLength > 4) {
            throw new InvalidArgumentException('Packet number length must be between 1 and 4 bytes');
        }

        if ($headerBytes === '' || \strlen($headerBytes) < $packetNumberLength) {
            throw new InvalidArgumentException('QUIC header is shorter than the packet number field');
        }

        if ((ord($headerBytes[0]) & 0x40) === 0) {
            throw new InvalidArgumentException('QUIC fixed bit must be set');
        }

        $nonce = self::buildNonce($keys->iv, $packetNumber);
        $tag = '';
        $ciphertext = \openssl_encrypt(
            $payload,
            'aes-128-gcm',
            $keys->key,
            \OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $headerBytes,
            self::TAG_LENGTH,
        );

        if ($ciphertext === false || \strlen($tag) !== self::TAG_LENGTH) {
            throw new QuicException('Failed to encrypt QUIC packet');
        }

        $packetNumberOffset = \strlen($headerBytes) - $packetNumberLength;

        if (\strlen($ciphertext) + self::TAG_LENGTH < 4 + self::SAMPLE_LENGTH - $packetNumberLength) {
            throw new QuicException('QUIC packet is too short for header protection sample; pad the payload');
        }

        $ciphertext .= $tag;
        $sample = \substr($ciphertext, 4 - $packetNumberLength, self::SAMPLE_LENGTH);
        $mask = self::headerMaskUnchecked($sample, $keys->hpKey);
        $protectedHeader = self::applyHeaderProtection(
            $headerBytes,
            $packetNumberOffset,
            $packetNumberLength,
            $mask,
            $isLong,
        );

        return $protectedHeader . $ciphertext;
    }

    /**
     * Fast path for QuicConnection: validates/decrypts a packet without building
     * destination/token metadata and optional Packet objects.
     *
     * @return array{payload: string, packetNumber: int, sourceConnectionId: ?ConnectionId, keyPhase: bool, reservedBits: int}
     */
    public static function openRaw(
        string $protectedPacket,
        PacketKeys $keys,
        int $shortDestinationIdLength = 0,
        bool $needSourceConnectionId = false,
        int $largestReceived = -1,
    ): array {
        $length = \strlen($protectedPacket);

        if ($length < 1) {
            throw new QuicException('Truncated QUIC packet');
        }

        $protectedFirst = \ord($protectedPacket[0]);
        $isLong = ($protectedFirst & 0x80) !== 0;
        $type = null;
        $version = 0;
        $sourceConnectionId = null;

        if ($isLong) {
            $type = self::parseLongVersion($protectedPacket, $length, $protectedFirst, $version);
            $position = 5;
            $destinationLength = self::readConnectionIdLength($protectedPacket, $length, $position);
            $position += $destinationLength;
            $sourceLength = self::readConnectionIdLength($protectedPacket, $length, $position);

            if ($needSourceConnectionId) {
                $sourceConnectionId = new ConnectionId(\substr($protectedPacket, $position, $sourceLength));
            }

            $position += $sourceLength;

            if ($type === LongPacketType::Initial) {
                self::readInitialToken($protectedPacket, $length, $position, false);
            }

            $packetNumberOffset = $position;
            $packetEnd = self::longPacketEnd($protectedPacket, $length, $packetNumberOffset);
        } else {
            $packetNumberOffset = self::shortPacketNumberOffset($length, $shortDestinationIdLength);
            $packetEnd = $length;
            self::assertSampleWindow($packetNumberOffset, $packetEnd);
        }

        $unprotectedFirst = 0;
        $packetNumber = 0;
        $plaintext = self::unprotectAndDecrypt(
            $protectedPacket,
            $keys,
            $protectedFirst,
            $isLong,
            $packetNumberOffset,
            $packetEnd,
            $largestReceived,
            $unprotectedFirst,
            $packetNumber,
        );

        return [
            'payload' => $plaintext,
            'packetNumber' => $packetNumber,
            'sourceConnectionId' => $sourceConnectionId,
            'keyPhase' => !$isLong && ($unprotectedFirst & 0x04) !== 0,
            'reservedBits' => $isLong ? (($unprotectedFirst >> 2) & 0x03) : (($unprotectedFirst >> 3) & 0x03),
        ];
    }

    public static function open(
        string $protectedPacket,
        PacketKeys $keys,
        int $shortDestinationIdLength = 0,
        int $largestReceived = -1,
    ): Packet {
        $length = \strlen($protectedPacket);

        if ($length < 1) {
            throw new QuicException('Truncated QUIC packet');
        }

        $protectedFirst = \ord($protectedPacket[0]);
        $isLong = ($protectedFirst & 0x80) !== 0;

        if ($isLong) {
            $version = 0;
            $type = self::parseLongVersion($protectedPacket, $length, $protectedFirst, $version);
            $position = 5;
            $destinationLength = self::readConnectionIdLength($protectedPacket, $length, $position);
            $destinationConnectionId = new ConnectionId(\substr($protectedPacket, $position, $destinationLength));
            $position += $destinationLength;
            $sourceLength = self::readConnectionIdLength($protectedPacket, $length, $position);
            $sourceConnectionId = new ConnectionId(\substr($protectedPacket, $position, $sourceLength));
            $position += $sourceLength;
            $token = '';

            if ($type === LongPacketType::Initial) {
                $token = self::readInitialToken($protectedPacket, $length, $position, true) ?? '';
            }

            $packetNumberOffset = $position;
            $packetEnd = self::longPacketEnd($protectedPacket, $length, $packetNumberOffset);
        } else {
            $packetNumberOffset = self::shortPacketNumberOffset($length, $shortDestinationIdLength);
            $destinationConnectionId = new ConnectionId(\substr($protectedPacket, 1, $shortDestinationIdLength));
            $packetEnd = $length;
            self::assertSampleWindow($packetNumberOffset, $packetEnd);
            $type = null;
            $version = 0;
            $sourceConnectionId = null;
            $token = '';
        }

        $unprotectedFirst = 0;
        $packetNumber = 0;
        $plaintext = self::unprotectAndDecrypt(
            $protectedPacket,
            $keys,
            $protectedFirst,
            $isLong,
            $packetNumberOffset,
            $packetEnd,
            $largestReceived,
            $unprotectedFirst,
            $packetNumber,
        );
        $packetNumberLength = ($unprotectedFirst & 0x03) + 1;

        if (!$isLong) {
            return new ShortPacket(
                $destinationConnectionId,
                $packetNumber,
                $plaintext,
                $packetNumberLength,
                ($unprotectedFirst & 0x20) !== 0,
                ($unprotectedFirst & 0x04) !== 0,
                ($unprotectedFirst >> 3) & 0x03,
            );
        }

        return self::createLongPacket(
            $type,
            $version,
            $destinationConnectionId,
            $sourceConnectionId,
            $token,
            $packetNumber,
            $plaintext,
            $packetNumberLength,
        );
    }

    private static function buildNonce(string $iv, int $packetNumber): string
    {
        if ($packetNumber <= 0xFFFF_FFFF) {
            return $iv ^ ("\0\0\0\0\0\0\0\0" . \pack('N', $packetNumber));
        }

        return $iv ^ ("\0\0\0\0" . \pack('J', $packetNumber));
    }

    private static function applyHeaderProtection(
        string $bytes,
        int $packetNumberOffset,
        int $packetNumberLength,
        string $mask,
        bool $isLong,
    ): string {
        $bytes[0] = \chr(\ord($bytes[0]) ^ (\ord($mask[0]) & ($isLong ? 0x0F : 0x1F)));

        if ($packetNumberLength === 4) {
            $bytes[$packetNumberOffset] = \chr(\ord($bytes[$packetNumberOffset]) ^ \ord($mask[1]));
            $bytes[$packetNumberOffset + 1] = \chr(\ord($bytes[$packetNumberOffset + 1]) ^ \ord($mask[2]));
            $bytes[$packetNumberOffset + 2] = \chr(\ord($bytes[$packetNumberOffset + 2]) ^ \ord($mask[3]));
            $bytes[$packetNumberOffset + 3] = \chr(\ord($bytes[$packetNumberOffset + 3]) ^ \ord($mask[4]));

            return $bytes;
        }

        for ($index = 0; $index < $packetNumberLength; $index++) {
            $position = $packetNumberOffset + $index;
            $bytes[$position] = \chr(\ord($bytes[$position]) ^ \ord($mask[1 + $index]));
        }

        return $bytes;
    }

    private static function parseLongVersion(
        string $protectedPacket,
        int $length,
        int $protectedFirst,
        int &$version,
    ): LongPacketType {
        if ($length < 5) {
            throw new QuicException('Truncated QUIC long header');
        }

        /** @var array{1: int} $unpackedVersion */
        $unpackedVersion = \unpack('N', $protectedPacket, 1);
        $version = $unpackedVersion[1];

        if ($version === 0) {
            throw new QuicException('Version Negotiation packets are not protected');
        }

        if ($version !== PacketCodec::VERSION_1 && $version !== PacketCodec::VERSION_2) {
            throw new QuicException('Unsupported QUIC version');
        }

        $type = LongPacketType::fromHeaderByte($protectedFirst);

        if ($type === LongPacketType::Retry) {
            throw new QuicException('Retry packets are not protected');
        }

        return $type;
    }

    private static function readConnectionIdLength(string $protectedPacket, int $length, int &$position): int
    {
        if ($position >= $length) {
            throw new QuicException('Truncated QUIC connection ID length');
        }

        $idLength = \ord($protectedPacket[$position++]);

        if ($idLength > ConnectionId::MAX_LENGTH) {
            throw new QuicException('QUIC connection ID exceeds 20 bytes');
        }

        if ($position + $idLength > $length) {
            throw new QuicException('Truncated QUIC packet field');
        }

        return $idLength;
    }

    private static function readInitialToken(
        string $protectedPacket,
        int $length,
        int &$position,
        bool $capture,
    ): ?string {
        $tokenLength = VarInt::decode($protectedPacket, $position);

        if ($position + $tokenLength > $length) {
            throw new QuicException('Truncated QUIC packet field');
        }

        $token = $capture ? \substr($protectedPacket, $position, $tokenLength) : null;
        $position += $tokenLength;

        return $token;
    }

    private static function longPacketEnd(string $protectedPacket, int $length, int &$packetNumberOffset): int
    {
        $lengthField = VarInt::decode($protectedPacket, $packetNumberOffset);

        if ($lengthField > $length - $packetNumberOffset) {
            throw new QuicException('Truncated QUIC protected payload');
        }

        $packetEnd = $packetNumberOffset + $lengthField;

        if ($packetEnd !== $length) {
            throw new QuicException('Trailing data after protected QUIC packet');
        }

        self::assertSampleWindow($packetNumberOffset, $packetEnd);

        return $packetEnd;
    }

    private static function shortPacketNumberOffset(int $length, int $shortDestinationIdLength): int
    {
        if ($shortDestinationIdLength < 0 || $shortDestinationIdLength > ConnectionId::MAX_LENGTH) {
            throw new InvalidArgumentException('Short header destination connection ID length must be between 0 and 20');
        }

        $packetNumberOffset = 1 + $shortDestinationIdLength;

        if ($packetNumberOffset > $length) {
            throw new QuicException('Truncated QUIC short header');
        }

        return $packetNumberOffset;
    }

    private static function assertSampleWindow(int $packetNumberOffset, int $packetEnd): void
    {
        if ($packetNumberOffset + 4 + self::SAMPLE_LENGTH > $packetEnd) {
            throw new QuicException('QUIC packet is too short for header protection sample');
        }
    }

    /**
     * @param int<0, 255> $protectedFirst
     */
    private static function unprotectAndDecrypt(
        string $protectedPacket,
        PacketKeys $keys,
        int $protectedFirst,
        bool $isLong,
        int $packetNumberOffset,
        int $packetEnd,
        int $largestReceived,
        int &$unprotectedFirst,
        int &$packetNumber,
    ): string {
        $sample = \substr($protectedPacket, $packetNumberOffset + 4, self::SAMPLE_LENGTH);
        $mask = self::headerMaskUnchecked($sample, $keys->hpKey);
        $first = $protectedFirst ^ (\ord($mask[0]) & ($isLong ? 0x0F : 0x1F));
        $unprotectedFirst = $first;
        $packetNumberLength = ($first & 0x03) + 1;
        $payloadOffset = $packetNumberOffset + $packetNumberLength;

        if ($payloadOffset + self::TAG_LENGTH > $packetEnd) {
            throw new QuicException('Truncated QUIC packet number or tag');
        }

        $packetNumberBytes = self::unprotectPacketNumberBytes(
            $protectedPacket,
            $packetNumberOffset,
            $mask,
            $packetNumberLength,
            $largestReceived,
            $packetNumber,
        );
        $header = \chr($first)
            . \substr($protectedPacket, 1, $packetNumberOffset - 1)
            . $packetNumberBytes;
        $nonce = self::buildNonce($keys->iv, $packetNumber);
        $tag = \substr($protectedPacket, $packetEnd - self::TAG_LENGTH, self::TAG_LENGTH);
        $ciphertext = \substr(
            $protectedPacket,
            $payloadOffset,
            $packetEnd - $payloadOffset - self::TAG_LENGTH,
        );
        $plaintext = \openssl_decrypt(
            $ciphertext,
            'aes-128-gcm',
            $keys->key,
            \OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $header,
        );

        if ($plaintext === false) {
            throw new QuicException('QUIC packet authentication failed');
        }

        if (($first & 0x40) === 0) {
            throw new QuicException('QUIC fixed bit is not set', 0x0A);
        }

        if (($isLong && ($first & 0x0C) !== 0) || (!$isLong && ($first & 0x18) !== 0)) {
            throw new QuicException('QUIC reserved bits must be zero', 0x0A);
        }

        return $plaintext;
    }

    private static function unprotectPacketNumberBytes(
        string $protectedPacket,
        int $packetNumberOffset,
        string $mask,
        int $packetNumberLength,
        int $largestReceived,
        int &$packetNumber,
    ): string {
        $bytes = '';

        for ($index = 0; $index < $packetNumberLength; $index++) {
            $bytes .= \chr(\ord($protectedPacket[$packetNumberOffset + $index]) ^ \ord($mask[1 + $index]));
        }

        $packetNumber = PacketNumber::decode($bytes, $largestReceived);

        return $bytes;
    }

    private static function createLongPacket(
        ?LongPacketType $type,
        int $version,
        ConnectionId $destinationConnectionId,
        ?ConnectionId $sourceConnectionId,
        string $token,
        int $packetNumber,
        string $plaintext,
        int $packetNumberLength,
    ): Packet {
        $source = $sourceConnectionId ?? ConnectionId::empty();

        return match ($type) {
            LongPacketType::Initial => new InitialPacket(
                $version,
                $destinationConnectionId,
                $source,
                $token,
                $packetNumber,
                $plaintext,
                $packetNumberLength,
            ),
            LongPacketType::ZeroRtt => new ZeroRttPacket(
                $version,
                $destinationConnectionId,
                $source,
                $packetNumber,
                $plaintext,
                $packetNumberLength,
            ),
            default => new HandshakePacket(
                $version,
                $destinationConnectionId,
                $source,
                $packetNumber,
                $plaintext,
                $packetNumberLength,
            ),
        };
    }

    public static function nonce(string $iv, int $packetNumber): string
    {
        if (\strlen($iv) !== 12) {
            throw new InvalidArgumentException('QUIC packet IV must be 12 bytes');
        }

        if ($packetNumber < 0 || $packetNumber > PacketNumber::MAX) {
            throw new InvalidArgumentException('Packet number is out of range');
        }

        return self::buildNonce($iv, $packetNumber);
    }

    public static function headerMask(string $sample, string $hpKey): string
    {
        if (\strlen($sample) !== self::SAMPLE_LENGTH) {
            throw new InvalidArgumentException('Header protection sample must be 16 bytes');
        }

        if (\strlen($hpKey) !== 16) {
            throw new InvalidArgumentException('Header protection key must be 16 bytes');
        }

        return \substr(self::headerMaskUnchecked($sample, $hpKey), 0, 5);
    }

    private static function headerMaskUnchecked(string $sample, string $hpKey): string
    {
        $encrypted = \openssl_encrypt(
            $sample,
            'aes-128-ecb',
            $hpKey,
            \OPENSSL_RAW_DATA | \OPENSSL_NO_PADDING,
        );

        if ($encrypted === false || \strlen($encrypted) < self::SAMPLE_LENGTH) {
            throw new QuicException('Failed to calculate header protection mask');
        }

        return $encrypted;
    }
}
