<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use InvalidArgumentException;
use Renesans\Jwt\Key\KeySet;

final class InMemoryJwksCache implements JwksCacheInterface, JwksRefreshThrottleInterface
{
    /**
     * @var array<string, array{keys: KeySet, expiresAt: int}>
     */
    private array $entries = [];

    /**
     * @var array<string, int>
     */
    private array $refreshCooldowns = [];

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly ?Closure $clock = null,
        private readonly int $ttlSeconds = 3600,
    ) {
        if ($this->ttlSeconds < 1) {
            throw new InvalidArgumentException('JWKS cache TTL must be positive');
        }
    }

    public function get(string $jwksUri, ?int $now = null): ?KeySet
    {
        $entry = $this->entries[$jwksUri] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expiresAt'] <= ($now ?? $this->now())) {
            unset($this->entries[$jwksUri]);

            return null;
        }

        return $entry['keys'];
    }

    public function set(string $jwksUri, KeySet $keys, ?int $expiresAt = null): void
    {
        $this->entries[$jwksUri] = [
            'keys' => $keys,
            'expiresAt' => $expiresAt ?? $this->now() + $this->ttlSeconds,
        ];
    }

    public function delete(string $jwksUri): void
    {
        unset($this->entries[$jwksUri], $this->refreshCooldowns[$jwksUri]);
    }

    public function clear(): void
    {
        $this->entries = [];
        $this->refreshCooldowns = [];
    }

    public function reserveRefresh(string $jwksUri, int $now, int $cooldownSeconds): bool
    {
        if ($cooldownSeconds <= 0) {
            return true;
        }

        $blockedUntil = $this->refreshCooldowns[$jwksUri] ?? null;

        if ($blockedUntil !== null && $blockedUntil > $now) {
            return false;
        }

        $this->refreshCooldowns[$jwksUri] = $now + $cooldownSeconds;

        return true;
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
