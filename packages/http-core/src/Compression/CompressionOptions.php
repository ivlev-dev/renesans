<?php

declare(strict_types=1);

namespace Renesans\Http\Compression;

use InvalidArgumentException;

final class CompressionOptions
{
    public const array DEFAULT_ALGORITHMS = ['zstd', 'br', 'gzip', 'deflate'];

    public const array DEFAULT_COMPRESSIBLE_TYPES = [
        'text/*',
        'application/json',
        'application/*+json',
        'application/javascript',
        'application/x-javascript',
        'application/xml',
        'application/*+xml',
        'application/xhtml+xml',
        'application/wasm',
        'application/x-www-form-urlencoded',
        'image/svg+xml',
        'font/ttf',
        'font/otf',
    ];

    /**
     * @var list<string>
     */
    public readonly array $algorithms;

    /**
     * @var list<string>
     */
    public readonly array $compressibleTypes;

    /**
     * @var list<CompressionAlgorithm>
     */
    private readonly array $algorithmEnums;

    /**
     * @var array<string, true>
     */
    private readonly array $exactCompressibleTypes;

    /**
     * @var list<array{string, string, int}>
     */
    private readonly array $wildcardCompressibleTypes;

    /**
     * @var list<string>
     */
    private readonly array $regexCompressibleTypes;

    /**
     * @param array<array-key, mixed> $algorithms
     * @param array<array-key, mixed> $compressibleTypes
     */
    public function __construct(
        public readonly bool $enabled = true,
        array $algorithms = self::DEFAULT_ALGORITHMS,
        public readonly int $gzipLevel = 6,
        public readonly int $zstdLevel = 3,
        public readonly int $brotliLevel = 4,
        public readonly int $deflateLevel = 6,
        public readonly int $minSize = 1024,
        array $compressibleTypes = self::DEFAULT_COMPRESSIBLE_TYPES,
        public readonly bool $addVary = true,
        public readonly bool $weakEtag = true,
    ) {
        if ($this->gzipLevel < 1 || $this->gzipLevel > 9) {
            throw new InvalidArgumentException('Gzip compression level must be between 1 and 9');
        }

        if ($this->deflateLevel < 1 || $this->deflateLevel > 9) {
            throw new InvalidArgumentException('Deflate compression level must be between 1 and 9');
        }

        if ($this->zstdLevel < 1 || $this->zstdLevel > 22) {
            throw new InvalidArgumentException('Zstd compression level must be between 1 and 22');
        }

        if ($this->brotliLevel < 0 || $this->brotliLevel > 11) {
            throw new InvalidArgumentException('Brotli compression level must be between 0 and 11');
        }

        if ($this->minSize < 0) {
            throw new InvalidArgumentException('Minimum compression size must not be negative');
        }

        if ($algorithms === []) {
            throw new InvalidArgumentException('At least one compression algorithm must be configured');
        }

        $normalizedAlgorithms = [];
        $seenAlgorithms = [];
        $algorithmEnums = [];

        foreach ($algorithms as $algorithm) {
            if (!\is_string($algorithm) || \trim($algorithm) === '') {
                throw new InvalidArgumentException('Compression algorithm must be a non-empty string');
            }

            $enum = CompressionAlgorithm::fromToken($algorithm);

            if ($enum === null) {
                throw new InvalidArgumentException('Unsupported compression algorithm: ' . $algorithm);
            }

            $token = $enum->token();

            if (isset($seenAlgorithms[$token])) {
                throw new InvalidArgumentException('Duplicate compression algorithm: ' . $token);
            }

            $seenAlgorithms[$token] = true;

            if (!CompressionEncoder::isAvailable($enum)) {
                continue;
            }

            $normalizedAlgorithms[] = $token;
            $algorithmEnums[] = $enum;
        }

        if ($normalizedAlgorithms === []) {
            throw new InvalidArgumentException('No supported compression algorithms are available');
        }

        $this->algorithms = $normalizedAlgorithms;
        $this->algorithmEnums = $algorithmEnums;

        if ($compressibleTypes === []) {
            throw new InvalidArgumentException('At least one compressible MIME type pattern must be configured');
        }

        $normalizedTypes = [];
        $exactTypes = [];
        $wildcardTypes = [];
        $regexTypes = [];

        foreach ($compressibleTypes as $pattern) {
            if (!\is_string($pattern)) {
                throw new InvalidArgumentException('Compressible MIME type pattern must be a string');
            }

            $trimmed = \strtolower(\trim($pattern));

            if ($trimmed === '' || !\str_contains($trimmed, '/')) {
                throw new InvalidArgumentException('Invalid compressible MIME type pattern: ' . $pattern);
            }

            $normalizedTypes[] = $trimmed;

            $starPosition = \strpos($trimmed, '*');

            if ($starPosition === false) {
                $exactTypes[$trimmed] = true;
                continue;
            }

            if (\substr_count($trimmed, '*') === 1) {
                $prefix = \substr($trimmed, 0, $starPosition);
                $suffix = \substr($trimmed, $starPosition + 1);
                $wildcardTypes[] = [$prefix, $suffix, \strlen($prefix) + \strlen($suffix)];
                continue;
            }

            $quoted = \preg_quote($trimmed, '/');
            $regexTypes[] = '/^' . \str_replace('\\*', '.*', $quoted) . '$/D';
        }

        $this->compressibleTypes = $normalizedTypes;
        $this->exactCompressibleTypes = $exactTypes;
        $this->wildcardCompressibleTypes = $wildcardTypes;
        $this->regexCompressibleTypes = $regexTypes;
    }

    /**
     * @return list<CompressionAlgorithm>
     */
    public function algorithmList(): array
    {
        return $this->algorithmEnums;
    }

    public function levelFor(CompressionAlgorithm $algorithm): int
    {
        return match ($algorithm) {
            CompressionAlgorithm::Gzip => $this->gzipLevel,
            CompressionAlgorithm::Deflate => $this->deflateLevel,
            CompressionAlgorithm::Zstd => $this->zstdLevel,
            CompressionAlgorithm::Brotli => $this->brotliLevel,
        };
    }

    public function isCompressibleType(string $contentType): bool
    {
        $semicolon = \strpos($contentType, ';');
        $mediaType = \strtolower(\trim($semicolon === false ? $contentType : \substr($contentType, 0, $semicolon)));

        if ($mediaType === '' || $mediaType === 'text/event-stream') {
            return false;
        }

        if (isset($this->exactCompressibleTypes[$mediaType])) {
            return true;
        }

        $length = \strlen($mediaType);

        foreach ($this->wildcardCompressibleTypes as [$prefix, $suffix, $minimumLength]) {
            if (
                $length >= $minimumLength
                && \str_starts_with($mediaType, $prefix)
                && \str_ends_with($mediaType, $suffix)
            ) {
                return true;
            }
        }

        foreach ($this->regexCompressibleTypes as $regex) {
            if (\preg_match($regex, $mediaType) === 1) {
                return true;
            }
        }

        return false;
    }
}
