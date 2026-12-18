<?php

declare(strict_types=1);

namespace Renesans\Filesystem;

use Renesans\Filesystem\Exception\InvalidPathException;

final class PathNormalizer
{
    private const UNRESERVED = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_.~';

    public static function normalize(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new InvalidPathException('Path must not contain null bytes');
        }

        $length = strlen($path);
        if ($length === 0) {
            return '';
        }

        if (!str_contains($path, '\\')
            && $path[0] !== '/'
            && $path[0] !== '.'
            && $path[$length - 1] !== '/'
            && !str_contains($path, '//')
            && !str_contains($path, '/.')
            && !str_contains($path, '..')
        ) {
            if ($length >= 3 && $path[1] === ':' && $path[2] === '/' && self::isAsciiLetter($path[0])) {
                throw new InvalidPathException('Absolute paths are not allowed: ' . $path);
            }

            return $path;
        }

        $path = str_replace('\\', '/', $path);

        if (preg_match('~^[A-Za-z]:/~', $path) === 1) {
            throw new InvalidPathException('Absolute paths are not allowed: ' . $path);
        }

        if ($path[0] !== '/' && $path[0] !== '.' && $path[strlen($path) - 1] !== '/' && !str_contains($path, '//') && !str_contains($path, '/.') && !str_contains($path, '..')) {
            return $path;
        }

        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new InvalidPathException('Path traversal is not allowed: ' . $path);
            }

            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    public static function normalizeFile(string $path): string
    {
        $normalized = self::normalize($path);

        if ($normalized === '') {
            throw new InvalidPathException('File path must not be empty');
        }

        return $normalized;
    }

    public static function encodePath(string $path): string
    {
        $length = strlen($path);
        if ($length === 0) {
            return '';
        }

        if (strspn($path, self::UNRESERVED . '/') === $length) {
            return $path;
        }

        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private static function isAsciiLetter(string $character): bool
    {
        $code = ord($character);

        return ($code >= 65 && $code <= 90) || ($code >= 97 && $code <= 122);
    }
}
