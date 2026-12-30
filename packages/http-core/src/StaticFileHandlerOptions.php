<?php

declare(strict_types=1);

namespace Renesans\Http;

use InvalidArgumentException;
use Renesans\Http\Compression\CompressionAlgorithm;

final class StaticFileHandlerOptions
{
    public const array DEFAULT_PRECOMPRESSED_ENCODINGS = ['br', 'zstd', 'gzip'];

    /**
     * @var list<string>
     */
    public readonly array $extraCacheControl;

    /**
     * @var list<string>
     */
    public readonly array $precompressedEncodings;

    private readonly string $cacheControlHeader;

    /**
     * @param array<array-key, mixed> $extraCacheControl
     * @param array<array-key, mixed> $precompressedEncodings
     */
    public function __construct(
        public readonly int $maxAge = 3600,
        public readonly bool $public = true,
        public readonly bool $private = false,
        public readonly bool $immutable = false,
        public readonly bool $noCache = false,
        public readonly bool $noStore = false,
        public readonly ?int $staleWhileRevalidate = null,
        array $extraCacheControl = [],
        public readonly bool $etag = true,
        public readonly bool $lastModified = true,
        public readonly bool $conditionalRequests = true,
        public readonly bool $varyAcceptEncoding = true,
        public readonly bool $servePrecompressed = true,
        array $precompressedEncodings = self::DEFAULT_PRECOMPRESSED_ENCODINGS,
        public readonly string $errorCacheControl = 'no-store',
        public readonly bool $nosniff = true,
    ) {
        if ($this->maxAge < 0) {
            throw new InvalidArgumentException('Static file max-age must not be negative');
        }

        if ($staleWhileRevalidate !== null && $staleWhileRevalidate < 0) {
            throw new InvalidArgumentException('Stale-while-revalidate must not be negative');
        }

        $directives = [];

        foreach ($extraCacheControl as $directive) {
            if (!\is_string($directive)) {
                throw new InvalidArgumentException('Cache-Control directive must be a string');
            }

            $trimmed = \trim($directive);

            if ($trimmed === '' || \str_contains($trimmed, "\r") || \str_contains($trimmed, "\n")) {
                throw new InvalidArgumentException('Invalid Cache-Control directive');
            }

            $directives[] = $trimmed;
        }

        $this->extraCacheControl = $directives;

        if (\str_contains($errorCacheControl, "\r") || \str_contains($errorCacheControl, "\n")) {
            throw new InvalidArgumentException('Invalid error Cache-Control header value');
        }

        if ($precompressedEncodings === []) {
            throw new InvalidArgumentException('At least one precompressed encoding must be configured');
        }

        $normalizedEncodings = [];
        $seen = [];

        foreach ($precompressedEncodings as $encoding) {
            if (!\is_string($encoding)) {
                throw new InvalidArgumentException('Precompressed encoding must be a string');
            }

            $algorithm = CompressionAlgorithm::fromToken($encoding);

            if ($algorithm === null || $algorithm === CompressionAlgorithm::Deflate) {
                throw new InvalidArgumentException('Unsupported precompressed encoding: ' . $encoding);
            }

            $token = $algorithm->token();

            if (isset($seen[$token])) {
                throw new InvalidArgumentException('Duplicate precompressed encoding: ' . $token);
            }

            $seen[$token] = true;
            $normalizedEncodings[] = $token;
        }

        $this->precompressedEncodings = $normalizedEncodings;
        $this->cacheControlHeader = $this->buildCacheControlHeader();
    }

    public function cacheControlHeader(): string
    {
        return $this->cacheControlHeader;
    }

    private function buildCacheControlHeader(): string
    {
        if ($this->noStore) {
            return 'no-store';
        }

        if ($this->noCache) {
            return 'no-cache';
        }

        $directives = [];

        if ($this->private) {
            $directives[] = 'private';
        } elseif ($this->public) {
            $directives[] = 'public';
        }

        $directives[] = 'max-age=' . $this->maxAge;

        if ($this->immutable) {
            $directives[] = 'immutable';
        }

        if ($this->staleWhileRevalidate !== null) {
            $directives[] = 'stale-while-revalidate=' . $this->staleWhileRevalidate;
        }

        $seen = [];

        foreach ($this->extraCacheControl as $directive) {
            $equals = \strpos($directive, '=');
            $name = \strtolower(\trim($equals === false ? $directive : \substr($directive, 0, $equals)));

            if ($name === '' || isset($seen[$name])) {
                continue;
            }

            $seen[$name] = true;
            $directives[] = $directive;
        }

        return \implode(', ', $directives);
    }
}
