<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

interface RecoveryCodeStoreInterface
{
    /**
     * @param list<string> $hashedCodes
     */
    public function store(string $userId, array $hashedCodes): void;

    /**
     * @return list<string>
     */
    public function get(string $userId): array;

    public function consume(string $userId, string $code): bool;

    public function count(string $userId): int;

    public function regenerate(string $userId, ?int $count = null): RecoveryCodesResult;

    public function clear(string $userId): void;
}
