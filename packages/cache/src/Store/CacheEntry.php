<?php

declare(strict_types=1);

namespace Renesans\Cache\Store;

final readonly class CacheEntry
{
    public function __construct(
        public mixed $value,
        public ?float $expiresAt = null,
    ) {
    }
}
