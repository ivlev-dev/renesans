<?php

declare(strict_types=1);

namespace Renesans\Mailer\Internal;

final class HeaderEncoder
{
    private const ENCODED_WORD_CHUNK_BYTES = 30;

    public static function hasNonAscii(string $value): bool
    {
        return preg_match('/[^\x00-\x7F]/', $value) === 1;
    }

    public static function encodeDisplayName(?string $name): string
    {
        if ($name === null || $name === '') {
            return '';
        }

        if (self::hasNonAscii($name)) {
            return self::encodeWords($name);
        }

        if (preg_match('/^[A-Za-z0-9!#$%&\'*+\-\/=?^_`{|}~ ]+$/D', $name) === 1
            && trim($name) === $name
            && !str_contains($name, '  ')
        ) {
            return $name;
        }

        return '"' . self::escapeQuotedString($name) . '"';
    }

    public static function encodeSubject(string $subject): string
    {
        if (self::hasNonAscii($subject)) {
            return self::encodeWords($subject);
        }

        return $subject;
    }

    public static function encodeWords(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $words = [];

        if (preg_match('//u', $value) !== 1) {
            foreach (str_split($value, self::ENCODED_WORD_CHUNK_BYTES) as $chunk) {
                $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
            }

            return implode(' ', $words);
        }

        $length = strlen($value);
        $offset = 0;

        while ($offset < $length) {
            $chunk = mb_strcut($value, $offset, self::ENCODED_WORD_CHUNK_BYTES, 'UTF-8');

            if ($chunk === '') {
                $chunk = $value[$offset];
            }

            $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
            $offset += strlen($chunk);
        }

        return implode(' ', $words);
    }

    public static function foldHeader(string $name, string $value, int $maxLineLength = 78): string
    {
        $prefix = $name . ': ';

        if (strlen($prefix) + strlen($value) <= $maxLineLength) {
            return $prefix . $value;
        }

        $parts = explode(' ', $value);
        $count = count($parts);
        $current = $prefix . $parts[0];
        $lines = [];

        for ($index = 1; $index < $count; $index++) {
            $token = $parts[$index];

            if (strlen($current) + 1 + strlen($token) > $maxLineLength) {
                $lines[] = $current;
                $current = ' ' . $token;

                continue;
            }

            $current .= ' ' . $token;
        }

        $lines[] = $current;

        return implode("\r\n", $lines);
    }

    public static function normalizeCrlf(string $value): string
    {
        if (!str_contains($value, "\r") && !str_contains($value, "\n")) {
            return $value;
        }

        return preg_replace('/\r\n|\r|\n/', "\r\n", $value) ?? $value;
    }

    public static function isSevenBit(string $value): bool
    {
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\xFF]/', $value) === 1) {
            return false;
        }

        if (str_contains($value, "\r") && preg_match('/\r(?!\n)/', $value) === 1) {
            $lines = preg_split('/\r\n|\r|\n/', $value);

            if ($lines === false) {
                return false;
            }

            foreach ($lines as $line) {
                if (strlen($line) > 998) {
                    return false;
                }
            }

            return true;
        }

        foreach (explode("\n", $value) as $line) {
            $lineLength = strlen($line);

            if ($lineLength > 0 && $line[$lineLength - 1] === "\r") {
                $lineLength--;
            }

            if ($lineLength > 998) {
                return false;
            }
        }

        return true;
    }

    public static function encodeQuotedPrintable(string $value): string
    {
        static $map = null;

        if ($map === null) {
            $map = [];

            for ($ordinal = 0; $ordinal < 256; $ordinal++) {
                if (($ordinal >= 33 && $ordinal <= 126 && $ordinal !== 61) || $ordinal === 9 || $ordinal === 32) {
                    continue;
                }

                $map[chr($ordinal)] = sprintf('=%02X', $ordinal);
            }
        }

        $normalized = self::normalizeCrlf($value);
        $lines = explode("\r\n", $normalized);
        $output = [];

        foreach ($lines as $line) {
            $length = strlen($line);

            if ($length === 0) {
                $output[] = '';

                continue;
            }

            $encoded = strtr($line, $map);
            $lastCharacter = $line[$length - 1];

            if ($lastCharacter === ' ') {
                $encoded = substr($encoded, 0, -1) . '=20';
            } elseif ($lastCharacter === "\t") {
                $encoded = substr($encoded, 0, -1) . '=09';
            }

            $encodedLength = strlen($encoded);

            if ($encodedLength <= 75) {
                $output[] = $encoded;

                continue;
            }

            $offset = 0;

            while ($offset < $encodedLength) {
                $end = $offset + 75;

                if ($end >= $encodedLength) {
                    $output[] = substr($encoded, $offset);

                    break;
                }

                if ($encoded[$end - 1] === '=') {
                    $end--;
                } elseif ($encoded[$end - 2] === '=') {
                    $end -= 2;
                }

                $output[] = substr($encoded, $offset, $end - $offset) . '=';
                $offset = $end;
            }
        }

        return implode("\r\n", $output);
    }

    public static function encodeBase64(string $value): string
    {
        if ($value === '') {
            return '';
        }

        return rtrim(chunk_split(base64_encode($value), 76, "\r\n"), "\r\n");
    }

    public static function escapeQuotedString(string $value): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }

    public static function isAsciiFilename(string $value): bool
    {
        return preg_match('/[^\x20-\x7E]/', $value) !== 1;
    }
}
