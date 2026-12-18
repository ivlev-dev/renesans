<?php

declare(strict_types=1);

namespace Renesans\Cache;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Psr\Cache\CacheItemInterface;
use Renesans\Cache\Exception\InvalidArgumentException;

final class CacheItem implements CacheItemInterface
{
    private mixed $value;

    private bool $hit = false;

    private ?float $expiresAt = null;

    public function __construct(
        private readonly string $key,
        mixed $default = null,
    ) {
        $this->value = $default;
    }

    public static function hit(string $key, mixed $value, ?float $expiresAt = null): self
    {
        $item = new self($key);
        $item->hit = true;
        $item->value = $value;
        $item->expiresAt = $expiresAt;

        return $item;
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
        return $this->hit;
    }

    public function set(mixed $value): static
    {
        $this->value = $value;

        return $this;
    }

    /**
     * @param mixed $expiration
     */
    public function expiresAt(mixed $expiration): static
    {
        if ($expiration === null) {
            $this->expiresAt = null;

            return $this;
        }

        if (!$expiration instanceof DateTimeInterface) {
            throw new InvalidArgumentException('Expiration must be a DateTimeInterface instance or null');
        }

        $this->expiresAt = (float) $expiration->format('U.u');

        return $this;
    }

    /**
     * @param mixed $time
     */
    public function expiresAfter(mixed $time): static
    {
        if ($time === null) {
            $this->expiresAt = null;

            return $this;
        }

        if (is_int($time)) {
            $this->expiresAt = microtime(true) + $time;

            return $this;
        }

        if ($time instanceof DateInterval) {
            $target = (new DateTimeImmutable())->add($time);
            $this->expiresAt = (float) $target->format('U.u');

            return $this;
        }

        throw new InvalidArgumentException('Expiration time must be an integer, DateInterval or null');
    }

    public function getExpiresAt(): ?float
    {
        return $this->expiresAt;
    }

    public function getRawValue(): mixed
    {
        return $this->value;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= microtime(true);
    }
}
