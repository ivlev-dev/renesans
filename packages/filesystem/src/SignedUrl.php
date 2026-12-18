<?php

declare(strict_types=1);

namespace Renesans\Filesystem;

final class SignedUrl
{
    /**
     * @param array<string, string> $extra
     */
    public function __construct(
        public readonly string $url,
        public readonly int $expiresAt,
        public readonly string $signature,
        public readonly string $method = 'GET',
        public readonly array $extra = [],
    ) {
    }
}
