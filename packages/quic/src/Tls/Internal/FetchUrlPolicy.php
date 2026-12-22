<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

/**
 * SSRF-safe URL validation for certificate-derived CRL/OCSP/AIA fetch targets.
 *
 * By default only HTTPS URLs resolving exclusively to public unicast addresses
 * are accepted. Insecure schemes (http/file) and private/loopback/link-local
 * targets require explicit opt-in by the caller for local development/tests.
 */
final class FetchUrlPolicy
{
    /**
     * @return array{scheme: string, host: string, port: int, path: string, query: string}|null
     */
    public static function validateSyntax(
        string $url,
        bool $allowInsecureSchemes = false,
        bool $allowPrivateNetworks = false,
    ): ?array {
        if ($url === '' || \preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }

        $parts = \parse_url($url);

        if (!\is_array($parts)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = \strtolower((string) ($parts['scheme'] ?? ''));

        if ($scheme === 'file') {
            if (!$allowInsecureSchemes) {
                return null;
            }

            $host = \strtolower((string) ($parts['host'] ?? ''));

            if ($host !== '' && $host !== 'localhost') {
                return null;
            }

            $path = (string) ($parts['path'] ?? '');

            if ($path === '' || !\str_starts_with($path, '/')) {
                return null;
            }

            return [
                'scheme' => 'file',
                'host' => '',
                'port' => 0,
                'path' => $path,
                'query' => '',
            ];
        }

        if ($scheme !== 'https' && $scheme !== 'http') {
            return null;
        }

        if ($scheme === 'http' && !$allowInsecureSchemes) {
            return null;
        }

        $host = \strtolower((string) ($parts['host'] ?? ''));

        if ($host === '') {
            return null;
        }

        if (\str_starts_with($host, '[') && \str_ends_with($host, ']')) {
            $host = \substr($host, 1, -1);
        }

        if ($host === '' || \str_contains($host, '%') || \str_contains($host, '..')) {
            return null;
        }

        $normalizedHost = self::normalizeHost($host, $allowPrivateNetworks);

        if ($normalizedHost === null) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        if ($port < 1) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '/');

        if ($path === '') {
            $path = '/';
        }

        return [
            'scheme' => $scheme,
            'host' => $normalizedHost,
            'port' => $port,
            'path' => $path,
            'query' => isset($parts['query']) ? '?' . $parts['query'] : '',
        ];
    }

    /**
     * Resolves the target host and verifies every address is allowed.
     *
     * @param (callable(string): mixed)|null $resolver
     * @return array{scheme: string, host: string, port: int, path: string, query: string, ip: ?string}|null
     */
    public static function validateNetworkTarget(
        string $url,
        bool $allowInsecureSchemes = false,
        bool $allowPrivateNetworks = false,
        ?callable $resolver = null,
    ): ?array {
        $parts = self::validateSyntax($url, $allowInsecureSchemes, $allowPrivateNetworks);

        if ($parts === null) {
            return null;
        }

        if ($parts['scheme'] === 'file') {
            return [...$parts, 'ip' => null];
        }

        $host = $parts['host'];
        $literalIp = self::parseIpLiteral($host);

        if ($literalIp !== null) {
            if (!$allowPrivateNetworks && self::isBlockedIp($literalIp)) {
                return null;
            }

            return [...$parts, 'ip' => $literalIp];
        }

        $addresses = self::resolveHost($host, $resolver);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            $ip = self::parseIpLiteral($address);

            if ($ip === null) {
                return null;
            }

            if (!$allowPrivateNetworks && self::isBlockedIp($ip)) {
                return null;
            }
        }

        return [...$parts, 'ip' => $addresses[0]];
    }

    public static function isBlockedIp(string $ip): bool
    {
        $packed = \inet_pton($ip);

        if ($packed === false) {
            return true;
        }

        if (\strlen($packed) === 4) {
            return self::isBlockedIpv4($packed);
        }

        if (\strlen($packed) !== 16) {
            return true;
        }

        // IPv4-mapped (::ffff:0:0/96) and IPv4-compatible (::/96) IPv6 forms.
        if (\substr($packed, 0, 10) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
            && (\substr($packed, 10, 2) === "\xff\xff" || \substr($packed, 10, 2) === "\x00\x00")) {
            return self::isBlockedIpv4(\substr($packed, 12, 4));
        }

        // NAT64 well-known prefix 64:ff9b::/96 embeds an IPv4 address.
        if (\substr($packed, 0, 12) === "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00") {
            return self::isBlockedIpv4(\substr($packed, 12, 4));
        }

        if ($packed === \str_repeat("\x00", 16)) {
            return true;
        }

        if ((\ord($packed[0]) & 0xFE) === 0xFC) {
            return true;
        }

        if (\ord($packed[0]) === 0xFE && (\ord($packed[1]) & 0xC0) === 0x80) {
            return true;
        }

        if (\ord($packed[0]) === 0xFF) {
            return true;
        }

        // Documentation range 2001:db8::/32.
        if (\substr($packed, 0, 4) === "\x20\x01\x0d\xb8") {
            return true;
        }

        // ORCHID / ORCHIDv2 ranges.
        if (\substr($packed, 0, 4) === "\x20\x01\x00\x10" || \substr($packed, 0, 4) === "\x20\x01\x00\x20") {
            return true;
        }

        return false;
    }

    /**
     * @param (callable(string): mixed)|null $resolver
     * @return list<string>
     */
    private static function resolveHost(string $host, ?callable $resolver): array
    {
        if ($resolver !== null) {
            $resolved = $resolver($host);

            if ($resolved === null || $resolved === false || $resolved === '') {
                return [];
            }

            if (\is_string($resolved)) {
                return [$resolved];
            }

            if (!\is_array($resolved)) {
                return [];
            }

            $addresses = [];

            foreach ($resolved as $address) {
                if (\is_string($address) && $address !== '') {
                    $addresses[] = $address;
                }
            }

            return \array_values(\array_unique($addresses));
        }

        $addresses = [];

        // Unresolvable host is expected input; failure is reported via false/empty result.
        $ipv4 = @\gethostbynamel($host);

        if (\is_array($ipv4)) {
            foreach ($ipv4 as $address) {
                if ($address !== '') {
                    $addresses[] = $address;
                }
            }
        }

        // Unresolvable host is expected input; failure is reported via false/empty result.
        $ipv6 = @\dns_get_record($host, \DNS_AAAA);

        if (\is_array($ipv6)) {
            foreach ($ipv6 as $record) {
                if (isset($record['ipv6']) && \is_string($record['ipv6']) && $record['ipv6'] !== '') {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return \array_values(\array_unique($addresses));
    }

    private static function normalizeHost(string $host, bool $allowPrivateNetworks): ?string
    {
        $literal = self::parseIpLiteral($host);

        if ($literal !== null) {
            if (!$allowPrivateNetworks && self::isBlockedIp($literal)) {
                return null;
            }

            return $literal;
        }

        // Reject non-canonical numeric IPv4 forms (decimal, octal, hex, shorthand)
        // before they can be interpreted by a resolver or socket API.
        if (\preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}$/i', $host) === 1) {
            return null;
        }

        if (\preg_match('/^[0-9.]+$/', $host) === 1) {
            return null;
        }

        if (\preg_match('/^[a-z0-9._-]+$/', $host) !== 1) {
            return null;
        }

        return \rtrim($host, '.');
    }

    private static function parseIpLiteral(string $host): ?string
    {
        if (\str_contains($host, ':')) {
            $packed = \inet_pton($host);

            return $packed !== false && \strlen($packed) === 16 ? \inet_ntop($packed) ?: null : null;
        }

        if (\preg_match('/^(0|[1-9]\d{0,2})(\.(0|[1-9]\d{0,2})){3}$/', $host) !== 1) {
            return null;
        }

        foreach (\explode('.', $host) as $octet) {
            if ((int) $octet > 255) {
                return null;
            }
        }

        return \filter_var($host, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4) !== false ? $host : null;
    }

    private static function isBlockedIpv4(string $packed): bool
    {
        $unpacked = \unpack('N', $packed);

        if ($unpacked === false) {
            return true;
        }

        $value = $unpacked[1];
        $ranges = [
            ['0.0.0.0', 8],
            ['10.0.0.0', 8],
            ['100.64.0.0', 10],
            ['127.0.0.0', 8],
            ['169.254.0.0', 16],
            ['172.16.0.0', 12],
            ['192.0.0.0', 24],
            ['192.0.2.0', 24],
            ['192.168.0.0', 16],
            ['198.18.0.0', 15],
            ['198.51.100.0', 24],
            ['203.0.113.0', 24],
            ['224.0.0.0', 4],
            ['240.0.0.0', 4],
            ['255.255.255.255', 32],
        ];

        foreach ($ranges as [$network, $prefix]) {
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
