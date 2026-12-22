<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Http\Client\HttpClientOptions;

final class ResponseDecoder
{
    private const array SUPPORTED_CODINGS = [
        'gzip' => true,
        'x-gzip' => true,
        'deflate' => true,
        'br' => true,
        'zstd' => true,
    ];

    /**
     * @param array<string, list<string>> $headers
     */
    public static function shouldDecode(array $headers, HttpClientOptions $options): bool
    {
        if (!$options->decompress) {
            return false;
        }

        $codings = self::parseCodings($headers);

        if ($codings === null) {
            return false;
        }

        $hasRealCoding = false;

        foreach ($codings as $coding) {
            if ($coding === 'identity') {
                continue;
            }

            if (!isset(self::SUPPORTED_CODINGS[$coding])) {
                return false;
            }

            $hasRealCoding = true;
        }

        return $hasRealCoding;
    }

    /**
     * @param array<string, list<string>> $headers
     * @return array{headers: array<string, list<string>>, body: string}
     */
    public static function decode(array $headers, string $body, HttpClientOptions $options): array
    {
        if (!$options->decompress || $body === '') {
            return ['headers' => $headers, 'body' => $body];
        }

        $codings = self::parseCodings($headers);

        if ($codings === null) {
            return ['headers' => $headers, 'body' => $body];
        }

        $hasRealCoding = false;

        foreach ($codings as $coding) {
            if ($coding === 'identity') {
                continue;
            }

            if (!isset(self::SUPPORTED_CODINGS[$coding])) {
                return ['headers' => $headers, 'body' => $body];
            }

            $hasRealCoding = true;
        }

        if (!$hasRealCoding) {
            return ['headers' => $headers, 'body' => $body];
        }

        $decoded = $body;

        for ($index = count($codings) - 1; $index >= 0; $index--) {
            $coding = $codings[$index];

            if ($coding === 'identity') {
                continue;
            }

            $result = self::decodeCoding($coding, $decoded);

            if ($result === null) {
                throw new ProtocolException('Failed to decompress response body');
            }

            $decoded = $result;
        }

        if (strlen($decoded) > $options->maxResponseBytes) {
            throw new ProtocolException('Response body size limit exceeded');
        }

        $lengthKey = null;

        foreach ($headers as $key => $_) {
            if ($key === 'content-encoding') {
                unset($headers[$key]);

                continue;
            }

            if ($key === 'content-length') {
                $lengthKey = $key;

                continue;
            }

            if (strlen($key) < 14 || ($key[0] !== 'c' && $key[0] !== 'C')) {
                continue;
            }

            if (strcasecmp($key, 'content-encoding') === 0) {
                unset($headers[$key]);
            } elseif ($lengthKey === null && strcasecmp($key, 'content-length') === 0) {
                $lengthKey = $key;
            }
        }

        $headers[$lengthKey ?? 'Content-Length'] = [(string) strlen($decoded)];

        return ['headers' => $headers, 'body' => $decoded];
    }

    /**
     * @param array<string, list<string>> $headers
     * @return list<string>|null
     */
    private static function parseCodings(array $headers): ?array
    {
        $values = null;

        foreach ($headers as $name => $headerValues) {
            if (
                $name !== 'content-encoding'
                && (
                    strlen($name) !== 16
                    || ($name[0] !== 'c' && $name[0] !== 'C')
                    || strcasecmp($name, 'content-encoding') !== 0
                )
            ) {
                continue;
            }

            if ($values === null) {
                $values = $headerValues;
            } else {
                foreach ($headerValues as $value) {
                    $values[] = $value;
                }
            }
        }

        if ($values === null || $values === []) {
            return null;
        }

        if (count($values) === 1) {
            $value = $values[0];

            if (strpbrk($value, ',') === false) {
                $coding = self::normalizeCoding($value);

                return $coding === null ? null : [$coding];
            }
        }

        $codings = [];

        foreach ($values as $value) {
            foreach (explode(',', $value) as $part) {
                $coding = self::normalizeCoding($part);

                if ($coding === null) {
                    return null;
                }

                $codings[] = $coding;
            }
        }

        return $codings;
    }

    private static function normalizeCoding(string $value): ?string
    {
        $trimmed = trim($value, " \t");

        if ($trimmed === '') {
            return null;
        }

        return strpbrk($trimmed, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ') === false
            ? $trimmed
            : strtolower($trimmed);
    }

    private static function decodeCoding(string $coding, string $body): ?string
    {
        return match ($coding) {
            'gzip', 'x-gzip' => self::decodeGzip($body),
            'deflate' => self::decodeDeflate($body),
            'br' => self::decodeBrotli($body),
            'zstd' => self::decodeZstd($body),
            default => null,
        };
    }

    private static function decodeGzip(string $body): ?string
    {
        // Corrupt compressed payload is expected input; failure is reported via false.
        $result = @gzdecode($body);

        if ($result === false && strlen($body) > 10) {
            // Corrupt compressed payload is expected input; failure is reported via false.
            $result = @gzinflate(substr($body, 10));
        }

        return $result === false ? null : $result;
    }

    private static function decodeDeflate(string $body): ?string
    {
        // Corrupt compressed payload is expected input; failure is reported via false.
        $result = @gzuncompress($body);

        if ($result === false) {
            // Corrupt compressed payload is expected input; failure is reported via false.
            $result = @gzinflate($body);
        }

        return $result === false ? null : $result;
    }

    private static function decodeBrotli(string $body): ?string
    {
        if (!function_exists('brotli_uncompress')) {
            return null;
        }

        // Corrupt compressed payload is expected input; failure is reported via false.
        $result = @brotli_uncompress($body);

        return is_string($result) ? $result : null;
    }

    private static function decodeZstd(string $body): ?string
    {
        if (!function_exists('zstd_uncompress')) {
            return null;
        }

        // Corrupt compressed payload is expected input; failure is reported via false.
        $result = @zstd_uncompress($body);

        return is_string($result) ? $result : null;
    }
}
