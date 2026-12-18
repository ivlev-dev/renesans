<?php

declare(strict_types=1);

namespace Renesans\Http2\Hpack;

final class HpackStaticTable
{
    public const int SIZE = 61;

    /**
     * @var list<array{0: string, 1: string}>
     */
    private const array ENTRIES = [
        [':authority', ''],
        [':method', 'GET'],
        [':method', 'POST'],
        [':path', '/'],
        [':path', '/index.html'],
        [':scheme', 'http'],
        [':scheme', 'https'],
        [':status', '200'],
        [':status', '204'],
        [':status', '206'],
        [':status', '304'],
        [':status', '400'],
        [':status', '404'],
        [':status', '500'],
        ['accept-charset', ''],
        ['accept-encoding', 'gzip, deflate'],
        ['accept-language', ''],
        ['accept-ranges', ''],
        ['accept', ''],
        ['access-control-allow-origin', ''],
        ['age', ''],
        ['allow', ''],
        ['authorization', ''],
        ['cache-control', ''],
        ['content-disposition', ''],
        ['content-encoding', ''],
        ['content-language', ''],
        ['content-length', ''],
        ['content-location', ''],
        ['content-range', ''],
        ['content-type', ''],
        ['cookie', ''],
        ['date', ''],
        ['etag', ''],
        ['expect', ''],
        ['expires', ''],
        ['from', ''],
        ['host', ''],
        ['if-match', ''],
        ['if-modified-since', ''],
        ['if-none-match', ''],
        ['if-range', ''],
        ['if-unmodified-since', ''],
        ['last-modified', ''],
        ['link', ''],
        ['location', ''],
        ['max-forwards', ''],
        ['proxy-authenticate', ''],
        ['proxy-authorization', ''],
        ['range', ''],
        ['referer', ''],
        ['refresh', ''],
        ['retry-after', ''],
        ['server', ''],
        ['set-cookie', ''],
        ['strict-transport-security', ''],
        ['transfer-encoding', ''],
        ['user-agent', ''],
        ['vary', ''],
        ['via', ''],
        ['www-authenticate', ''],
    ];

    /**
     * @var array<string, int>|null
     */
    private static ?array $names = null;

    /**
     * @var array<string, array<string, int>>|null
     */
    private static ?array $exact = null;

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function entries(): array
    {
        return self::ENTRIES;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public static function get(int $index): ?array
    {
        if ($index < 1 || $index > self::SIZE) {
            return null;
        }

        return self::ENTRIES[$index - 1];
    }

    /**
     * @return array<string, int>
     */
    public static function nameMap(): array
    {
        if (self::$names === null) {
            $names = [];
            foreach (self::ENTRIES as $i => [$entryName]) {
                if (!isset($names[$entryName])) {
                    $names[$entryName] = $i + 1;
                }
            }
            self::$names = $names;
        }

        return self::$names;
    }

    /**
     * @return array<string, array<string, int>>
     */
    public static function exactMap(): array
    {
        if (self::$exact === null) {
            $exact = [];
            foreach (self::ENTRIES as $i => [$entryName, $entryValue]) {
                if (!isset($exact[$entryName][$entryValue])) {
                    $exact[$entryName][$entryValue] = $i + 1;
                }
            }
            self::$exact = $exact;
        }

        return self::$exact;
    }

    public static function findName(string $name): ?int
    {
        return self::nameMap()[$name] ?? null;
    }

    public static function findExact(string $name, string $value): ?int
    {
        return self::exactMap()[$name][$value] ?? null;
    }
}
