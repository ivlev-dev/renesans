<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Closure;

/**
 * In-memory TTL cache useful for tests and short-lived validators.
 */
final class ArrayRevocationCache implements RevocationCache
{
    /** @var array<string, array{value: string, expiresAt: int}> */
    private array $entries = [];

    private ?Closure $clock;

    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock;
    }

    public function get(string $key): ?string
    {
        $entry = $this->entries[$key] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($this->now() >= $entry['expiresAt']) {
            unset($this->entries[$key]);

            return null;
        }

        return $entry['value'];
    }

    public function put(string $key, string $value, int $ttl): void
    {
        if ($ttl <= 0) {
            unset($this->entries[$key]);

            return;
        }

        $this->entries[$key] = [
            'value' => $value,
            'expiresAt' => $this->now() + $ttl,
        ];
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int) ($this->clock)();
        }

        return \time();
    }
}
