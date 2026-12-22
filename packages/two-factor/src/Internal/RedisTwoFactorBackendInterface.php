<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Internal;

/**
 * Storage backend used by RedisTwoFactorStore.
 *
 * The production implementation is RedisClientTwoFactorBackend; the interface exists to keep
 * atomic Redis operations isolated and to allow in-memory fakes in unit tests.
 *
 * @internal
 */
interface RedisTwoFactorBackendInterface
{
    public function hget(string $key, string $field): ?string;

    /**
     * @return list<?string>
     */
    public function hmget(string $key, string ...$fields): array;

    public function saveField(string $key, string $field, string $value, int $now): void;

    public function clearField(string $key, string $field, int $now): void;

    public function enable(string $key, int $now): bool;

    public function disable(string $key, int $now): void;

    public function delete(string $key): void;
}
