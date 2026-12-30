<?php

declare(strict_types=1);

namespace Renesans\WebDav;

use Renesans\WebDav\Exceptions\BadRequestException;
use Renesans\WebDav\Exceptions\AccessDeniedException;

final class PathNormalizer
{
    private const string FORBIDDEN_CHARACTERS = "\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x7f";

    public static function normalizeBasePath(string $basePath): string
    {
        if ($basePath !== '' && $basePath !== '/') {
            $length = \strlen($basePath);

            if (
                $basePath[0] === '/'
                && $basePath[$length - 1] !== '/'
                && !\str_contains($basePath, '//')
                && !\str_contains($basePath, '/.')
                && !\str_contains($basePath, "\0")
                && \strpbrk($basePath, " \t\n\r\0\x0B") === false
            ) {
                return $basePath;
            }
        }

        $basePath = \trim($basePath);

        if ($basePath === '' || $basePath === '/') {
            return '';
        }

        if ($basePath[0] !== '/') {
            $basePath = '/' . $basePath;
        }

        $basePath = \rtrim($basePath, '/');

        if ($basePath === '') {
            return '';
        }

        return self::normalize($basePath);
    }

    public static function normalize(string $path): string
    {
        if ($path === '') {
            return '/';
        }

        if ($path[0] !== '/') {
            $path = '/' . $path;
        }

        if ($path === '/') {
            return '/';
        }

        if (
            $path[\strlen($path) - 1] !== '/'
            && \strpos($path, '//') === false
            && \strpos($path, '/.') === false
            && \strpos($path, "\0") === false
            && \strpbrk($path, self::FORBIDDEN_CHARACTERS) === false
        ) {
            return $path;
        }

        $segments = \explode('/', $path);
        $normalized = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new AccessDeniedException('Path traversal is not allowed');
            }

            if (\strpbrk($segment, self::FORBIDDEN_CHARACTERS) !== false) {
                throw new BadRequestException('Invalid path segment');
            }

            $normalized[] = $segment;
        }

        return '/' . \implode('/', $normalized);
    }

    public static function fromUriPath(string $rawPath, string $basePath = ''): string
    {
        if ($rawPath === '') {
            $rawPath = '/';
        }

        if ($rawPath[0] !== '/') {
            throw new BadRequestException('Request path must be absolute');
        }

        if (\strpos($rawPath, '%') === false) {
            $decodedPath = self::normalize($rawPath);
        } else {
            $segments = \explode('/', $rawPath);
            $decodedSegments = [];

            foreach ($segments as $segment) {
                if ($segment === '') {
                    $decodedSegments[] = '';

                    continue;
                }

                $decoded = \rawurldecode($segment);

                if (\str_contains($decoded, '/') || \strpbrk($decoded, self::FORBIDDEN_CHARACTERS) !== false) {
                    throw new BadRequestException('Invalid encoded path segment');
                }

                $decodedSegments[] = $decoded;
            }

            $decodedPath = self::normalize(\implode('/', $decodedSegments));
        }

        if ($basePath === '' || $basePath === '/') {
            return $decodedPath;
        }

        $base = self::normalizeBasePath($basePath);

        if ($base === '') {
            return $decodedPath;
        }

        if ($decodedPath === $base) {
            return '/';
        }

        $prefix = $base . '/';

        if (!\str_starts_with($decodedPath, $prefix)) {
            throw new BadRequestException('Path is outside the WebDAV base path');
        }

        return \substr($decodedPath, \strlen($base));
    }

    public static function containsReservedSegment(string $path): bool
    {
        foreach (\explode('/', \trim(self::normalize($path), '/')) as $segment) {
            if (LocalDavBackend::isReservedName($segment)) {
                return true;
            }
        }

        return false;
    }

    public static function parent(string $path): ?string
    {
        $path = self::normalize($path);

        if ($path === '/') {
            return null;
        }

        $position = \strrpos($path, '/');

        if ($position === false || $position === 0) {
            return '/';
        }

        return \substr($path, 0, $position);
    }

    public static function basename(string $path): string
    {
        $path = self::normalize($path);

        if ($path === '/') {
            return '';
        }

        $position = \strrpos($path, '/');

        return $position === false ? $path : \substr($path, $position + 1);
    }

    public static function isDescendant(string $path, string $ancestor): bool
    {
        $path = self::normalize($path);
        $ancestor = self::normalize($ancestor);

        if ($path === $ancestor) {
            return false;
        }

        if ($ancestor === '/') {
            return $path !== '/';
        }

        return \str_starts_with($path, $ancestor . '/');
    }

    public static function join(string $base, string $path): string
    {
        if ($base === '' || $base === '/') {
            return self::normalize($path);
        }

        $base = self::normalizeBasePath($base);
        $path = self::normalize($path);

        if ($base === '') {
            return $path;
        }

        if ($path === '/') {
            return $base;
        }

        return $base . $path;
    }
}
