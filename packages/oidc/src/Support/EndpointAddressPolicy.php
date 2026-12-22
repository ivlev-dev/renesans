<?php

declare(strict_types=1);

namespace Renesans\Oidc\Support;

use Renesans\NetworkPolicy\IpAddressPolicy;

/**
 * SSRF-safe address policy for OIDC endpoints (discovery, token, JWKS, userinfo).
 *
 * Only global unicast addresses are allowed. Loopback addresses are permitted
 * solely when allowInsecureHttp is explicitly enabled for local development.
 */
final class EndpointAddressPolicy
{
    public static function isAllowedAddress(string $ip, bool $allowInsecureHttp): bool
    {
        if (IpAddressPolicy::isLoopback($ip)) {
            return $allowInsecureHttp;
        }

        return !IpAddressPolicy::isBlocked($ip);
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
        return IpAddressPolicy::isBlocked($ip);
    }
}
