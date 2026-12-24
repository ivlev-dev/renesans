<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final class AtomicLockStoreAdapter implements AtomicLockStoreInterface
{
    /**
     * @var \Closure(callable(): mixed): mixed
     */
    private readonly \Closure $runner;

    /**
     * @param callable(callable(): mixed): mixed $transactionRunner
     */
    public function __construct(
        private readonly LockStoreInterface $store,
        callable $transactionRunner,
    ) {
        $this->runner = \Closure::fromCallable($transactionRunner);
    }

    public function get(string $token): ?Lock
    {
        return $this->store->get($token);
    }

    public function save(Lock $lock): void
    {
        $this->store->save($lock);
    }

    public function delete(string $token): void
    {
        $this->store->delete($token);
    }

    /**
     * @return list<Lock>
     */
    public function all(): array
    {
        return $this->store->all();
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function transaction(callable $operation): mixed
    {
        return ($this->runner)($operation);
    }
}
