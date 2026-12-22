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

    public static function isBlocked(string $ip): bool
    {
        return self::blockedRange($ip) !== null;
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
        $packed = \inet_pton($ip);

        if ($packed === false) {
            return 'invalid address';
        }

        $length = \strlen($packed);

        if ($length === 4) {
            foreach (self::BLOCKED_IPV4_CIDRS as $cidr) {
                if (self::inCidr($packed, $cidr)) {
                    return $cidr;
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

        foreach (self::BLOCKED_IPV6_CIDRS as $cidr) {
            if (self::inCidr($packed, $cidr)) {
                return $cidr;
            }
        }

        return null;
    }

    private static function inCidr(string $packed, string $cidr): bool
    {
        $separator = \strpos($cidr, '/');

        if ($separator === false) {
            return true;
        }

        // Static CIDR entry: malformed network is treated as fail-closed.
        $network = \inet_pton(\substr($cidr, 0, $separator));
        $bits = (int) \substr($cidr, $separator + 1);
        $maxBits = \strlen($packed) * 8;

        if (
            $network === false
            || \strlen($network) !== \strlen($packed)
            || $bits < 0
            || $bits > $maxBits
        ) {
            return true;
        }

        $fullBytes = \intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($fullBytes > 0 && \substr($packed, 0, $fullBytes) !== \substr($network, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (\ord($packed[$fullBytes]) & $mask) === (\ord($network[$fullBytes]) & $mask);
    }
}
