<?php

declare(strict_types=1);

namespace Renesans\Encryption;

final class CachedSecrets implements SecretsInterface
{
    /** @var array<string, string|null> */
    private array $cache = [];

    public function __construct(private readonly SecretsInterface $inner)
    {
    }

    public function get(string $name, ?string $default = null): ?string
    {
        if (!array_key_exists($name, $this->cache)) {
            $this->cache[$name] = $this->inner->get($name);
        }

        return $this->cache[$name] ?? $default;
    }

    public function has(string $name): bool
    {
        if (!array_key_exists($name, $this->cache)) {
            $this->cache[$name] = $this->inner->get($name);
        }

        return $this->cache[$name] !== null;
    }

    public function clear(): void
    {
        $this->cache = [];
    }
}
