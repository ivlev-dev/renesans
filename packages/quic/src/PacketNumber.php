<?php

declare(strict_types=1);

namespace Renesans\Quic;

use InvalidArgumentException;

/**
 * Packet number encoding and decoding (RFC 9000 Section 17.1 and Appendix A).
 */
final class PacketNumber
{
    public const int MAX = 4_611_686_018_427_387_903;

    public static function fieldLength(int $full, int $largestAcknowledged): int
    {
        if ($full < 0 || $full > self::MAX) {
            throw new InvalidArgumentException('Packet number must be between 0 and 2^62 - 1');
        }

        if ($largestAcknowledged < -1 || $largestAcknowledged > self::MAX) {
            throw new InvalidArgumentException('Largest acknowledged packet number must be between -1 and 2^62 - 1');
        }

        $unacknowledged = $full - $largestAcknowledged;

        if ($unacknowledged < 1) {
            $unacknowledged = 1;
        }

        $bits = 0;
        $value = $unacknowledged;

        while ($value > 0) {
            $bits++;
            $value >>= 1;
        }

        $length = \intdiv($bits + 2 + 7, 8);

        return \max(1, \min(4, $length));
    }

    public static function encode(int $full, int $largestAcknowledged): string
    {
        $length = self::fieldLength($full, $largestAcknowledged);

        return self::encodeWithLength($full, $length);
    }

    public static function encodeWithLength(int $full, int $length): string
    {
        if ($full < 0 || $full > self::MAX) {
            throw new InvalidArgumentException('Packet number must be between 0 and 2^62 - 1');
        }

        if ($length < 1 || $length > 4) {
            throw new InvalidArgumentException('Packet number length must be between 1 and 4 bytes');
        }

        $packed = \pack('N', $full & 0xFFFF_FFFF);

        return $length === 4 ? $packed : \substr($packed, -$length);
    }

    public static function decode(string $bytes, int $largestReceived): int
    {
        $length = \strlen($bytes);

        if ($length < 1 || $length > 4) {
            throw new InvalidArgumentException('Packet number encoding must be 1..4 bytes');
        }

        if ($largestReceived < -1 || $largestReceived > self::MAX) {
            throw new InvalidArgumentException('Largest received packet number must be between -1 and 2^62 - 1');
        }

        $truncated = 0;

        for ($index = 0; $index < $length; $index++) {
            $truncated = ($truncated << 8) | \ord($bytes[$index]);
        }

        $expected = $largestReceived + 1;
        $window = 1 << ($length * 8);
        $halfWindow = $window >> 1;
        $mask = $window - 1;
        $candidate = ($expected & ~$mask) | $truncated;

        if ($candidate <= $expected - $halfWindow && $candidate < self::MAX - $window + 1) {
            return $candidate + $window;
        }

        if ($candidate > $expected + $halfWindow && $candidate >= $window) {
            return $candidate - $window;
        }

        return $candidate;
    }
}
