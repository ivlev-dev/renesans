<?php

declare(strict_types=1);

namespace Renesans\Features;

final class ArrayFeatureStore implements FeatureStoreInterface
{
    /** @var array<string, FeatureFlag> */
    private array $flags = [];

    /**
     * @param array<string, FeatureFlag|array<string, mixed>|bool|int> $definitions
     */
    public function __construct(array $definitions = [])
    {
        foreach ($definitions as $name => $definition) {
            $this->flags[$name] = self::hydrate($name, $definition);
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

    /**
     * @param array<string, mixed>|bool|int|FeatureFlag $definition
     */
    private static function hydrate(string $name, array|bool|int|FeatureFlag $definition): FeatureFlag
    {
        if ($definition instanceof FeatureFlag) {
            return $definition;
        }
        if (is_bool($definition)) {
            return new FeatureFlag($name, $definition);
        }
        if (is_int($definition)) {
            return new FeatureFlag($name, true, null, $definition);
        }
        if (!isset($definition['name'])) {
            $definition['name'] = $name;
        }

        return FeatureFlag::fromArray($definition);
    }
}
