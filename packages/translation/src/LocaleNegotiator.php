<?php

declare(strict_types=1);

namespace Renesans\Translation;

final class LocaleNegotiator
{
    /**
     * @return array<string, float>
     */
    public function parse(string $header): array
    {
        $result = $this->parseEntries($header);

        if (count($result) > 1) {
            arsort($result, SORT_NUMERIC);
        }

        return $result;
    }

    /**
     * @param list<string> $supported
     */
    public function negotiate(string $header, array $supported, ?string $default = null): ?string
    {
        $fallback = $default ?? ($supported[0] ?? null);
        if ($supported === []) {
            return $fallback;
        }

        $supportedByLower = [];
        $supportedByPrimary = [];

        foreach ($supported as $locale) {
            $lower = strtolower($locale);

            if (!isset($supportedByLower[$lower])) {
                $supportedByLower[$lower] = $locale;
            }

            $hyphen = strpos($lower, '-');
            $primary = $hyphen === false ? $lower : substr($lower, 0, $hyphen);

            if (!isset($supportedByPrimary[$primary])) {
                $supportedByPrimary[$primary] = $locale;
            }
        }

        $bestQuality = null;
        $bestResult = null;
        $matched = false;

        foreach ($this->parseEntries($header) as $tag => $quality) {
            if ($bestQuality !== null && $quality <= $bestQuality) {
                continue;
            }

            $found = false;
            $result = null;

            if ($tag === '*') {
                $found = true;
                $result = $fallback;
            } elseif (isset($supportedByLower[$tag])) {
                $found = true;
                $result = $supportedByLower[$tag];
            } else {
                $hyphen = strpos($tag, '-');
                $primary = $hyphen === false ? $tag : substr($tag, 0, $hyphen);

                if (isset($supportedByPrimary[$primary])) {
                    $found = true;
                    $result = $supportedByPrimary[$primary];
                }
            }

            if ($found) {
                $bestQuality = $quality;
                $bestResult = $result;
                $matched = true;
            }
        }

        return $matched ? $bestResult : $fallback;
    }

    /**
     * @return array<string, float>
     */
    private function parseEntries(string $header): array
    {
        if ($header === '') {
            return [];
        }

        $entries = [];

        foreach (explode(',', $header) as $part) {
            $semicolon = strpos($part, ';');

            if ($semicolon === false) {
                $tag = trim($part);
                $quality = 1.0;
            } else {
                $tag = trim(substr($part, 0, $semicolon));
                $quality = 1.0;
                $rest = substr($part, $semicolon + 1);

                if (str_contains($rest, ';')) {
                    foreach (explode(';', $rest) as $parameter) {
                        $parsed = self::parseQuality($parameter);

                        if ($parsed !== null) {
                            $quality = $parsed;
                        }
                    }
                } else {
                    $parsed = self::parseQuality($rest);

                    if ($parsed !== null) {
                        $quality = $parsed;
                    }
                }
            }

            if ($tag === '' || !self::isValidTag($tag) || $quality <= 0.0) {
                continue;
            }

            $key = strtolower($tag);

            if (isset($entries[$key])) {
                continue;
            }

            $entries[$key] = $quality;
        }

        return $entries;
    }

    private static function isValidTag(string $tag): bool
    {
        if ($tag === '*') {
            return true;
        }

        $length = strlen($tag);
        $segmentLength = strspn($tag, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ');

        if ($segmentLength < 1 || $segmentLength > 8) {
            return false;
        }

        $index = $segmentLength;

        while ($index < $length) {
            if ($tag[$index] !== '-') {
                return false;
            }

            $index++;
            $segmentLength = strspn(
                $tag,
                'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
                $index,
            );

            if ($segmentLength < 1 || $segmentLength > 8) {
                return false;
            }

            $index += $segmentLength;
        }

        return true;
    }

    private static function parseQuality(string $parameter): ?float
    {
        $value = trim($parameter);
        $length = strlen($value);

        if ($length < 3 || ($value[0] !== 'q' && $value[0] !== 'Q')) {
            return null;
        }

        if ($length === 5 && $value[1] === '=' && $value[3] === '.' && ($value[2] === '0' || $value[2] === '1')) {
            $digit = ord($value[4]) - 48;

            if ($digit < 0 || $digit > 9) {
                return null;
            }

            if ($value[2] === '1') {
                return $digit === 0 ? 1.0 : null;
            }

            return (float) substr($value, 2);
        }

        $index = 1;
        $index += strspn($value, " \t\n\r\v\f", $index);

        if ($index >= $length || $value[$index] !== '=') {
            return null;
        }

        $index++;
        $index += strspn($value, " \t\n\r\v\f", $index);

        if ($index >= $length) {
            return null;
        }

        $number = substr($value, $index);
        $numberLength = strlen($number);

        if ($number[0] === '0') {
            if ($number === '0') {
                return 0.0;
            }

            if ($numberLength <= 5 && $number[1] === '.') {
                $digits = substr($number, 2);

                if (strspn($digits, '0123456789') !== strlen($digits)) {
                    return null;
                }

                return (float) $number;
            }

            return null;
        }

        if ($number[0] === '1') {
            if ($number === '1') {
                return 1.0;
            }

            if ($numberLength <= 6 && $number[1] === '.' && strspn(substr($number, 2), '0') === $numberLength - 2) {
                return 1.0;
            }
        }

        return null;
    }
}
