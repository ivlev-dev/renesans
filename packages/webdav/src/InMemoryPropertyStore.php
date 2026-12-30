<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final class InMemoryPropertyStore implements AtomicPropertyStoreInterface
{
    /** @var array<string, array<string, DavProperty>> */
    private array $properties = [];

    public function get(string $path): array
    {
        return \array_values($this->properties[$path] ?? []);
    }

    public function set(string $path, array $properties): void
    {
        if ($properties === []) {
            unset($this->properties[$path]);

            return;
        }

        $normalized = [];

        foreach ($properties as $property) {
            $normalized[$property->name->key()] = $property;
        }

        $this->properties[$path] = $normalized;
    }

    public function remove(string $path): void
    {
        unset($this->properties[$path]);
    }

    public function update(string $path, callable $mutator): void
    {
        $this->set($path, $mutator($this->get($path)));
    }
}
