<?php

declare(strict_types=1);

namespace Renesans\Http\Compression;

use DeflateContext;
use RuntimeException;

final class CompressionEncoder
{
    private const int CACHE_MAX_BYTES = 8_388_608;

    private const int CACHE_MAX_ENTRIES = 64;

    /** @var array<string, array{raw: string, encoded: string}> */
    private static array $cache = [];

    private static int $cacheBytes = 0;

    private ?DeflateContext $deflateContext = null;

    private ?\Zstd\Compress\Context $zstdContext = null;

    private mixed $brotliContext = null;

    private bool $finished = false;

    public static function isAvailable(CompressionAlgorithm $algorithm): bool
    {
        return match ($algorithm) {
            CompressionAlgorithm::Gzip, CompressionAlgorithm::Deflate => \function_exists('deflate_init')
                && \function_exists('deflate_add')
                && \function_exists('gzencode')
                && \function_exists('gzcompress'),
            CompressionAlgorithm::Zstd => \function_exists('zstd_compress_init')
                && \function_exists('zstd_compress_add')
                && \function_exists('zstd_compress'),
            CompressionAlgorithm::Brotli => \function_exists('brotli_compress_init')
                && \function_exists('brotli_compress_add')
                && \function_exists('brotli_compress'),
        };
    }

    public function __construct(
        private readonly CompressionAlgorithm $algorithm,
        CompressionOptions $options,
    ) {
        if (!self::isAvailable($algorithm)) {
            throw new RuntimeException('Compression algorithm is not available: ' . $algorithm->token());
        }

        $level = $options->levelFor($algorithm);

        switch ($algorithm) {
            case CompressionAlgorithm::Gzip:
            case CompressionAlgorithm::Deflate:
                $encoding = $algorithm === CompressionAlgorithm::Gzip ? \ZLIB_ENCODING_GZIP : \ZLIB_ENCODING_DEFLATE;
                $context = \deflate_init($encoding, ['level' => $level]);

                if (!$context instanceof DeflateContext) {
                    throw new RuntimeException('Unable to initialize ' . $algorithm->token() . ' compressor');
                }

                $this->deflateContext = $context;
                break;
            case CompressionAlgorithm::Zstd:
                $context = \zstd_compress_init($level);

                if (!$context instanceof \Zstd\Compress\Context) {
                    throw new RuntimeException('Unable to initialize zstd compressor');
                }

                $this->zstdContext = $context;
                break;
            case CompressionAlgorithm::Brotli:
                $context = \brotli_compress_init($level, \BROTLI_GENERIC);

                if ($context === false) {
                    throw new RuntimeException('Unable to initialize brotli compressor');
                }

                $this->brotliContext = $context;
                break;
        }
    }

    public function encode(string $chunk): string
    {
        if ($this->finished) {
            throw new RuntimeException('Compression encoder is already finished');
        }

        if ($chunk === '') {
            return '';
        }

        $result = match ($this->algorithm) {
            CompressionAlgorithm::Gzip, CompressionAlgorithm::Deflate => $this->encodeDeflate($chunk, \ZLIB_SYNC_FLUSH),
            CompressionAlgorithm::Zstd => $this->encodeZstd($chunk, false),
            CompressionAlgorithm::Brotli => $this->encodeBrotli($chunk, \BROTLI_FLUSH),
        };

        if ($result === false) {
            throw new RuntimeException('Unable to compress data with ' . $this->algorithm->token());
        }

        return $result;
    }

    public function finish(): string
    {
        if ($this->finished) {
            return '';
        }

        $this->finished = true;

        $result = match ($this->algorithm) {
            CompressionAlgorithm::Gzip, CompressionAlgorithm::Deflate => $this->encodeDeflate('', \ZLIB_FINISH),
            CompressionAlgorithm::Zstd => $this->encodeZstd('', true),
            CompressionAlgorithm::Brotli => $this->encodeBrotli('', \BROTLI_FINISH),
        };

        if ($result === false) {
            throw new RuntimeException('Unable to finalize compression with ' . $this->algorithm->token());
        }

        return $result;
    }

    public static function encodeAll(CompressionAlgorithm $algorithm, CompressionOptions $options, string $data): string
    {
        if (!self::isAvailable($algorithm)) {
            throw new RuntimeException('Compression algorithm is not available: ' . $algorithm->token());
        }

        $level = $options->levelFor($algorithm);
        $dataLength = \strlen($data);
        $cacheKey = null;

        if ($dataLength > 0 && $dataLength <= 65536) {
            $cacheKey = $algorithm->value . ':' . $level . ':' . $dataLength . ':' . \hash('xxh3', $data);
            $entry = self::$cache[$cacheKey] ?? null;

            if ($entry !== null && $entry['raw'] === $data) {
                return $entry['encoded'];
            }
        }

        $result = match ($algorithm) {
            CompressionAlgorithm::Gzip => \gzencode($data, $options->gzipLevel),
            CompressionAlgorithm::Deflate => \gzcompress($data, $options->deflateLevel),
            CompressionAlgorithm::Zstd => \zstd_compress($data, $options->zstdLevel),
            CompressionAlgorithm::Brotli => \brotli_compress($data, $options->brotliLevel, \BROTLI_GENERIC),
        };

        if ($result === false) {
            throw new RuntimeException('Unable to compress data with ' . $algorithm->token());
        }

        if ($cacheKey !== null) {
            $entryBytes = $dataLength + \strlen($result);

            if ($entryBytes <= self::CACHE_MAX_BYTES) {
                if (isset(self::$cache[$cacheKey])) {
                    $existing = self::$cache[$cacheKey];
                    self::$cacheBytes -= \strlen($existing['raw']) + \strlen($existing['encoded']);
                    unset(self::$cache[$cacheKey]);
                }

                while (
                    self::$cache !== []
                    && (\count(self::$cache) >= self::CACHE_MAX_ENTRIES || self::$cacheBytes + $entryBytes > self::CACHE_MAX_BYTES)
                ) {
                    $oldestKey = \array_key_first(self::$cache);
                    $oldest = self::$cache[$oldestKey];
                    self::$cacheBytes -= \strlen($oldest['raw']) + \strlen($oldest['encoded']);
                    unset(self::$cache[$oldestKey]);
                }

                self::$cache[$cacheKey] = ['raw' => $data, 'encoded' => $result];
                self::$cacheBytes += $entryBytes;
            }
        }

        return $result;
    }

    public function close(): void
    {
        $this->finished = true;
        $this->deflateContext = null;
        $this->zstdContext = null;
        $this->brotliContext = null;
    }

    private function encodeDeflate(string $chunk, int $flushMode): string|false
    {
        if ($this->deflateContext === null) {
            throw new RuntimeException('Deflate compressor is not initialized');
        }

        return \deflate_add($this->deflateContext, $chunk, $flushMode);
    }

    private function encodeZstd(string $chunk, bool $end): string|false
    {
        if ($this->zstdContext === null) {
            throw new RuntimeException('Zstd compressor is not initialized');
        }

        return \zstd_compress_add($this->zstdContext, $chunk, $end);
    }

    private function encodeBrotli(string $chunk, int $mode): string|false
    {
        if ($this->brotliContext === null) {
            throw new RuntimeException('Brotli compressor is not initialized');
        }

        /** @var resource $context */
        $context = $this->brotliContext;

        return \brotli_compress_add($context, $chunk, $mode);
    }
}
