<?php

declare(strict_types=1);

namespace Renesans\Cache\Store;

interface LockingStoreInterface extends StoreInterface
{
    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withLock(string $key, callable $callback): mixed;
}
