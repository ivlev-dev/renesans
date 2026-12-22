<?php

declare(strict_types=1);

namespace Renesans\Http\Compression;

final class AcceptEncoding
{
    private const TOKEN_CHARS = 'abcdefghijklmnopqrstuvwxyz0123456789!#$&*^_.+-';

    /**
     * @param list<string> $headerValues
     * @param list<CompressionAlgorithm> $algorithms
     */
    public static function negotiate(array $headerValues, CompressionOptions $options, ?array $algorithms = null): ?CompressionAlgorithm
    {
        if (!$options->enabled) {
            return null;
        }

        $quality = self::parse($headerValues);

        if ($quality === null) {
            return null;
        }

        $candidates = $algorithms ?? $options->algorithmList();

        return self::select($quality, $candidates);
    }

    /**
     * @param list<string> $headerValues
     * @param list<string> $availableTokens
     * @param list<string> $priorityTokens
     */
    public static function negotiateTokens(
        array $headerValues,
        array $availableTokens,
        array $priorityTokens,
    ): ?string {
        $quality = self::parse($headerValues);

        if ($quality === null) {
            return null;
        }

        $available = [];

        foreach ($availableTokens as $token) {
            $normalized = \strtolower(\trim($token));

            if ($normalized !== '') {
                $available[$normalized] = true;
            }
        }

        $ordered = [];
        $seen = [];

        foreach ($priorityTokens as $token) {
            $normalized = \strtolower(\trim($token));

            if ($normalized === '' || isset($seen[$normalized]) || !isset($available[$normalized])) {
                continue;
            }

            $algorithm = CompressionAlgorithm::fromToken($normalized);

            if ($algorithm === null) {
                continue;
            }

            $seen[$normalized] = true;
            $ordered[] = $algorithm;
        }

        foreach ($availableTokens as $token) {
            $normalized = \strtolower(\trim($token));

            if ($normalized === '' || isset($seen[$normalized])) {
                continue;
            }

            $algorithm = CompressionAlgorithm::fromToken($normalized);

            if ($algorithm === null) {
                continue;
            }

            $seen[$normalized] = true;
            $ordered[] = $algorithm;
        }

        $selected = self::select($quality, $ordered);

        return $selected?->token();
    }

    /**
     * @param list<string> $headerValues
     * @return array<string, float>|null
     */
    private static function parse(array $headerValues): ?array
    {
        $quality = [];
        $hasEntries = false;

        foreach ($headerValues as $line) {
            foreach (\explode(',', $line) as $part) {
                $part = \trim($part);

                if ($part === '') {
                    continue;
                }

                $semicolon = \strpos($part, ';');

                if ($semicolon === false) {
                    $token = \strtolower($part);

                    if (\strspn($token, self::TOKEN_CHARS) !== \strlen($token)) {
                        continue;
                    }

                    $hasEntries = true;
                    $quality[$token] = 1.0;

                    continue;
                }

                $segments = \explode(';', $part);
                $token = \strtolower(\trim($segments[0]));

                if ($token === '' || \strspn($token, self::TOKEN_CHARS) !== \strlen($token)) {
                    continue;
                }

                $q = 1.0;
                $valid = true;
                $segmentCount = \count($segments);

                for ($index = 1; $index < $segmentCount; $index++) {
                    $parameter = \trim($segments[$index]);

                    if ($parameter === '') {
                        continue;
                    }

                    $equals = \strpos($parameter, '=');

                    if ($equals === false) {
                        continue;
                    }

                    if (\strtolower(\trim(\substr($parameter, 0, $equals))) !== 'q') {
                        continue;
                    }

                    $parsed = self::parseQuality(\trim(\substr($parameter, $equals + 1)));

                    if ($parsed === null) {
                        $valid = false;
                        break;
                    }

                    $q = $parsed;
                }

                if (!$valid) {
                    continue;
                }

                $hasEntries = true;
                $existing = $quality[$token] ?? null;

                if ($existing === null || $q > $existing) {
                    $quality[$token] = $q;
                }
            }
        }

        if (!$hasEntries) {
            return null;
        }

        return $quality;
    }

    private static function parseQuality(string $value): ?float
    {
        $length = \strlen($value);

        if ($length === 0 || $length > 5) {
            return null;
        }

        $first = $value[0];

        if ($first === '0') {
            if ($length === 1) {
                return 0.0;
            }

            if ($value[1] !== '.') {
                return null;
            }

            $digits = \substr($value, 2);

            if (\strspn($digits, '0123456789') !== \strlen($digits)) {
                return null;
            }

            return (float) $value;
        }

        if ($first === '1') {
            if ($length === 1) {
                return 1.0;
            }

            if ($value[1] !== '.') {
                return null;
            }

            $digits = \substr($value, 2);

            return \strspn($digits, '0') === \strlen($digits) ? 1.0 : null;
        }

        return null;
    }

    /**
     * @param array<string, float> $quality
     * @param list<CompressionAlgorithm> $candidates
     */
    private static function select(array $quality, array $candidates): ?CompressionAlgorithm
    {
        $wildcard = $quality['*'] ?? null;
        $best = null;
        $bestQ = 0.0;
        $gzipToken = CompressionAlgorithm::Gzip->value;

        foreach ($candidates as $candidate) {
            $token = $candidate->value;
            $explicit = null;

            if (isset($quality[$token])) {
                $explicit = $quality[$token];
            } elseif ($token === $gzipToken && isset($quality['x-gzip'])) {
                $explicit = $quality['x-gzip'];
            }

            $q = $explicit ?? $wildcard ?? 0.0;

            if ($q <= 0.0) {
                continue;
            }

            if ($best === null || $q > $bestQ) {
                $best = $candidate;
                $bestQ = $q;
            }
        }

        return $best;
    }
}
