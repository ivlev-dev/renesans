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
        if ($packet instanceof InitialPacket) {
            $payload = $packet->payload;
            $packetNumber = $packet->packetNumber;
            $packetNumberLength = $packet->packetNumberLength;
            $headerBytes = PacketCodec::headerBytes($packet, \strlen($payload) + self::TAG_LENGTH);
        } elseif ($packet instanceof HandshakePacket) {
            $payload = $packet->payload;
            $packetNumber = $packet->packetNumber;
            $packetNumberLength = $packet->packetNumberLength;
            $headerBytes = PacketCodec::headerBytes($packet, \strlen($payload) + self::TAG_LENGTH);
        } elseif ($packet instanceof ZeroRttPacket) {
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
        $iv = $keys->iv;

        if ($packetNumber <= 0xFFFF_FFFF) {
            $nonce = $iv ^ ("\0\0\0\0\0\0\0\0" . \pack('N', $packetNumber));
        } else {
            $nonce = $iv ^ ("\0\0\0\0" . \substr(\pack('J', $packetNumber), 4, 8));
        }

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
        $bytes = $headerBytes . $ciphertext;
        $sample = \substr($bytes, $packetNumberOffset + 4, self::SAMPLE_LENGTH);
        $mask = \openssl_encrypt(
            $sample,
            'aes-128-ecb',
            $keys->hpKey,
            \OPENSSL_RAW_DATA | \OPENSSL_NO_PADDING,
        );

        if ($mask === false || \strlen($mask) < self::SAMPLE_LENGTH) {
            throw new QuicException('Failed to calculate header protection mask');
        }

        $bytes[0] = \chr(\ord($bytes[0]) ^ (\ord($mask[0]) & ($isLong ? 0x0F : 0x1F)));

        if ($packetNumberLength === 4) {
            $bytes[$packetNumberOffset] = \chr(\ord($bytes[$packetNumberOffset]) ^ \ord($mask[1]));
            $bytes[$packetNumberOffset + 1] = \chr(\ord($bytes[$packetNumberOffset + 1]) ^ \ord($mask[2]));
            $bytes[$packetNumberOffset + 2] = \chr(\ord($bytes[$packetNumberOffset + 2]) ^ \ord($mask[3]));
            $bytes[$packetNumberOffset + 3] = \chr(\ord($bytes[$packetNumberOffset + 3]) ^ \ord($mask[4]));
        } else {
            for ($index = 0; $index < $packetNumberLength; $index++) {
                $position = $packetNumberOffset + $index;
                $bytes[$position] = \chr(\ord($bytes[$position]) ^ \ord($mask[1 + $index]));
            }
        }

        return $bytes;
    }

    /**
     * Fast path for QuicConnection: validates/decrypts a packet without building
     * destination/token metadata and optional Packet objects.
     *
     * @return array{payload: string, packetNumber: int, sourceConnectionId: ?ConnectionId}
     */
    public static function openRaw(
        string $protectedPacket,
        PacketKeys $keys,
        int $shortDestinationIdLength = 0,
        bool $needSourceConnectionId = false,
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

            $position = 5;

            if ($position >= $length) {
                throw new QuicException('Truncated QUIC connection ID length');
            }

            $destinationLength = \ord($protectedPacket[$position++]);

            if ($destinationLength > ConnectionId::MAX_LENGTH) {
                throw new QuicException('QUIC connection ID exceeds 20 bytes');
            }

            if ($position + $destinationLength > $length) {
                throw new QuicException('Truncated QUIC packet field');
            }

            $position += $destinationLength;

            if ($position >= $length) {
                throw new QuicException('Truncated QUIC connection ID length');
            }

            $sourceLength = \ord($protectedPacket[$position++]);

            if ($sourceLength > ConnectionId::MAX_LENGTH) {
                throw new QuicException('QUIC connection ID exceeds 20 bytes');
            }

            if ($position + $sourceLength > $length) {
                throw new QuicException('Truncated QUIC packet field');
            }

            if ($needSourceConnectionId) {
                $sourceConnectionId = new ConnectionId(\substr($protectedPacket, $position, $sourceLength));
            }

            $position += $sourceLength;

            if ($type === LongPacketType::Initial) {
                $tokenLength = VarInt::decode($protectedPacket, $position);

                if ($position + $tokenLength > $length) {
                    throw new QuicException('Truncated QUIC packet field');
                }

                $position += $tokenLength;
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

            $packetEnd = $length;

            if ($packetNumberOffset + 4 + self::SAMPLE_LENGTH > $packetEnd) {
                throw new QuicException('QUIC packet is too short for header protection sample');
            }
        }

        $sample = \substr($protectedPacket, $packetNumberOffset + 4, self::SAMPLE_LENGTH);
        $mask = \openssl_encrypt(
            $sample,
            'aes-128-ecb',
            $keys->hpKey,
            \OPENSSL_RAW_DATA | \OPENSSL_NO_PADDING,
        );

        if ($mask === false || \strlen($mask) < self::SAMPLE_LENGTH) {
            throw new QuicException('Failed to calculate header protection mask');
        }

        $unprotectedFirst = $protectedFirst ^ (\ord($mask[0]) & ($isLong ? 0x0F : 0x1F));
        $packetNumberLength = ($unprotectedFirst & 0x03) + 1;
        $payloadOffset = $packetNumberOffset + $packetNumberLength;

        if ($payloadOffset + self::TAG_LENGTH > $packetEnd) {
            throw new QuicException('Truncated QUIC packet number or tag');
        }

        if ($packetNumberLength === 4) {
            $b0 = \ord($protectedPacket[$packetNumberOffset]) ^ \ord($mask[1]);
            $b1 = \ord($protectedPacket[$packetNumberOffset + 1]) ^ \ord($mask[2]);
            $b2 = \ord($protectedPacket[$packetNumberOffset + 2]) ^ \ord($mask[3]);
            $b3 = \ord($protectedPacket[$packetNumberOffset + 3]) ^ \ord($mask[4]);
            $packetNumber = ($b0 << 24) | ($b1 << 16) | ($b2 << 8) | $b3;
            $packetNumberBytes = \chr($b0) . \chr($b1) . \chr($b2) . \chr($b3);
        } elseif ($packetNumberLength === 1) {
            $b0 = \ord($protectedPacket[$packetNumberOffset]) ^ \ord($mask[1]);
            $packetNumber = $b0;
            $packetNumberBytes = \chr($b0);
        } elseif ($packetNumberLength === 2) {
            $b0 = \ord($protectedPacket[$packetNumberOffset]) ^ \ord($mask[1]);
            $b1 = \ord($protectedPacket[$packetNumberOffset + 1]) ^ \ord($mask[2]);
            $packetNumber = ($b0 << 8) | $b1;
            $packetNumberBytes = \chr($b0) . \chr($b1);
        } else {
            $b0 = \ord($protectedPacket[$packetNumberOffset]) ^ \ord($mask[1]);
            $b1 = \ord($protectedPacket[$packetNumberOffset + 1]) ^ \ord($mask[2]);
            $b2 = \ord($protectedPacket[$packetNumberOffset + 2]) ^ \ord($mask[3]);
            $packetNumber = ($b0 << 16) | ($b1 << 8) | $b2;
            $packetNumberBytes = \chr($b0) . \chr($b1) . \chr($b2);
        }

        $header = \chr($unprotectedFirst)
            . \substr($protectedPacket, 1, $packetNumberOffset - 1)
            . $packetNumberBytes;

        $nonce = $keys->iv ^ ("\0\0\0\0\0\0\0\0" . \pack('N', $packetNumber));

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

        return [
            'payload' => $plaintext,
            'packetNumber' => $packetNumber,
            'sourceConnectionId' => $sourceConnectionId,
        ];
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

            $position = 5;

            if ($position >= $length) {
                throw new QuicException('Truncated QUIC connection ID length');
            }

            $destinationLength = \ord($protectedPacket[$position++]);

            if ($destinationLength > ConnectionId::MAX_LENGTH) {
                throw new QuicException('QUIC connection ID exceeds 20 bytes');
            }

            if ($position + $destinationLength > $length) {
                throw new QuicException('Truncated QUIC packet field');
            }

            $destinationConnectionId = new ConnectionId(\substr($protectedPacket, $position, $destinationLength));
            $position += $destinationLength;

            if ($position >= $length) {
                throw new QuicException('Truncated QUIC connection ID length');
            }

            $sourceLength = \ord($protectedPacket[$position++]);

            if ($sourceLength > ConnectionId::MAX_LENGTH) {
                throw new QuicException('QUIC connection ID exceeds 20 bytes');
            }

            if ($position + $sourceLength > $length) {
                throw new QuicException('Truncated QUIC packet field');
            }

            $sourceConnectionId = new ConnectionId(\substr($protectedPacket, $position, $sourceLength));
            $position += $sourceLength;

            if ($type === LongPacketType::Initial) {
                $tokenLength = VarInt::decode($protectedPacket, $position);

                if ($position + $tokenLength > $length) {
                    throw new QuicException('Truncated QUIC packet field');
                }

                $token = \substr($protectedPacket, $position, $tokenLength);
                $position += $tokenLength;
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
        $mask = \openssl_encrypt(
            $sample,
            'aes-128-ecb',
            $keys->hpKey,
            \OPENSSL_RAW_DATA | \OPENSSL_NO_PADDING,
        );

        if ($mask === false || \strlen($mask) < self::SAMPLE_LENGTH) {
            throw new QuicException('Failed to calculate header protection mask');
        }

        $unprotectedFirst = $protectedFirst ^ (\ord($mask[0]) & ($isLong ? 0x0F : 0x1F));
        $packetNumberLength = ($unprotectedFirst & 0x03) + 1;
        $payloadOffset = $packetNumberOffset + $packetNumberLength;

        if ($payloadOffset + self::TAG_LENGTH > $packetEnd) {
            throw new QuicException('Truncated QUIC packet number or tag');
        }

        if ($packetNumberLength === 4) {
            $b0 = \ord($protectedPacket[$packetNumberOffset]) ^ \ord($mask[1]);
            $b1 = \ord($protectedPacket[$packetNumberOffset + 1]) ^ \ord($mask[2]);
            $b2 = \ord($protectedPacket[$packetNumberOffset + 2]) ^ \ord($mask[3]);
            $b3 = \ord($protectedPacket[$packetNumberOffset + 3]) ^ \ord($mask[4]);
            $packetNumber = ($b0 << 24) | ($b1 << 16) | ($b2 << 8) | $b3;
            $packetNumberBytes = \chr($b0) . \chr($b1) . \chr($b2) . \chr($b3);
        } elseif ($packetNumberLength === 1) {
            $b0 = \ord($protectedPacket[$packetNumberOffset]) ^ \ord($mask[1]);
            $packetNumber = $b0;
            $packetNumberBytes = \chr($b0);
        } elseif ($packetNumberLength === 2) {
            $b0 = \ord($protectedPacket[$packetNumberOffset]) ^ \ord($mask[1]);
            $b1 = \ord($protectedPacket[$packetNumberOffset + 1]) ^ \ord($mask[2]);
            $packetNumber = ($b0 << 8) | $b1;
            $packetNumberBytes = \chr($b0) . \chr($b1);
        } else {
            $b0 = \ord($protectedPacket[$packetNumberOffset]) ^ \ord($mask[1]);
            $b1 = \ord($protectedPacket[$packetNumberOffset + 1]) ^ \ord($mask[2]);
            $b2 = \ord($protectedPacket[$packetNumberOffset + 2]) ^ \ord($mask[3]);
            $packetNumber = ($b0 << 16) | ($b1 << 8) | $b2;
            $packetNumberBytes = \chr($b0) . \chr($b1) . \chr($b2);
        }

        $header = \chr($unprotectedFirst)
            . \substr($protectedPacket, 1, $packetNumberOffset - 1)
            . $packetNumberBytes;

        $iv = $keys->iv;

        $nonce = $iv ^ ("\0\0\0\0\0\0\0\0" . \pack('N', $packetNumber));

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

        if ($packetNumber <= 0xFFFF_FFFF) {
            return $iv ^ ("\0\0\0\0\0\0\0\0" . \pack('N', $packetNumber));
        }

        return $iv ^ ("\0\0\0\0" . \substr(\pack('J', $packetNumber), 4, 8));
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
