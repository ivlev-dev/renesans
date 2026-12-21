<?php

declare(strict_types=1);

namespace Renesans\Security\Internal;

final class IpAddress
{
    private const int CACHE_LIMIT = 512;

    private const string NODE_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-';

    /**
     * @var array<string, string|null>
     */
    private static array $normalizeCache = [];

    /**
     * @var array<string, string|null>
     */
    private static array $binaryCache = [];

    /**
     * @var array<string, array{ip: string, port: ?int}|null>
     */
    private static array $nodeCache = [];

    /**
     * @var array<string, string|null>
     */
    private static array $nodeNormalizeCache = [];

    public static function normalize(string $ip): ?string
    {
        if (array_key_exists($ip, self::$normalizeCache)) {
            return self::$normalizeCache[$ip];
        }

        $result = self::normalizeUncached($ip);

        if (strlen($ip) <= 128) {
            if (count(self::$normalizeCache) >= self::CACHE_LIMIT) {
                unset(self::$normalizeCache[array_key_first(self::$normalizeCache)]);
            }
            self::$normalizeCache[$ip] = $result;
        }

        return $result;
    }

    public static function toBinary(string $ip): ?string
    {
        if (array_key_exists($ip, self::$binaryCache)) {
            return self::$binaryCache[$ip];
        }

        $result = self::toBinaryUncached($ip);

        if (strlen($ip) <= 128) {
            if (count(self::$binaryCache) >= self::CACHE_LIMIT) {
                unset(self::$binaryCache[array_key_first(self::$binaryCache)]);
            }
            self::$binaryCache[$ip] = $result;
        }

        return $result;
    }

    public static function mappedToIpv4(string $binary): ?string
    {
        if (strlen($binary) !== 16) {
            return null;
        }

        if (substr($binary, 0, 12) !== "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            return null;
        }

        return substr($binary, 12, 4);
    }

    /**
     * @return array{ip: string, port: ?int}|null
     */
    public static function parseNode(string $value): ?array
    {
        if (array_key_exists($value, self::$nodeCache)) {
            return self::$nodeCache[$value];
        }

        $result = self::parseNodeUncached($value);

        if (strlen($value) <= 128) {
            if (count(self::$nodeCache) >= self::CACHE_LIMIT) {
                unset(self::$nodeCache[array_key_first(self::$nodeCache)]);
            }
            self::$nodeCache[$value] = $result;
        }

        return $result;
    }

    public static function normalizeNode(string $value): ?string
    {
        if (array_key_exists($value, self::$nodeNormalizeCache)) {
            return self::$nodeNormalizeCache[$value];
        }

        $result = self::normalizeNodeUncached($value);

        if (strlen($value) <= 128) {
            if (count(self::$nodeNormalizeCache) >= self::CACHE_LIMIT) {
                unset(self::$nodeNormalizeCache[array_key_first(self::$nodeNormalizeCache)]);
            }
            self::$nodeNormalizeCache[$value] = $result;
        }

        return $result;
    }

    public static function parsePort(string $value): ?int
    {
        $value = trim($value);

        if ($value === '' || strlen($value) > 5 || !ctype_digit($value)) {
            return null;
        }

        $port = (int) $value;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    private static function normalizeUncached(string $ip): ?string
    {
        $ip = trim($ip);

        if ($ip === '') {
            return null;
        }

        $binary = @inet_pton($ip);

        if ($binary === false) {
            return null;
        }

        if (strlen($binary) === 16) {
            $mapped = self::mappedToIpv4($binary);

            if ($mapped !== null) {
                $binary = $mapped;
            }
        }

        $normalized = inet_ntop($binary);

        return $normalized === false ? null : $normalized;
    }

    private static function toBinaryUncached(string $ip): ?string
    {
        $ip = trim($ip);

        if ($ip === '') {
            return null;
        }

        $binary = @inet_pton($ip);

        if ($binary === false) {
            return null;
        }

        if (strlen($binary) === 16) {
            $mapped = self::mappedToIpv4($binary);

            if ($mapped !== null) {
                return $mapped;
            }
        }

        return $binary;
    }

    /**
     * @return array{ip: string, port: ?int}|null
     */
    private static function parseNodeUncached(string $value): ?array
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if ($value[0] === '[') {
            $end = strpos($value, ']');

            if ($end === false) {
                return null;
            }

            $host = substr($value, 1, $end - 1);
            $binary = @inet_pton($host);

            if ($binary === false || strlen($binary) !== 16) {
                return null;
            }

            $ip = self::binaryToString($binary);

            if ($ip === null) {
                return null;
            }

            $rest = substr($value, $end + 1);

            if ($rest === '') {
                return ['ip' => $ip, 'port' => null];
            }

            if ($rest[0] !== ':') {
                return null;
            }

            $port = self::parsePort(substr($rest, 1));

            return $port === null ? null : ['ip' => $ip, 'port' => $port];
        }

        $binary = @inet_pton($value);

        if ($binary !== false) {
            $ip = self::binaryToString($binary);

            return $ip === null ? null : ['ip' => $ip, 'port' => null];
        }

        $colon = strrpos($value, ':');

        if ($colon !== false) {
            $host = substr($value, 0, $colon);
            $portPart = substr($value, $colon + 1);
            $hostBinary = @inet_pton($host);

            if ($hostBinary === false || strlen($hostBinary) !== 4) {
                return null;
            }

            $port = self::parsePort($portPart);

            if ($port === null) {
                return null;
            }

            $ip = inet_ntop($hostBinary);

            return $ip === false ? null : ['ip' => $ip, 'port' => $port];
        }

        return null;
    }

    private static function normalizeNodeUncached(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (strtolower($value) === 'unknown') {
            return 'unknown';
        }

        if ($value[0] === '_' && strlen($value) > 1 && strspn($value, self::NODE_CHARS, 1) === strlen($value) - 1) {
            return $value;
        }

        $node = self::parseNode($value);

        if ($node === null) {
            return null;
        }

        $ip = $node['ip'];

        if (str_contains($ip, ':')) {
            $ip = '[' . $ip . ']';
        }

        return $node['port'] === null ? $ip : $ip . ':' . $node['port'];
    }

    private static function binaryToString(string $binary): ?string
    {
        if (strlen($binary) === 16) {
            $mapped = self::mappedToIpv4($binary);

            if ($mapped !== null) {
                $binary = $mapped;
            }
        }

        $normalized = inet_ntop($binary);

        return $normalized === false ? null : $normalized;
    }
}
