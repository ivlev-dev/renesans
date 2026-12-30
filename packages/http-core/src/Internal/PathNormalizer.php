<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

final class PathNormalizer
{
    public static function normalize(string $path): string
    {
        if ($path === '') {
            return '/';
        }

        if ($path[0] !== '/') {
            return \rawurldecode($path);
        }

        if (!\str_contains($path, '%') && !\str_contains($path, '/.')) {
            return $path;
        }

        $decoded = \rawurldecode($path);

        if (!\str_contains($decoded, '/.')) {
            return $decoded;
        }

        $segments = \explode('/', $decoded);
        $lastIndex = \count($segments) - 1;
        $result = [];
        $trailingDotSegment = false;

        for ($index = 1; $index <= $lastIndex; $index++) {
            $segment = $segments[$index];
            $isLast = $index === $lastIndex;

            if ($segment === '.') {
                $trailingDotSegment = $isLast || $trailingDotSegment;

                continue;
            }

            if ($segment === '..') {
                if ($result !== []) {
                    \array_pop($result);
                }

                $trailingDotSegment = $isLast || $trailingDotSegment;

                continue;
            }

            if ($trailingDotSegment) {
                $trailingDotSegment = false;
            }

            $result[] = $segment;
        }

        if ($result === []) {
            return '/';
        }

        if ($trailingDotSegment) {
            $result[] = '';
        }

        return '/' . \implode('/', $result);
    }

    public static function isSuspicious(string $rawPath): bool
    {
        if (\str_contains($rawPath, "\0") || \str_contains($rawPath, '\\')) {
            return true;
        }

        if (\preg_match('/%(?:2f|5c|00)/i', $rawPath) === 1) {
            return true;
        }

        $decoded = \rawurldecode($rawPath);

        if (\str_contains($decoded, "\0") || \str_contains($decoded, '\\')) {
            return true;
        }

        return \preg_match('#(?:^|/)\.\.?(?:/|$)#', $decoded) === 1;
    }
}
