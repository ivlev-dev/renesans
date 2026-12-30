<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Psr\Http\Message\UriInterface;
use Renesans\Http\Message\Uri;

final class RedirectResolver
{
    public static function resolve(UriInterface $base, string $location): UriInterface
    {
        $location = trim($location);

        if ($location === '') {
            return $base->withFragment('');
        }

        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $location) === 1) {
            return (new Uri($location))->withFragment('');
        }

        if (str_starts_with($location, '//')) {
            return (new Uri($base->getScheme() . ':' . $location))->withFragment('');
        }

        $hashPosition = strpos($location, '#');

        if ($hashPosition !== false) {
            $location = substr($location, 0, $hashPosition);
        }

        if ($location === '') {
            return $base->withFragment('');
        }

        $queryPosition = strpos($location, '?');
        $query = null;

        if ($queryPosition !== false) {
            $pathPart = substr($location, 0, $queryPosition);
            $query = substr($location, $queryPosition + 1);
        } else {
            $pathPart = $location;
        }

        if ($pathPart === '') {
            $resolvedPath = $base->getPath() === '' ? '/' : $base->getPath();
            $resolvedQuery = $query ?? $base->getQuery();
        } elseif ($pathPart[0] === '/') {
            $resolvedPath = self::removeDotSegments($pathPart);
            $resolvedQuery = $query ?? '';
        } else {
            $basePath = $base->getPath();
            $lastSlash = strrpos($basePath, '/');
            $directory = $lastSlash === false ? '/' : substr($basePath, 0, $lastSlash + 1);
            $resolvedPath = self::removeDotSegments($directory . $pathPart);
            $resolvedQuery = $query ?? '';
        }

        return $base->withPath($resolvedPath)->withQuery($resolvedQuery)->withFragment('');
    }

    private static function removeDotSegments(string $path): string
    {
        $output = '';
        $input = $path;

        while ($input !== '') {
            if (str_starts_with($input, '../')) {
                $input = substr($input, 3);
            } elseif (str_starts_with($input, './')) {
                $input = substr($input, 2);
            } elseif (str_starts_with($input, '/./')) {
                $input = '/' . substr($input, 3);
            } elseif ($input === '/.') {
                $input = '/';
            } elseif (str_starts_with($input, '/../')) {
                $input = '/' . substr($input, 4);
                $output = self::removeLastSegment($output);
            } elseif ($input === '/..') {
                $input = '/';
                $output = self::removeLastSegment($output);
            } elseif ($input === '.' || $input === '..') {
                $input = '';
            } else {
                $start = $input[0] === '/' ? 1 : 0;
                $slash = strpos($input, '/', $start);

                if ($slash === false) {
                    $output .= $input;
                    $input = '';
                } else {
                    $output .= substr($input, 0, $slash);
                    $input = substr($input, $slash);
                }
            }
        }

        return $output;
    }

    private static function removeLastSegment(string $output): string
    {
        $slash = strrpos($output, '/');

        if ($slash === false) {
            return '';
        }

        return substr($output, 0, $slash);
    }
}
