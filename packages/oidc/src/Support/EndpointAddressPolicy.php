<?php

declare(strict_types=1);

namespace Renesans\Oidc\Support;

/**
 * SSRF-safe address policy for OIDC endpoints (discovery, token, JWKS, userinfo).
 *
 * Only global unicast addresses are allowed. Loopback addresses are permitted
 * solely when allowInsecureHttp is explicitly enabled for local development.
 */
final class EndpointAddressPolicy
{
    /**
     * Special-purpose IPv6 ranges inside 2000::/3 (global unicast).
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

    /**
     * @var list<array{0: string, 1: int}>
     */
    private const array BLOCKED_IPV4_RANGES = [
        ['0.0.0.0', 8],
        ['10.0.0.0', 8],
        ['100.64.0.0', 10],
        ['127.0.0.0', 8],
        ['169.254.0.0', 16],
        ['172.16.0.0', 12],
        ['192.0.0.0', 24],
        ['192.0.2.0', 24],
        ['192.31.196.0', 24],
        ['192.88.99.0', 24],
        ['192.168.0.0', 16],
        ['192.175.48.0', 24],
        ['198.18.0.0', 15],
        ['198.51.100.0', 24],
        ['203.0.113.0', 24],
        ['224.0.0.0', 4],
        ['240.0.0.0', 4],
        ['255.255.255.255', 32],
    ];

    public static function isAllowedAddress(string $ip, bool $allowInsecureHttp): bool
    {
        // Untrusted input: invalid IP literals are reported via false.
        $packed = @\inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        if (self::isLoopbackPacked($packed)) {
            return $allowInsecureHttp;
        }

        return !self::isBlockedPacked($packed);
    }

    public static function isAllowedHost(string $host, bool $allowInsecureHttp): bool
    {
        $normalized = \strtolower(\trim($host, '[]'));

        if ($normalized === '' || \str_contains($normalized, '%')) {
            return false;
        }

        if (\filter_var($normalized, \FILTER_VALIDATE_IP) !== false) {
            return self::isAllowedAddress($normalized, $allowInsecureHttp);
        }

        if ($normalized === 'localhost' || \str_ends_with($normalized, '.localhost')) {
            return $allowInsecureHttp;
        }

        // Reject non-canonical numeric IPv4 forms (decimal/octal/hex/shorthand).
        if (\preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}$/i', $normalized) === 1) {
            return false;
        }

        if (\preg_match('/^[0-9.]+$/', $normalized) === 1) {
            return false;
        }

        return true;
    }

    public static function isBlockedIp(string $ip): bool
    {
        // Untrusted input: invalid IP literals are reported via false.
        $packed = @\inet_pton($ip);

        return $packed === false || self::isBlockedPacked($packed);
    }

    private static function isLoopbackPacked(string $packed): bool
    {
        if (\strlen($packed) === 4) {
            return $packed[0] === "\x7f";
        }

        return \strlen($packed) === 16 && $packed === \inet_pton('::1');
    }

    private static function isBlockedPacked(string $packed): bool
    {
        if (\strlen($packed) === 4) {
            return self::isBlockedIpv4($packed);
        }

        if (\strlen($packed) !== 16) {
            return true;
        }

        // Only global unicast IPv6 (2000::/3). This rejects ::/96,
        // ::ffff:0:0/96, ::ffff:0:0:0/96, 64:ff9b::/96, 64:ff9b:1::/48,
        // 100::/64, fc00::/7, fe80::/10, fec0::/10, ff00::/8 and 5f00::/16.
        if ((\ord($packed[0]) & 0xE0) !== 0x20) {
            return true;
        }

        foreach (self::BLOCKED_IPV6_CIDRS as $cidr) {
            if (self::ipv6InCidr($packed, $cidr)) {
                return true;
            }
        }

        return false;
    }

    private static function ipv6InCidr(string $packed, string $cidr): bool
    {
        $separator = \strpos($cidr, '/');

        if ($separator === false) {
            return true;
        }

        // Static CIDR entry: malformed network is treated as fail-closed.
        $network = @\inet_pton(\substr($cidr, 0, $separator));
        $bits = (int) \substr($cidr, $separator + 1);

        if ($network === false || \strlen($network) !== 16 || $bits < 0 || $bits > 128) {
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

    private static function isBlockedIpv4(string $packed): bool
    {
        $unpacked = \unpack('N', $packed);

        if ($unpacked === false) {
            return true;
        }

        $value = $unpacked[1];

        foreach (self::BLOCKED_IPV4_RANGES as [$network, $prefix]) {
            $networkValue = \ip2long($network);

            if ($networkValue === false) {
                continue;
            }

            $mask = $prefix === 32 ? 0xFFFF_FFFF : (0xFFFF_FFFF << (32 - $prefix)) & 0xFFFF_FFFF;

            if (($value & $mask) === ($networkValue & $mask)) {
                return true;
            }
        }

        return false;
    }
}
