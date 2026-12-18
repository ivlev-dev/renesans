<?php

declare(strict_types=1);

namespace Renesans\Oidc\Support;

use InvalidArgumentException;

final class Url
{
    public static function normalizeIssuer(string $issuer): string
    {
        $trimmed = trim($issuer);

        if ($trimmed === '') {
            throw new InvalidArgumentException('Issuer must not be empty');
        }

        $normalized = rtrim($trimmed, '/');

        if ($normalized === '' || strpbrk($normalized, " \t\n\r\f\v") !== false) {
            throw new InvalidArgumentException('Issuer must be an absolute HTTP(S) URL');
        }

        $parts = parse_url($normalized);

        if (!is_array($parts)) {
            throw new InvalidArgumentException('Issuer must be an absolute HTTP(S) URL');
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? (string) $parts['host'] : '';

        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            throw new InvalidArgumentException('Issuer must be an absolute HTTP(S) URL');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('Issuer must not contain a query or fragment');
        }

        return $normalized;
    }

    public static function isHttpUrl(string $url): bool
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

        return ($scheme === 'http' || $scheme === 'https') && $host !== '';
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
}
