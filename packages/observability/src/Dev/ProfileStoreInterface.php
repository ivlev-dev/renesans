<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev;

/**
 * Storage for finished request profiles.
 */
interface ProfileStoreInterface
{
    public function save(RequestProfile $profile): void;

    public function get(string $token): ?RequestProfile;

    public function has(string $token): bool;

    public function count(): int;

    public function clear(): void;
}
