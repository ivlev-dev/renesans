<?php

declare(strict_types=1);

namespace Renesans\DevServer;

use InvalidArgumentException;

final class PathFilter
{
    private const CACHE_LIMIT = 2048;

    /**
     * @var list<array{root: string, prefix: string, prefixLength: int}>
     */
    private array $roots = [];

    /**
     * @var list<string>
     */
    private array $regexPatterns = [];

    /**
     * @var list<string>
     */
    private array $plainPathPatterns = [];

    /**
     * @var array<string, true>
     */
    private array $plainSegments = [];

    private ?string $globFullRegex = null;

    private ?string $globSegmentRegex = null;

    /**
     * @var array<string, true>
     */
    private array $extensions = [];

    /**
     * @var array<string, bool>
     */
    private array $cache = [];

    /**
     * @var array<string, bool>
     */
    private array $extensionCache = [];

    /**
     * @param list<string> $roots
     * @param list<string> $ignorePatterns
     * @param list<string> $extensions
     */
    public function __construct(array $roots, array $ignorePatterns = [], array $extensions = [])
    {
        $normalizedRoots = [];

        foreach ($roots as $root) {
            $normalized = str_replace('\\', '/', $root);
            $normalized = $normalized === '/' ? '/' : rtrim($normalized, '/');

            if ($normalized === '') {
                $normalized = '/';
            }

            if (!in_array($normalized, $normalizedRoots, true)) {
                $normalizedRoots[] = $normalized;
            }
        }

        usort($normalizedRoots, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($normalizedRoots as $root) {
            $prefix = $root === '/' ? '/' : $root . '/';
            $this->roots[] = [
                'root' => $root,
                'prefix' => $prefix,
                'prefixLength' => strlen($prefix),
            ];
        }

        $globFullParts = [];
        $globSegmentParts = [];

        foreach ($ignorePatterns as $pattern) {
            if (!self::isString($pattern) || trim($pattern) === '') {
                throw new InvalidArgumentException('Ignore patterns must be non-empty strings');
            }

            if ($pattern[0] === '/' && ($lastSlash = strrpos($pattern, '/')) !== false && $lastSlash > 0) {
                // Invalid caller-supplied pattern is expected; failure is reported via false.
                if (@preg_match($pattern, '') === false) {
                    throw new InvalidArgumentException(sprintf('Invalid ignore regex pattern "%s"', $pattern));
                }

                $this->regexPatterns[] = $pattern;

                continue;
            }

            $normalized = str_replace('\\', '/', $pattern);

            if (strpbrk($normalized, '*?[') !== false) {
                $glob = rtrim($normalized, '/');
                $fullPart = '(?:' . self::globToRegex($glob, false) . ')';

                if (self::quietIntOrFalse(fn (): int|false => preg_match('~\A' . $fullPart . '\z~', '')) === false) {
                    throw new InvalidArgumentException(sprintf('Invalid ignore glob pattern "%s"', $pattern));
                }

                $globFullParts[] = $fullPart;

                if (!str_contains($glob, '/')) {
                    $segmentPart = '(?:' . self::globToRegex($glob, true) . ')';

                    if (self::quietIntOrFalse(fn (): int|false => preg_match('~(?:^|/)(?:' . $segmentPart . ')(?=/|$)~', '')) === false) {
                        throw new InvalidArgumentException(sprintf('Invalid ignore glob pattern "%s"', $pattern));
                    }

                    $globSegmentParts[] = $segmentPart;
                }

                continue;
            }

            $plain = trim($normalized, '/');

            if ($plain === '') {
                throw new InvalidArgumentException(sprintf('Invalid ignore pattern "%s"', $pattern));
            }

            if (str_contains($plain, '/')) {
                $this->plainPathPatterns[] = $plain;
            } else {
                $this->plainSegments[$plain] = true;
            }
        }

        if ($globFullParts !== []) {
            $regex = '~\A(?:' . implode('|', $globFullParts) . ')\z~';
            $this->globFullRegex = $regex;

            if (self::quietIntOrFalse(fn (): int|false => preg_match($regex, '')) === false) {
                throw new InvalidArgumentException('Invalid ignore glob pattern');
            }
        }

        if ($globSegmentParts !== []) {
            $regex = '~(?:^|/)(?:' . implode('|', $globSegmentParts) . ')(?=/|$)~';
            $this->globSegmentRegex = $regex;

            if (self::quietIntOrFalse(fn (): int|false => preg_match($regex, '')) === false) {
                throw new InvalidArgumentException('Invalid ignore glob pattern');
            }
        }

        foreach ($extensions as $extension) {
            if (!self::isString($extension) || trim(ltrim($extension, '.')) === '') {
                throw new InvalidArgumentException('Extensions must be non-empty strings');
            }

            $this->extensions[strtolower(ltrim(trim($extension), '.'))] = true;
        }
    }

    public function isIgnored(string $path): bool
    {
        $normalized = str_contains($path, '\\') ? str_replace('\\', '/', $path) : $path;
        $cached = $this->cache[$normalized] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $result = $this->matchesIgnored($normalized);

        if (count($this->cache) >= self::CACHE_LIMIT) {
            $this->cache = [];
        }

        $this->cache[$normalized] = $result;

        return $result;
    }

    public function extensionAllowed(string $path): bool
    {
        if ($this->extensions === []) {
            return true;
        }

        $cached = $this->extensionCache[$path] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $result = false;
        $dot = strrpos($path, '.');

        if ($dot !== false) {
            $slash = strrpos($path, '/');

            if (($slash === false || $dot > $slash) && $dot !== strlen($path) - 1) {
                $result = isset($this->extensions[strtolower(substr($path, $dot + 1))]);
            }
        }

        if (count($this->extensionCache) >= self::CACHE_LIMIT) {
            $this->extensionCache = [];
        }

        $this->extensionCache[$path] = $result;

        return $result;
    }

    private function matchesIgnored(string $normalized): bool
    {
        $relative = $this->relativePath($normalized);

        if ($relative === '') {
            return false;
        }

        foreach ($this->regexPatterns as $pattern) {
            if (preg_match($pattern, $relative) === 1) {
                return true;
            }
        }

        if ($this->globFullRegex !== null && preg_match($this->globFullRegex, $relative) === 1) {
            return true;
        }

        if ($this->plainSegments !== []) {
            foreach (explode('/', $relative) as $segment) {
                if (isset($this->plainSegments[$segment])) {
                    return true;
                }
            }
        }

        if ($this->globSegmentRegex !== null && preg_match($this->globSegmentRegex, $relative) === 1) {
            return true;
        }

        foreach ($this->plainPathPatterns as $pattern) {
            if ($relative === $pattern || str_starts_with($relative, $pattern . '/')) {
                return true;
            }
        }

        return false;
    }

    private function relativePath(string $normalized): string
    {
        foreach ($this->roots as $root) {
            if ($normalized === $root['root']) {
                return '';
            }

            if (str_starts_with($normalized, $root['prefix'])) {
                return substr($normalized, $root['prefixLength']);
            }
        }

        return basename($normalized);
    }

    private static function globToRegex(string $glob, bool $segment): string
    {
        $length = strlen($glob);
        $regex = '';
        $i = 0;
        $star = $segment ? '[^/\n]*' : '.*';
        $question = $segment ? '[^/\n]' : '.';

        while ($i < $length) {
            $char = $glob[$i];

            if ($char === '*') {
                $regex .= $star;
                $i++;

                continue;
            }

            if ($char === '?') {
                $regex .= $question;
                $i++;

                continue;
            }

            if ($char !== '[') {
                $regex .= preg_quote($char, '~');
                $i++;

                continue;
            }

            $j = $i + 1;
            $negated = false;

            if ($j < $length && ($glob[$j] === '!' || $glob[$j] === '^')) {
                $negated = true;
                $j++;
            }

            if ($j < $length && $glob[$j] === ']') {
                $j++;
            }

            $close = strpos($glob, ']', $j);

            if ($close === false) {
                $regex .= preg_quote('[', '~');
                $i++;

                continue;
            }

            $content = substr($glob, $i + 1, $close - $i - 1);

            if ($negated) {
                $content = substr($content, 1);
            }

            $class = '';

            for ($k = 0, $contentLength = strlen($content); $k < $contentLength; $k++) {
                $member = $content[$k];

                if ($member === '~' || $member === '\\' || $member === '[' || $member === '^' || $member === ']') {
                    $class .= '\\' . $member;
                } else {
                    $class .= $member;
                }
            }

            $regex .= '[' . ($negated ? '^' : '') . $class . ']';
            $i = $close + 1;
        }

        return $regex;
    }

    private static function isString(mixed $value): bool
    {
        return is_string($value);
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_int($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
