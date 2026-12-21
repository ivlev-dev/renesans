<?php

declare(strict_types=1);

namespace Renesans\Http\Cache\Internal;

use Renesans\Http\Cache\CacheEntry;

final class LruNode
{
    public ?self $prev = null;

    public ?self $next = null;

    public function __construct(
        public CacheEntry $entry,
        public readonly string $baseKey,
    ) {
    }
}
