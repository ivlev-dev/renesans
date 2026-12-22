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
        $payload = self::payloadOf($packet);
        $packetNumber = self::packetNumberOf($packet);
        $header = PacketCodec::header($packet, \strlen($payload) + self::TAG_LENGTH);
        $nonce = self::nonceUnchecked($keys->iv, $packetNumber);
        $ciphertext = self::encrypt($payload, $keys->key, $nonce, $header->bytes);
        $bytes = $header->bytes . $ciphertext;

        if (\strlen($bytes) < $header->packetNumberOffset + 4 + self::SAMPLE_LENGTH) {
            throw new QuicException('QUIC packet is too short for header protection sample; pad the payload');
        }

        $sample = \substr($bytes, $header->packetNumberOffset + 4, self::SAMPLE_LENGTH);
        $mask = self::headerMaskUnchecked($sample, $keys->hpKey);
        $isLong = (\ord($bytes[0]) & 0x80) !== 0;
        $firstByte = \ord($bytes[0]) ^ (\ord($mask[0]) & ($isLong ? 0x0F : 0x1F));
        $bytes[0] = \pack('C', $firstByte);

        if ($header->packetNumberLength === 4) {
            $maskedNumber = \substr($bytes, $header->packetNumberOffset, 4)
                ^ \substr($mask, 1, 4);
            $bytes = \substr_replace($bytes, $maskedNumber, $header->packetNumberOffset, 4);

            return $bytes;
        }

        for ($index = 0; $index < $header->packetNumberLength; $index++) {
            $position = $header->packetNumberOffset + $index;
            $bytes[$position] = \pack('C', \ord($bytes[$position]) ^ \ord($mask[1 + $index]));
        }

        return $bytes;
    }

    public static function open(string $protectedPacket, PacketKeys $keys, int $shortDestinationIdLength = 0): Packet
    {
        $length = \strlen($protectedPacket);

        if ($length < 1) {
            throw new QuicException('Truncated QUIC packet');
        }

        $protectedFirst = \ord($protectedPacket[0]);
        $isLong = ($protectedFirst & 0x80) !== 0;
        $type = null;
        $version = 0;
        $sourceConnectionId = null;
        $token = '';

        if ($isLong) {
            if ($length < 5) {
                throw new QuicException('Truncated QUIC long header');
            }

            $version = self::readUint32($protectedPacket, 1);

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

            $position = 5;
            $destinationConnectionId = self::readConnectionId($protectedPacket, $position);
            $sourceConnectionId = self::readConnectionId($protectedPacket, $position);
            $token = '';

            if ($type === LongPacketType::Initial) {
                $tokenLength = VarInt::decode($protectedPacket, $position);
                $token = self::take($protectedPacket, $position, $tokenLength);
            }

            $lengthField = VarInt::decode($protectedPacket, $position);
            $packetNumberOffset = $position;

            if ($lengthField > $length - $packetNumberOffset) {
                throw new QuicException('Truncated QUIC protected payload');
            }

            $packetEnd = $packetNumberOffset + $lengthField;

            if ($packetEnd !== $length) {
                throw new QuicException('Trailing data after protected QUIC packet');
            }

            if ($packetNumberOffset + 4 + self::SAMPLE_LENGTH > $packetEnd) {
                throw new QuicException('QUIC packet is too short for header protection sample');
            }
        } else {
            if ($shortDestinationIdLength < 0 || $shortDestinationIdLength > ConnectionId::MAX_LENGTH) {
                throw new InvalidArgumentException('Short header destination connection ID length must be between 0 and 20');
            }

            $packetNumberOffset = 1 + $shortDestinationIdLength;

            if ($packetNumberOffset > $length) {
                throw new QuicException('Truncated QUIC short header');
            }

            $destinationConnectionId = new ConnectionId(\substr($protectedPacket, 1, $shortDestinationIdLength));
            $packetEnd = $length;

            if ($packetNumberOffset + 4 + self::SAMPLE_LENGTH > $packetEnd) {
                throw new QuicException('QUIC packet is too short for header protection sample');
            }
        }

        $sample = \substr($protectedPacket, $packetNumberOffset + 4, self::SAMPLE_LENGTH);
        $mask = self::headerMaskUnchecked($sample, $keys->hpKey);
        $unprotectedFirst = $protectedFirst ^ (\ord($mask[0]) & ($isLong ? 0x0F : 0x1F));
        $packetNumberLength = ($unprotectedFirst & 0x03) + 1;
        $payloadOffset = $packetNumberOffset + $packetNumberLength;

        if ($payloadOffset + self::TAG_LENGTH > $packetEnd) {
            throw new QuicException('Truncated QUIC packet number or tag');
        }

        if ($packetNumberLength === 4) {
            $packetNumberBytes = \substr($protectedPacket, $packetNumberOffset, 4) ^ \substr($mask, 1, 4);
            /** @var array{1: int} $unpackedNumber */
            $unpackedNumber = \unpack('N', $packetNumberBytes) ?: [1 => 0];
            $packetNumber = $unpackedNumber[1];
        } else {
            $packetNumberBytes = '';
            $packetNumber = 0;

            for ($index = 0; $index < $packetNumberLength; $index++) {
                $byte = \ord($protectedPacket[$packetNumberOffset + $index]) ^ \ord($mask[1 + $index]);
                $packetNumberBytes .= \pack('C', $byte);
                $packetNumber = ($packetNumber << 8) | $byte;
            }
        }

        $header = \substr($protectedPacket, 0, $packetNumberOffset) . $packetNumberBytes;
        $header[0] = \pack('C', $unprotectedFirst);
        $ciphertext = \substr($protectedPacket, $payloadOffset, $packetEnd - $payloadOffset);
        $nonce = self::nonceUnchecked($keys->iv, $packetNumber);
        $plaintext = self::decrypt($ciphertext, $keys->key, $nonce, $header);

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

        return match ($type) {
            LongPacketType::Initial => new InitialPacket(
                $version,
                $destinationConnectionId,
                $sourceConnectionId,
                $token,
                $packetNumber,
                $plaintext,
                $packetNumberLength,
            ),
            LongPacketType::ZeroRtt => new ZeroRttPacket(
                $version,
                $destinationConnectionId,
                $sourceConnectionId,
                $packetNumber,
                $plaintext,
                $packetNumberLength,
            ),
            default => new HandshakePacket(
                $version,
                $destinationConnectionId,
                $sourceConnectionId,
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

        return self::nonceUnchecked($iv, $packetNumber);
    }

    public static function headerMask(string $sample, string $hpKey): string
    {
        if (\strlen($sample) !== self::SAMPLE_LENGTH) {
            throw new InvalidArgumentException('Header protection sample must be 16 bytes');
        }

        if (\strlen($hpKey) !== 16) {
            throw new InvalidArgumentException('Header protection key must be 16 bytes');
        }

        return self::headerMaskUnchecked($sample, $hpKey);
    }

    private static function nonceUnchecked(string $iv, int $packetNumber): string
    {
        return $iv ^ ("\0\0\0\0" . \substr(\pack('J', $packetNumber), 4, 8));
    }

    private static function headerMaskUnchecked(string $sample, string $hpKey): string
    {
        $encrypted = \openssl_encrypt(
            $sample,
            'aes-128-ecb',
            $hpKey,
            \OPENSSL_RAW_DATA | \OPENSSL_NO_PADDING,
        );

        if ($encrypted === false || \strlen($encrypted) < 5) {
            throw new QuicException('Failed to calculate header protection mask');
        }

        return \substr($encrypted, 0, 5);
    }

    private static function encrypt(string $plaintext, string $key, string $nonce, string $associatedData): string
    {
        $tag = '';
        $ciphertext = \openssl_encrypt(
            $plaintext,
            'aes-128-gcm',
            $key,
            \OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $associatedData,
            self::TAG_LENGTH,
        );

        if ($ciphertext === false || \strlen($tag) !== self::TAG_LENGTH) {
            throw new QuicException('Failed to encrypt QUIC packet');
        }

        return $ciphertext . $tag;
    }

    private static function decrypt(string $ciphertext, string $key, string $nonce, string $associatedData): string
    {
        if (\strlen($ciphertext) < self::TAG_LENGTH) {
            throw new QuicException('Truncated QUIC packet tag');
        }

        $tag = \substr($ciphertext, -self::TAG_LENGTH);
        $payload = \substr($ciphertext, 0, -self::TAG_LENGTH);
        $plaintext = \openssl_decrypt(
            $payload,
            'aes-128-gcm',
            $key,
            \OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $associatedData,
        );

        if ($plaintext === false) {
            throw new QuicException('QUIC packet authentication failed');
        }

        return $plaintext;
    }

    private static function payloadOf(Packet $packet): string
    {
        return match (true) {
            $packet instanceof InitialPacket,
            $packet instanceof ZeroRttPacket,
            $packet instanceof HandshakePacket,
            $packet instanceof ShortPacket => $packet->payload,
            default => throw new InvalidArgumentException('Packet type cannot be protected'),
        };
    }

    private static function packetNumberOf(Packet $packet): int
    {
        return match (true) {
            $packet instanceof InitialPacket,
            $packet instanceof ZeroRttPacket,
            $packet instanceof HandshakePacket,
            $packet instanceof ShortPacket => $packet->packetNumber,
            default => throw new InvalidArgumentException('Packet type cannot be protected'),
        };
    }

    private static function readConnectionId(string $packet, int &$position): ConnectionId
    {
        if ($position >= \strlen($packet)) {
            throw new QuicException('Truncated QUIC connection ID length');
        }

        $length = \ord($packet[$position++]);

        if ($length > ConnectionId::MAX_LENGTH) {
            throw new QuicException('QUIC connection ID exceeds 20 bytes');
        }

        return new ConnectionId(self::take($packet, $position, $length));
    }

    private static function take(string $data, int &$offset, int $length): string
    {
        if ($length < 0 || $offset + $length > \strlen($data)) {
            throw new QuicException('Truncated QUIC packet field');
        }

        $bytes = \substr($data, $offset, $length);
        $offset += $length;

        return $bytes;
    }

    private static function readUint32(string $data, int $offset): int
    {
        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('N', \substr($data, $offset, 4)) ?: [1 => 0];

        return $unpacked[1];
    }
}
