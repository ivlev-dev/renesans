<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Support;

use Renesans\WebDav\DavProperty;
use Renesans\WebDav\InMemoryPropertyStore;
use Renesans\WebDav\PropertyStoreInterface;

final class CountingPropertyStore implements PropertyStoreInterface
{
    public int $getCalls = 0;

    /**
     * @var array<string, int>
     */
    public array $getCallsByPath = [];

    private readonly InMemoryPropertyStore $inner;

    public function __construct(?InMemoryPropertyStore $inner = null)
    {
        $this->inner = $inner ?? new InMemoryPropertyStore();
    }

    public function reset(): void
    {
        $this->getCalls = 0;
        $this->getCallsByPath = [];
    }

    public function get(string $path): array
    {
        $this->getCalls++;
        $this->getCallsByPath[$path] = ($this->getCallsByPath[$path] ?? 0) + 1;

        return $this->inner->get($path);
    }

    public function set(string $path, array $properties): void
    {
        $this->inner->set($path, $properties);
    }

    public function remove(string $path): void
    {
        $this->inner->remove($path);
    }

    /**
     * @param list<DavProperty> $properties
     */
    public function seed(string $path, array $properties): void
    {
        $this->inner->set($path, $properties);
    }
}
