<?php

declare(strict_types=1);

namespace Renesans\WebDav;

interface LockStoreInterface
{
    public function get(string $token): ?Lock;

    public function save(Lock $lock): void;

    public function delete(string $token): void;

    /**
     * @return list<Lock>
     */
    public function all(): array;
}
