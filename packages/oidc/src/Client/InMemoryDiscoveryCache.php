<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use InvalidArgumentException;
use Throwable;

final class InMemoryDiscoveryCache implements PolicyAwareDiscoveryCacheInterface
{
    /**
     * @var array<string, array{metadata: ProviderMetadata, expiresAt: int}>
     */
    private array $entries = [];

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly ?Closure $clock = null,
        private readonly int $ttlSeconds = 3600,
    ) {
        if ($this->ttlSeconds < 1) {
            throw new InvalidArgumentException('Discovery cache TTL must be positive');
        }
    }

    public function get(string $issuer, ?int $now = null): ?ProviderMetadata
    {
        $key = rtrim($issuer, '/');
        $entry = $this->entries[$key] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expiresAt'] <= ($now ?? $this->now())
            || rtrim($entry['metadata']->issuer, '/') !== $key) {
            unset($this->entries[$key]);

            return null;
        }

        return $entry['metadata'];
    }

    /**
     * @param array<array-key, mixed> $allowedEndpointHosts
     */
    public function getForPolicy(
        string $issuer,
        array $allowedEndpointHosts,
        bool $allowInsecureHttp,
        ?int $now = null,
    ): ?ProviderMetadata {
        $metadata = $this->get($issuer, $now);

        if ($metadata === null) {
            return null;
        }

        if (
            $metadata->allowInsecureHttp === $allowInsecureHttp
            && $metadata->allowedEndpointHosts === $allowedEndpointHosts
            && rtrim($metadata->issuer, '/') === rtrim($issuer, '/')
        ) {
            return $metadata;
        }

        try {
            $validated = ProviderMetadata::fromArray(
                $metadata->toArray(),
                rtrim($issuer, '/'),
                $allowedEndpointHosts,
                $allowInsecureHttp,
            );
        } catch (Throwable) {
            $this->delete($issuer);

            return null;
        }

        if (
            $validated->issuer !== $metadata->issuer
            || $validated->allowInsecureHttp !== $metadata->allowInsecureHttp
            || $validated->allowedEndpointHosts !== $metadata->allowedEndpointHosts
        ) {
            return $validated;
        }

        return $metadata;
    }

    public function set(string $issuer, ProviderMetadata $metadata, ?int $expiresAt = null): void
    {
        $this->entries[rtrim($issuer, '/')] = [
            'metadata' => $metadata,
            'expiresAt' => $expiresAt ?? $this->now() + $this->ttlSeconds,
        ];
    }

    public function delete(string $issuer): void
    {
        unset($this->entries[rtrim($issuer, '/')]);
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    public function count(?int $now = null): int
    {
        $current = $now ?? $this->now();

        foreach ($this->entries as $key => $entry) {
            if ($entry['expiresAt'] <= $current) {
                unset($this->entries[$key]);
            }
        }

        return count($this->entries);
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
