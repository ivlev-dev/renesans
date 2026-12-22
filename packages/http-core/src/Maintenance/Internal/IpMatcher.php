<?php

declare(strict_types=1);

namespace Renesans\Http\Maintenance\Internal;

use InvalidArgumentException;

/**
 * Minimal IP/CIDR matcher used by maintenance access lists.
 *
 * Supports IPv4 and IPv6 addresses and normalizes IPv4-mapped IPv6 addresses.
 *
 * @internal
 */
final class IpMatcher
{
    /**
     * @var list<array{network: string, mask: string}>
     */
    private readonly array $ranges;

    /**
     * @param array<array-key, mixed> $cidrs
     */
    public function __construct(array $cidrs)
    {
        $ranges = [];

        foreach ($cidrs as $cidr) {
            if (!is_string($cidr) || trim($cidr) === '') {
                throw new InvalidArgumentException('IP allowlist entries must be non-empty IP addresses or CIDR ranges');
            }

            $ranges[] = self::parse(trim($cidr));
        }

        $this->ranges = $ranges;
    }

    public function isEmpty(): bool
    {
        return $this->ranges === [];
    }

    public function matchesAny(string $ip): bool
    {
        if ($this->ranges === [] || $ip === '') {
            return false;
        }

        $binary = self::toBinary($ip);

        if ($binary === null) {
            return false;
        }

        foreach ($this->ranges as $range) {
            if (strlen($binary) !== strlen($range['network'])) {
                continue;
            }

            if (($binary & $range['mask']) === $range['network']) {
                return true;
            }
        }

        return false;
    }

    public static function normalize(string $ip): ?string
    {
        $binary = self::toBinary($ip);

        if ($binary === null) {
            return null;
        }

        $normalized = @inet_ntop($binary);

        return $normalized === false ? null : $normalized;
    }

    /**
     * @return array{network: string, mask: string}
     */
    private static function parse(string $cidr): array
    {
        $parts = explode('/', $cidr);

        if (count($parts) > 2) {
            throw new InvalidArgumentException("Invalid IP CIDR: '$cidr'");
        }

        $address = $parts[0];
        $binary = self::toBinary($address);

        if ($binary === null) {
            throw new InvalidArgumentException("Invalid IP address: '$cidr'");
        }

        $length = strlen($binary);
        $maxBits = $length * 8;

        if (count($parts) === 1) {
            $bits = $maxBits;
        } else {
            $prefix = $parts[1];

            if ($prefix === '' || !ctype_digit($prefix)) {
                throw new InvalidArgumentException("Invalid IP CIDR prefix: '$cidr'");
            }

            $bits = (int) $prefix;

            if ($bits < 0 || $bits > $maxBits) {
                throw new InvalidArgumentException("Invalid IP CIDR prefix: '$cidr'");
            }
        }

        $fullBytes = intdiv($bits, 8);
        $remainder = $bits % 8;
        $mask = str_repeat(chr(0xFF), $fullBytes);

        if ($remainder > 0) {
            $mask .= chr((0xFF << (8 - $remainder)) & 0xFF);
        }

        $mask .= str_repeat(chr(0), $length - strlen($mask));

        return [
            'network' => $binary & $mask,
            'mask' => $mask,
        ];
    }

    private static function toBinary(string $ip): ?string
    {
        $ip = trim($ip);

        if ($ip === '') {
            return null;
        }

        $binary = @inet_pton($ip);

        if ($binary === false) {
            return null;
        }

        if (strlen($binary) === 16 && substr($binary, 0, 12) === str_repeat(chr(0), 10) . chr(0xFF) . chr(0xFF)) {
            return substr($binary, 12, 4);
        }

        return $binary;
    }
}
