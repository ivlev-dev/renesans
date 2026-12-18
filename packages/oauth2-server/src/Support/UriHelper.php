<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Support;

final class UriHelper
{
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
