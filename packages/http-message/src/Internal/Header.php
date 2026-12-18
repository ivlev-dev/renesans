<?php

declare(strict_types=1);

namespace Renesans\Http\Message\Internal;

use InvalidArgumentException;

final class Header
{
    private const NAME_CHARS = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    private const CACHE_LIMIT = 512;

    /** @var array<string, string> */
    private static array $cache = [];

    private function __construct()
    {
    }

    public static function key(string $name): string
    {
        $cached = self::$cache[$name] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        $length = \strlen($name);

        if ($length === 0 || \strspn($name, self::NAME_CHARS) !== $length) {
            throw new InvalidArgumentException('Invalid header name: ' . $name);
        }

        $key = \strtolower($name);

        if (\count(self::$cache) < self::CACHE_LIMIT) {
            self::$cache[$name] = $key;
        }

        return $key;
    }
}
