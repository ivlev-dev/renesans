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

    private const int INPUT_CHUNK_SIZE = 8192;

    private const int SMALL_LIMIT_INPUT_CHUNK_SIZE = 1024;

    private const array HOP_BY_HOP_HEADERS = [
        'connection' => true,
        'keep-alive' => true,
        'proxy-connection' => true,
        'transfer-encoding' => true,
        'upgrade' => true,
        'te' => true,
        'trailer' => true,
    ];

    /**
     * @param array<string, list<string>> $headers
     */
    /**
     * @param array<string, list<string>> $headers
     * @return list<string>|null
     */
    public static function codingsForResponse(
        array $headers,
        HttpClientOptions $options,
        ?string $method = null,
        ?int $status = null,
    ): ?array {
        if (!$options->decompress) {
            return null;
        }

        if ($method !== null && strtoupper($method) === 'HEAD') {
            return null;
        }

        if (
            $status !== null
            && ($status === 204 || $status === 304 || ($status >= 100 && $status < 200))
        ) {
            return null;
        }

        $codings = self::parseCodings($headers);

        if ($codings === null || !self::hasSupportedRealCoding($codings)) {
            return null;
        }

        return $codings;
    }

    /**
     * @param array<string, list<string>> $headers
     */
    public static function shouldDecode(
        array $headers,
        HttpClientOptions $options,
        ?string $method = null,
        ?int $status = null,
    ): bool {
        return self::codingsForResponse($headers, $options, $method, $status) !== null;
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

        if ($codings === null || !self::hasSupportedRealCoding($codings)) {
            return ['headers' => $headers, 'body' => $body];
        }

        return self::decodeWithCodings($headers, $body, $options, $codings);
    }

    /**
     * @param array<string, list<string>> $headers
     * @param list<string> $codings
     * @return array{headers: array<string, list<string>>, body: string}
     */
    public static function decodeWithCodings(
        array $headers,
        string $body,
        HttpClientOptions $options,
        array $codings,
    ): array {
        if (!$options->decompress || $body === '' || $codings === []) {
            return ['headers' => $headers, 'body' => $body];
        }

        $limit = $options->maxResponseBytes;
        $decoded = $body;

        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            for ($index = \count($codings) - 1; $index >= 0; $index--) {
                $coding = $codings[$index];

                if ($coding === 'identity') {
                    continue;
                }

                $result = self::decodeCoding($coding, $decoded, $limit);

                if ($result === null) {
                    throw new ProtocolException('Failed to decompress response body');
                }

                $decoded = $result;
            }
        } finally {
            \restore_error_handler();
        }

        return [
            'headers' => self::finalizeHeaders($headers, \strlen($decoded)),
            'body' => $decoded,
        ];
    }

    /**
     * @param list<string> $codings
     */
    private static function hasSupportedRealCoding(array $codings): bool
    {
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
     * @return array<string, list<string>>
     */
    private static function finalizeHeaders(array $headers, int $decodedLength): array
    {
        $connectionTokens = [];
        $lengthKey = null;
        $lowerNames = [];

        foreach ($headers as $name => $values) {
            $lower = strtolower($name);
            $lowerNames[$name] = $lower;

            if ($lower === 'content-length' && $lengthKey === null) {
                $lengthKey = $name;
            }

            if ($lower === 'connection') {
                foreach ($values as $value) {
                    foreach (explode(',', $value) as $token) {
                        $token = strtolower(trim($token, " \t"));

                        if ($token !== '') {
                            $connectionTokens[$token] = true;
                        }
                    }
                }
            }
        }

        $result = [];

        foreach ($headers as $name => $values) {
            $lower = $lowerNames[$name];

            if (
                $lower === 'content-length'
                || $lower === 'content-encoding'
                || isset(self::HOP_BY_HOP_HEADERS[$lower])
                || isset($connectionTokens[$lower])
            ) {
                continue;
            }

            $result[$name] = $values;
        }

        $result[$lengthKey ?? 'Content-Length'] = [(string) $decodedLength];

        return $result;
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

    private static function decodeCoding(string $coding, string $body, int $limit): ?string
    {
        return match ($coding) {
            'gzip', 'x-gzip' => self::inflateLimited($body, ZLIB_ENCODING_GZIP, $limit),
            'deflate' => self::decodeDeflate($body, $limit),
            'br' => self::decodeBrotli($body, $limit),
            'zstd' => self::decodeZstd($body, $limit),
            default => null,
        };
    }

    private static function inputChunkSize(int $limit): int
    {
        return $limit < 1_048_576 ? self::SMALL_LIMIT_INPUT_CHUNK_SIZE : self::INPUT_CHUNK_SIZE;
    }

    private static function inflateLimited(string $body, int $encoding, int $limit): ?string
    {
        $context = inflate_init($encoding);

        if (!$context instanceof \InflateContext) {
            return null;
        }

        $output = '';
        $offset = 0;
        $length = strlen($body);
        $chunkSize = self::inputChunkSize($limit);

        while ($offset < $length) {
            $chunk = $offset === 0 && $length <= $chunkSize ? $body : substr($body, $offset, $chunkSize);
            $offset += strlen($chunk);
            $isLast = $offset >= $length;
            $part = inflate_add($context, $chunk, $isLast ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);

            if (!\is_string($part)) {
                return null;
            }

            if (!self::appendLimited($output, $part, $limit)) {
                throw new ProtocolException('Response body size limit exceeded');
            }

            $status = inflate_get_status($context);

            if ($status === ZLIB_STREAM_END) {
                if ($isLast) {
                    return $output;
                }

                return null;
            }
        }

        return inflate_get_status($context) === ZLIB_STREAM_END ? $output : null;
    }

    private static function decodeDeflate(string $body, int $limit): ?string
    {
        $result = self::inflateLimited($body, ZLIB_ENCODING_DEFLATE, $limit);

        if ($result !== null) {
            return $result;
        }

        return self::inflateLimited($body, ZLIB_ENCODING_RAW, $limit);
    }

    private static function decodeBrotli(string $body, int $limit): ?string
    {
        if (function_exists('brotli_uncompress_init') && function_exists('brotli_uncompress_add')) {
            $context = brotli_uncompress_init();

            if ($context === false) {
                return null;
            }

            $output = '';
            $offset = 0;
            $length = strlen($body);
            $chunkSize = self::inputChunkSize($limit);

            while ($offset < $length) {
                $chunk = $offset === 0 && $length <= $chunkSize ? $body : substr($body, $offset, $chunkSize);
                $offset += strlen($chunk);
                $isLast = $offset >= $length;
                $part = brotli_uncompress_add(
                    $context,
                    $chunk,
                    $isLast ? BROTLI_FINISH : BROTLI_PROCESS,
                );

                if (!is_string($part)) {
                    return null;
                }

                if (!self::appendLimited($output, $part, $limit)) {
                    throw new ProtocolException('Response body size limit exceeded');
                }
            }

            return $output;
        }

        if (!function_exists('brotli_uncompress')) {
            return null;
        }

        $result = brotli_uncompress($body);

        if (!is_string($result)) {
            return null;
        }

        if (strlen($result) > $limit) {
            throw new ProtocolException('Response body size limit exceeded');
        }

        return $result;
    }

    private static function decodeZstd(string $body, int $limit): ?string
    {
        if (function_exists('zstd_uncompress_init') && function_exists('zstd_uncompress_add')) {
            if (!self::isCompleteZstdFrameSequence($body)) {
                return null;
            }

            $context = zstd_uncompress_init();

            if ($context === false) {
                return null;
            }

            $output = '';
            $offset = 0;
            $length = strlen($body);
            $chunkSize = self::inputChunkSize($limit);

            while ($offset < $length) {
                $chunk = $offset === 0 && $length <= $chunkSize ? $body : substr($body, $offset, $chunkSize);
                $offset += strlen($chunk);
                $part = zstd_uncompress_add($context, $chunk);

                if (!is_string($part)) {
                    return null;
                }

                if (!self::appendLimited($output, $part, $limit)) {
                    throw new ProtocolException('Response body size limit exceeded');
                }
            }

            return $output;
        }

        if (!function_exists('zstd_uncompress')) {
            return null;
        }

        $result = zstd_uncompress($body);

        if (!is_string($result)) {
            return null;
        }

        if (strlen($result) > $limit) {
            throw new ProtocolException('Response body size limit exceeded');
        }

        return $result;
    }

    private static function appendLimited(string &$output, string $part, int $limit): bool
    {
        if ($part === '') {
            return true;
        }

        if (strlen($part) > $limit - strlen($output)) {
            return false;
        }

        $output .= $part;

        return true;
    }

    private static function isCompleteZstdFrameSequence(string $body): bool
    {
        $length = strlen($body);
        $offset = 0;

        if ($length < 4) {
            return false;
        }

        while ($offset < $length) {
            if ($offset + 4 > $length) {
                return false;
            }

            $unpackedMagic = unpack('V', substr($body, $offset, 4));

            if ($unpackedMagic === false) {
                return false;
            }

            $magic = $unpackedMagic[1];
            $offset += 4;

            if ($magic >= 0x184D2A50 && $magic <= 0x184D2A5F) {
                if ($offset + 4 > $length) {
                    return false;
                }

                $unpackedSkip = unpack('V', substr($body, $offset, 4));

                if ($unpackedSkip === false) {
                    return false;
                }

                $skip = $unpackedSkip[1];
                $offset += 4;

                if ($offset + $skip > $length) {
                    return false;
                }

                $offset += $skip;

                continue;
            }

            if ($magic !== 0xFD2FB528) {
                return false;
            }

            if ($offset >= $length) {
                return false;
            }

            $descriptor = ord($body[$offset++]);
            $fcsFlag = $descriptor >> 6;
            $singleSegment = ($descriptor & 0x20) !== 0;
            $checksum = ($descriptor & 0x04) !== 0;
            $dictFlag = $descriptor & 0x03;

            if (($descriptor & 0x08) !== 0) {
                return false;
            }

            if (!$singleSegment) {
                if ($offset + 1 > $length) {
                    return false;
                }

                $offset++;
            }

            $dictSize = match ($dictFlag) {
                0 => 0,
                1 => 1,
                2 => 2,
                default => 4,
            };

            $fcsSize = match ($fcsFlag) {
                0 => $singleSegment ? 1 : 0,
                1 => 2,
                2 => 4,
                default => 8,
            };

            $offset += $dictSize + $fcsSize;

            if ($offset > $length) {
                return false;
            }

            while (true) {
                if ($offset + 3 > $length) {
                    return false;
                }

                $header = ord($body[$offset])
                    | (ord($body[$offset + 1]) << 8)
                    | (ord($body[$offset + 2]) << 16);
                $offset += 3;
                $lastBlock = ($header & 1) !== 0;
                $blockType = ($header >> 1) & 0x03;
                $blockSize = $header >> 3;

                if ($blockType === 3) {
                    return false;
                }

                if ($blockType === 1) {
                    $offset += 1;
                } elseif ($blockType === 2 && $blockSize === 0) {
                    return false;
                } else {
                    $offset += $blockSize;
                }

                if ($offset > $length) {
                    return false;
                }

                if ($lastBlock) {
                    break;
                }
            }

            if ($checksum) {
                if ($offset + 4 > $length) {
                    return false;
                }

                $offset += 4;
            }
        }

        return true;
    }
}
