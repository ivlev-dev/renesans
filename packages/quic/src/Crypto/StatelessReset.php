<?php

declare(strict_types=1);

namespace Renesans\Quic\Crypto;

use InvalidArgumentException;

/**
 * QUIC stateless reset token and packet helpers (RFC 9000 Section 10.3).
 */
final class StatelessReset
{
    public const int TOKEN_LENGTH = 16;
    public const int MIN_PACKET_LENGTH = 21;

    public static function createToken(string $secret, string $connectionIdBytes): string
    {
        if ($secret === '') {
            throw new InvalidArgumentException('Stateless reset secret must not be empty');
        }

        if ($connectionIdBytes === '') {
            throw new InvalidArgumentException('Connection ID must not be empty');
        }

        return \substr(
            \hash_hmac('sha256', "quic-stateless-reset\x00" . $connectionIdBytes, $secret, true),
            0,
            self::TOKEN_LENGTH,
        );
    }

    public static function verifyToken(string $secret, string $connectionIdBytes, string $token): bool
    {
        if ($secret === '' || $connectionIdBytes === '' || \strlen($token) !== self::TOKEN_LENGTH) {
            return false;
        }

        return \hash_equals(self::createToken($secret, $connectionIdBytes), $token);
    }

    /**
     * Builds a stateless reset datagram ending with the 16-byte reset token.
     *
     * The prefix is random-looking (fixed bit set, header form 0) so the
     * receiver can only identify the reset by the token tail.
     *
     * @param string|null $random optional deterministic prefix (at least 5 bytes) for tests
     */
    public static function createPacket(string $token, int $maxLength = 64, ?string $random = null): string
    {
        if (\strlen($token) !== self::TOKEN_LENGTH) {
            throw new InvalidArgumentException('Stateless reset token must be 16 bytes');
        }

        if ($maxLength < self::MIN_PACKET_LENGTH) {
            throw new InvalidArgumentException('Stateless reset packet must be at least 21 bytes');
        }

        if ($random === null) {
            $length = \random_int(self::MIN_PACKET_LENGTH, $maxLength);
            $prefix = \random_bytes($length - self::TOKEN_LENGTH);
        } else {
            $totalLength = \strlen($random) + self::TOKEN_LENGTH;

            if (\strlen($random) < self::MIN_PACKET_LENGTH - self::TOKEN_LENGTH) {
                throw new InvalidArgumentException('Stateless reset random prefix is too short');
            }

            if ($totalLength > $maxLength) {
                throw new InvalidArgumentException('Stateless reset packet exceeds maximum length');
            }

            $prefix = $random;
        }

        $prefix[0] = \chr(0x40 | (\ord($prefix[0]) & 0x3F));

        return $prefix . $token;
    }

    /**
     * Constant-time verification that a datagram carries the expected stateless
     * reset token and has a plausible short-header shape.
     */
    public static function matchesPacket(string $packet, string $expectedToken): bool
    {
        if (\strlen($expectedToken) !== self::TOKEN_LENGTH) {
            return false;
        }

        if (\strlen($packet) < self::MIN_PACKET_LENGTH) {
            return false;
        }

        if ((\ord($packet[0]) & 0xC0) !== 0x40) {
            return false;
        }

        return \hash_equals($expectedToken, \substr($packet, -self::TOKEN_LENGTH));
    }
}
