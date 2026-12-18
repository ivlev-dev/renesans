<?php

declare(strict_types=1);

namespace Renesans\Features;

interface FeatureStoreInterface
{
    public function get(string $name): ?FeatureFlag;

    /**
     * @return array<string, FeatureFlag>
     */
    public function all(): array;

    public function set(FeatureFlag $flag): void;

    public function delete(string $name): void;
}
