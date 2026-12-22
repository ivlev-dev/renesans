<?php

declare(strict_types=1);

namespace Renesans\Oidc\Support;

use InvalidArgumentException;

final class Url
{
    public static function normalizeIssuer(string $issuer, bool $allowInsecureHttp = false): string
    {
        $trimmed = trim($issuer);

        if ($trimmed === '') {
            throw new InvalidArgumentException('Issuer must not be empty');
        }

        $normalized = rtrim($trimmed, '/');

        if ($normalized === '' || strpbrk($normalized, " \t\n\r\f\v") !== false) {
            throw new InvalidArgumentException('Issuer must be an absolute HTTPS URL');
        }

        $parts = parse_url($normalized);

        if (!is_array($parts)) {
            throw new InvalidArgumentException('Issuer must be an absolute HTTPS URL');
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? (string) $parts['host'] : '';

        if ($host === '' || !self::isAllowedScheme($scheme, $host, $allowInsecureHttp)) {
            throw new InvalidArgumentException(
                'Issuer must be an absolute HTTPS URL'
                . ($allowInsecureHttp ? ' (HTTP is allowed only for loopback hosts)' : ''),
            );
        }

        if (!EndpointAddressPolicy::isAllowedHost($host, $allowInsecureHttp)) {
            throw new InvalidArgumentException(
                'Issuer host must resolve to a public unicast address'
                . ($allowInsecureHttp ? ' (loopback is allowed only with allowInsecureHttp)' : ''),
            );
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Issuer must not contain userinfo');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('Issuer must not contain a query or fragment');
        }

        return $normalized;
    }

    public static function isHttpUrl(string $url, bool $allowInsecureHttp = false): bool
    {
        if ($url === '' || strpbrk($url, " \t\n\r\f\v") !== false) {
            return false;
        }

        $parts = parse_url($url);

        if (!is_array($parts)) {
            return false;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? (string) $parts['host'] : '';

        if ($host === '' || !self::isAllowedScheme($scheme, $host, $allowInsecureHttp)) {
            return false;
        }

        if (!EndpointAddressPolicy::isAllowedHost($host, $allowInsecureHttp)) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }

        return true;
    }

    public static function isLoopbackHost(string $host): bool
    {
        $normalized = strtolower(trim($host, '[]'));

        if ($normalized === 'localhost' || str_ends_with($normalized, '.localhost')) {
            return true;
        }

        if (filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $packed = inet_pton($normalized);

            return $packed !== false && $packed[0] === "\x7f";
        }

        if (filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($normalized);

            if ($packed === false) {
                return false;
            }

            return $packed === inet_pton('::1');
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $hosts
     * @return list<string>
     */
    public static function normalizeEndpointHosts(array $hosts): array
    {
        $normalized = [];

        foreach ($hosts as $host) {
            if (!is_string($host) || trim($host) === '') {
                throw new InvalidArgumentException('Allowed endpoint hosts must be non-empty strings');
            }

            $trimmed = strtolower(rtrim(trim($host), '.'));
            $pattern = $trimmed;
            $candidate = $trimmed;

            if (str_starts_with($trimmed, '*.')) {
                $candidate = substr($trimmed, 2);

                if (!self::isValidHostname($candidate)) {
                    throw new InvalidArgumentException('Invalid allowed endpoint host pattern: ' . $host);
                }
            } else {
                $candidate = trim($trimmed, '[]');

                if (
                    filter_var($candidate, FILTER_VALIDATE_IP) === false
                    && !self::isValidHostname($candidate)
                ) {
                    throw new InvalidArgumentException('Invalid allowed endpoint host: ' . $host);
                }
            }

            $normalized[] = $pattern;
        }

        return array_values(array_unique($normalized));
    }

    public static function hostMatches(string $host, string $expected): bool
    {
        $normalizedHost = strtolower(trim($host, '[]'));
        $normalizedExpected = strtolower(rtrim(trim($expected), '.'));

        if (str_starts_with($normalizedExpected, '*.')) {
            $suffix = substr($normalizedExpected, 1);

            return str_ends_with($normalizedHost, $suffix) && strlen($normalizedHost) > strlen($suffix);
        }

        return $normalizedHost === trim($normalizedExpected, '[]');
    }

    /**
     * @param list<string> $patterns
     */
    public static function isHostInPatterns(string $host, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (self::hostMatches($host, $pattern)) {
                return true;
            }
        }

        return false;
    }

    public static function hostOf(string $url): ?string
    {
        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }

        return strtolower(trim($parts['host'], '[]'));
    }

    public static function isRedirectUri(string $uri): bool
    {
        if ($uri === '' || strpbrk($uri, " \t\n\r\f\v") !== false) {
            return false;
        }

        $parts = parse_url($uri);

        if (!is_array($parts)) {
            return false;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';

        if ($scheme === '') {
            return false;
        }

        if ($scheme === 'http' || $scheme === 'https') {
            return isset($parts['host']) && (string) $parts['host'] !== '';
        }

        return true;
    }

    /**
     * @param array<string, string> $query
     */
    public static function appendQuery(string $uri, array $query): string
    {
        if ($query === []) {
            return $uri;
        }

        $fragment = '';
        $fragmentPosition = strpos($uri, '#');

        if ($fragmentPosition !== false) {
            $fragment = substr($uri, $fragmentPosition);
            $uri = substr($uri, 0, $fragmentPosition);
        }

        $encoded = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        if (!str_contains($uri, '?')) {
            $separator = '?';
        } elseif (str_ends_with($uri, '?') || str_ends_with($uri, '&')) {
            $separator = '';
        } else {
            $separator = '&';
        }

        return $uri . $separator . $encoded . $fragment;
    }

    private static function isAllowedScheme(string $scheme, string $host, bool $allowInsecureHttp): bool
    {
        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && $allowInsecureHttp && self::isLoopbackHost($host);
    }

    private static function isValidHostname(string $hostname): bool
    {
        $normalized = strtolower(rtrim($hostname, '.'));

        if ($normalized === '' || strlen($normalized) > 253) {
            return false;
        }

        foreach (explode('.', $normalized) as $label) {
            if (preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/', $label) !== 1) {
                return false;
            }
        }

        return true;
    }
}
