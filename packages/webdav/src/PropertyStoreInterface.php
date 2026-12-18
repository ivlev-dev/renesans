<?php

declare(strict_types=1);

namespace Renesans\WebDav;

interface PropertyStoreInterface
{
    /**
     * @return list<DavProperty>
     */
    public function get(string $path): array;

    /**
     * @param list<DavProperty> $properties
     */
    public function set(string $path, array $properties): void;

    public function remove(string $path): void;
}
