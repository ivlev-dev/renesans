<?php

declare(strict_types=1);

namespace Renesans\Security\Internal;

final class Host
{
    private const int CACHE_LIMIT = 512;

    /**
     * @var array<string, array{host: string, port: ?int}|null>
     */
    private static array $splitCache = [];

    /**
     * @return array{host: string, port: ?int}|null
     */
    public static function split(string $value): ?array
    {
        if (array_key_exists($value, self::$splitCache)) {
            return self::$splitCache[$value];
        }

        $result = self::splitUncached($value);

        if (strlen($value) <= 512 && count(self::$splitCache) < self::CACHE_LIMIT) {
            self::$splitCache[$value] = $result;
        }

        return $result;
    }

    public static function normalize(string $value): ?string
    {
        $parts = self::split($value);

        if ($parts === null) {
            return null;
        }

        return $parts['port'] === null
            ? $parts['host']
            : $parts['host'] . ':' . $parts['port'];
    }

    /**
     * @return array{host: string, port: ?int}|null
     */
    private static function splitUncached(string $value): ?array
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || strlen($value) > 300) {
            return null;
        }

        if (strpbrk($value, " \t\r\n\0;,\\/\"'`") !== false) {
            return null;
        }

        if ($value[0] === '[') {
            $end = strpos($value, ']');

            if ($end === false) {
                return null;
            }

            $address = substr($value, 1, $end - 1);
            $binary = @inet_pton($address);

            if ($binary === false || strlen($binary) !== 16) {
                return null;
            }

            $normalized = IpAddress::normalize($address);

            if ($normalized === null) {
                return null;
            }

            $rest = substr($value, $end + 1);
            $port = null;

            if ($rest !== '') {
                if ($rest[0] !== ':') {
                    return null;
                }

                $port = IpAddress::parsePort(substr($rest, 1));

                if ($port === null) {
                    return null;
                }
            }

            return ['host' => '[' . $normalized . ']', 'port' => $port];
        }

        if (str_contains($value, ':')) {
            $colon = strrpos($value, ':');

            if ($colon === false || str_contains(substr($value, 0, $colon), ':')) {
                return null;
            }

            $host = substr($value, 0, $colon);
            $port = IpAddress::parsePort(substr($value, $colon + 1));

            if ($port === null) {
                return null;
            }
        } else {
            $host = $value;
            $port = null;
        }

        $normalizedHost = self::normalizeHostnameOrIpv4($host);

        if ($normalizedHost === null) {
            return null;
        }

        return ['host' => $normalizedHost, 'port' => $port];
    }

    private static function normalizeHostnameOrIpv4(string $host): ?string
    {
        if ($host === '') {
            return null;
        }

        $binary = @inet_pton($host);

        if ($binary !== false) {
            if (strlen($binary) !== 4) {
                return null;
            }

            $normalized = inet_ntop($binary);

            return $normalized === false ? null : $normalized;
        }

        if (strspn($host, '0123456789.') === strlen($host)) {
            return null;
        }

        $host = rtrim(strtolower($host), '.');

        if ($host === '' || strlen($host) > 253) {
            return null;
        }

        if (strspn($host, 'abcdefghijklmnopqrstuvwxyz0123456789.-') !== strlen($host)) {
            return null;
        }

        $labels = explode('.', $host);

        foreach ($labels as $label) {
            $length = strlen($label);

            if (
                $length === 0
                || $length > 63
                || $label[0] === '-'
                || $label[$length - 1] === '-'
            ) {
                return null;
            }
        }

        return $host;
    }
}
