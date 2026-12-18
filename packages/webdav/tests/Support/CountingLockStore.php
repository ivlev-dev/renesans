<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Support;

use Renesans\WebDav\InMemoryLockStore;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockStoreInterface;

final class CountingLockStore implements LockStoreInterface
{
    public int $allCalls = 0;

    private readonly InMemoryLockStore $inner;

    public function __construct(?InMemoryLockStore $inner = null)
    {
        $this->inner = $inner ?? new InMemoryLockStore();
    }

    public function reset(): void
    {
        $this->allCalls = 0;
    }

    public function get(string $token): ?Lock
    {
        return $this->inner->get($token);
    }

    public function save(Lock $lock): void
    {
        $this->inner->save($lock);
    }

    public function delete(string $token): void
    {
        $this->inner->delete($token);
    }

    public function all(): array
    {
        $this->allCalls++;

        return $this->inner->all();
    }
}
