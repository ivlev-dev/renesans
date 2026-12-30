<?php

declare(strict_types=1);

namespace Renesans\NetworkPolicy;

/**
 * Shared SSRF address policy: rejects loopback, private, link-local,
 * special-purpose, transition and otherwise non-global-unicast IPv4/IPv6
 * addresses. Only global unicast addresses (IPv6 2000::/3) outside the IANA
 * special-purpose registry are considered public.
 */
final class IpAddressPolicy
{
    /**
     * Special-purpose, private, loopback, link-local, CGNAT, documentation,
     * multicast and reserved IPv4 ranges.
     *
     * @var list<string>
     */
    private const array BLOCKED_IPV4_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.31.196.0/24',
        '192.88.99.0/24',
        '192.168.0.0/16',
        '192.175.48.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '255.255.255.255/32',
    ];

    /**
     * Special-purpose IPv6 ranges inside 2000::/3 (global unicast).
     *
     * Covers 2001::/23 (Teredo 2001::/32, benchmarking 2001:2::/48, ORCHID
     * 2001:10::/28, ORCHIDv2 2001:20::/28, IETF protocol assignments and other
     * reserved sub-ranges), documentation 2001:db8::/32 and 3fff::/20, 6to4
     * 2002::/16, AS112 2620:4f:8000::/48, and SRv6 5f00::/16.
     *
     * @var list<string>
     */
    private const array BLOCKED_IPV6_CIDRS = [
        '2001::/23',
        '2001:db8::/32',
        '2002::/16',
        '2620:4f:8000::/48',
        '3fff::/20',
        '5f00::/16',
    ];

    private const int CACHE_LIMIT = 512;

    /**
     * @var array{0: list<array{binary: string, mask: string, label: string}>, 1: list<array{binary: string, mask: string, label: string}>}|null
     */
    private static ?array $parsedCidrs = null;

    /**
     * @var array<string, string|null>
     */
    private static array $resultCache = [];

    public static function isBlocked(string $ip): bool
    {
        return self::blockedRange($ip) !== null;
    }

    public static function normalize(string $ip): ?string
    {
        $binary = self::toBinary($ip);

        if ($binary === null) {
            return null;
        }

        $normalized = \inet_ntop($binary);

        return $normalized === false ? null : $normalized;
    }

    public static function toBinary(string $ip): ?string
    {
        $ip = \trim($ip);

        if ($ip === '') {
            return null;
        }

        $binary = \inet_pton($ip);

        if ($binary === false) {
            return null;
        }

        if (\strlen($binary) === 16) {
            $mapped = self::mappedToIpv4($binary);

            if ($mapped !== null) {
                return $mapped;
            }
        }

        return $binary;
    }

    public static function mappedToIpv4(string $binary): ?string
    {
        if (\strlen($binary) !== 16) {
            return null;
        }

        if (\substr($binary, 0, 12) !== "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            return null;
        }

        return \substr($binary, 12, 4);
    }

    public static function isPublicUnicast(string $ip): bool
    {
        return !self::isBlocked($ip);
    }

    public static function isLoopback(string $ip): bool
    {
        $packed = \inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        if (\strlen($packed) === 4) {
            return $packed[0] === "\x7f";
        }

        return \strlen($packed) === 16 && $packed === \inet_pton('::1');
    }

    /**
     * Returns the blocked range that matched the address, or null when the
     * address is public unicast. Invalid input is treated as blocked.
     */
    public static function blockedRange(string $ip): ?string
    {
        if (array_key_exists($ip, self::$resultCache)) {
            return self::$resultCache[$ip];
        }

        $result = self::blockedRangeUncached($ip);

        if (\strlen($ip) <= 128) {
            if (\count(self::$resultCache) >= self::CACHE_LIMIT) {
                unset(self::$resultCache[array_key_first(self::$resultCache)]);
            }

            self::$resultCache[$ip] = $result;
        }

        return $result;
    }

    private static function blockedRangeUncached(string $ip): ?string
    {
        $packed = \inet_pton($ip);

        if ($packed === false) {
            return 'invalid address';
        }

        $length = \strlen($packed);
        $parsed = self::$parsedCidrs ??= [
            self::parseCidrs(self::BLOCKED_IPV4_CIDRS),
            self::parseCidrs(self::BLOCKED_IPV6_CIDRS),
        ];

        if ($length === 4) {
            foreach ($parsed[0] as $entry) {
                if (\strlen($entry['binary']) !== 4) {
                    return $entry['label'];
                }

                if (($packed & $entry['mask']) === $entry['binary']) {
                    return $entry['label'];
                }
            }

            return null;
        }

        if ($length !== 16) {
            return 'invalid address';
        }

        // Only global unicast IPv6 (2000::/3) is considered public. This
        // rejects ::/96, ::ffff:0:0/96 (IPv4-mapped), ::ffff:0:0:0/96
        // (IPv4-translated), 64:ff9b::/96 and 64:ff9b:1::/48 (NAT64),
        // 100::/64, fc00::/7, fe80::/10, fec0::/10 and ff00::/8.
        if ((\ord($packed[0]) & 0xE0) !== 0x20) {
            return 'outside 2000::/3';
        }

        foreach ($parsed[1] as $entry) {
            if (\strlen($entry['binary']) !== 16) {
                return $entry['label'];
            }

            if (($packed & $entry['mask']) === $entry['binary']) {
                return $entry['label'];
            }
        }

        return null;
    }

    /**
     * @param list<string> $cidrs
     * @return list<array{binary: string, mask: string, label: string}>
     */
    private static function parseCidrs(array $cidrs): array
    {
        $parsed = [];

        foreach ($cidrs as $cidr) {
            $separator = \strpos($cidr, '/');

            if ($separator === false) {
                $parsed[] = ['binary' => '', 'mask' => '', 'label' => $cidr];
                continue;
            }

            $network = \inet_pton(\substr($cidr, 0, $separator));
            $bits = (int) \substr($cidr, $separator + 1);

            if ($network === false) {
                $parsed[] = ['binary' => '', 'mask' => '', 'label' => $cidr];
                continue;
            }

            $length = \strlen($network);
            $maxBits = $length * 8;

            if ($bits < 0 || $bits > $maxBits) {
                $parsed[] = ['binary' => '', 'mask' => '', 'label' => $cidr];
                continue;
            }

            $mask = self::maskBytes($bits, $length);
            $parsed[] = [
                'binary' => $network & $mask,
                'mask' => $mask,
                'label' => $cidr,
            ];
        }

        return $parsed;
    }

    private static function maskBytes(int $bits, int $length): string
    {
        $fullBytes = \intdiv($bits, 8);
        $remainingBits = $bits % 8;
        $mask = \str_repeat("\xFF", $fullBytes);

        if ($remainingBits > 0) {
            $mask .= \chr((0xFF << (8 - $remainingBits)) & 0xFF);
        }

        $missing = $length - \strlen($mask);

        if ($missing > 0) {
            $mask .= \str_repeat("\x00", $missing);
        }

        return $mask;
    }
}
