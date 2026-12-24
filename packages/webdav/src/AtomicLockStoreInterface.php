<?php

declare(strict_types=1);

namespace Renesans\WebDav;

interface AtomicLockStoreInterface extends LockStoreInterface
{
    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function transaction(callable $operation): mixed;
}
