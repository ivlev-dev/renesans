<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final class InMemoryLockStore implements AtomicLockStoreInterface
{
    /** @var array<string, Lock> */
    private array $locks = [];

    public function get(string $token): ?Lock
    {
        return $this->locks[$token] ?? null;
    }

    public function save(Lock $lock): void
    {
        $this->locks[$lock->token] = $lock;
    }

    public function delete(string $token): void
    {
        unset($this->locks[$token]);
    }

    public function isEmpty(): bool
    {
        return $this->locks === [];
    }

    public function all(): array
    {
        return $this->locks === [] ? [] : \array_values($this->locks);
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function transaction(callable $operation): mixed
    {
        return $operation();
    }
}
