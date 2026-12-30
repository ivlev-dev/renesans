<?php

declare(strict_types=1);

namespace Renesans\WebDav;

interface AtomicPropertyStoreInterface extends PropertyStoreInterface
{
    /**
     * @param callable(list<DavProperty>): list<DavProperty> $mutator
     */
    public function update(string $path, callable $mutator): void;
}
