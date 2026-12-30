<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Renesans\Coroutine\Coroutine;
use Renesans\Dns\DnsClient;
use Renesans\Dns\DnsClientOptions;
use Renesans\Dns\RecordType;
use Renesans\NetworkPolicy\IpAddressPolicy;

/**
 * SSRF-safe URL validation for certificate-derived CRL/OCSP/AIA fetch targets.
 *
 * By default only HTTPS URLs resolving exclusively to global unicast addresses
 * are accepted. IPv4 and IPv6 special-purpose ranges (including IPv4-mapped /
 * IPv4-translated / NAT64 / 6to4 / Teredo / documentation / ULA / link-local /
 * site-local / multicast) are rejected via the shared IpAddressPolicy. Insecure
 * schemes (http/file) and private/loopback/link-local targets require explicit
 * opt-in by the caller for local development/tests.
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
        return IpAddressPolicy::isBlocked($ip);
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

        if (Coroutine::getCurrent() !== null) {
            return self::resolveHostAsync($host);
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

    /**
     * @return list<string>
     */
    private static function resolveHostAsync(string $host): array
    {
        $nameserver = self::systemNameserver();

        if ($nameserver === null) {
            return [];
        }

        $coroutine = Coroutine::getCurrent();

        if ($coroutine === null) {
            return [];
        }

        $client = new DnsClient($nameserver, new DnsClientOptions(timeout: 2.0), $coroutine->getLoop());

        try {
            $addresses = [];

            foreach ([RecordType::A, RecordType::AAAA] as $type) {
                try {
                    foreach ($client->resolve($host, $type) as $address) {
                        if ($address !== '') {
                            $addresses[] = $address;
                        }
                    }
                } catch (\Throwable) {
                    continue;
                }
            }

            return \array_values(\array_unique($addresses));
        } finally {
            $client->close();
        }
    }

    private static function systemNameserver(): ?string
    {
        $contents = self::quietStringOrFalse(fn (): string|false => \file_get_contents('/etc/resolv.conf'));

        if (!\is_string($contents) || $contents === '') {
            return null;
        }

        if (\preg_match('/^\s*nameserver\s+(\S+)/m', $contents, $matches) === 1) {
            return $matches[1];
        }

        return null;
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

    private static function quietStringOrFalse(callable $operation): string|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_string($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
