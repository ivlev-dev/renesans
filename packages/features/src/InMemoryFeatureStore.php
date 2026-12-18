<?php

declare(strict_types=1);

namespace Renesans\Features;

final class InMemoryFeatureStore implements FeatureStoreInterface
{
    /** @var array<string, FeatureFlag> */
    private array $flags = [];

    /**
     * @param array<string, FeatureFlag> $flags
     */
    public function __construct(array $flags = [])
    {
        foreach ($flags as $flag) {
            $this->flags[$flag->name] = $flag;
        }
    }

    public function get(string $name): ?FeatureFlag
    {
        return $this->flags[$name] ?? null;
    }

    public function all(): array
    {
        return $this->flags;
    }

    public function set(FeatureFlag $flag): void
    {
        $this->flags[$flag->name] = $flag;
    }

    public function delete(string $name): void
    {
        unset($this->flags[$name]);
    }
}
