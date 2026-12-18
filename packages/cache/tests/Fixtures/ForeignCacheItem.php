<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests\Fixtures;

use DateInterval;
use DateTimeInterface;
use Psr\Cache\CacheItemInterface;

final class ForeignCacheItem implements CacheItemInterface
{
    public function __construct(
        private readonly string $key = 'foreign',
        private mixed $value = null,
    ) {
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function get(): mixed
    {
        return $this->value;
    }

    public function isHit(): bool
    {
        return false;
    }

    public function set(mixed $value): static
    {
        $this->value = $value;

        return $this;
    }

    public function expiresAt(?DateTimeInterface $expiration): static
    {
        return $this;
    }

    public function expiresAfter(DateInterval|int|null $time): static
    {
        return $this;
    }
}
