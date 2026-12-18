<?php

declare(strict_types=1);

namespace Renesans\Http\Compression;

enum CompressionAlgorithm: string
{
    case Gzip = 'gzip';
    case Deflate = 'deflate';
    case Zstd = 'zstd';
    case Brotli = 'br';

    public static function fromToken(string $token): ?self
    {
        $normalized = \strtolower(\trim($token));

        if ($normalized === 'x-gzip') {
            return self::Gzip;
        }

        return self::tryFrom($normalized);
    }

    public static function isSupportedToken(string $token): bool
    {
        return self::fromToken($token) !== null;
    }

    public function token(): string
    {
        return $this->value;
    }
}
