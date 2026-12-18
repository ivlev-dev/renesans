<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

interface RateLimitStoreInterface
{
    public function attempt(RateLimitRule $rule, string $key, ?int $now = null): RateLimitResult;

    public function peek(RateLimitRule $rule, string $key, ?int $now = null): RateLimitResult;

    public function clear(string $key): void;
}
