<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests\Support;

use Renesans\TwoFactor\Internal\RedisTwoFactorBackendInterface;

/**
 * In-memory fake of RedisTwoFactorBackendInterface mirroring the Lua scripts.
 */
final class InMemoryRedisTwoFactorBackend implements RedisTwoFactorBackendInterface
{
    /**
     * @var array<string, array<string, string>>
     */
    private array $hashes = [];

    public function hget(string $key, string $field): ?string
    {
        return $this->hashes[$key][$field] ?? null;
    }

    public function hmget(string $key, string ...$fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            $values[] = $this->hashes[$key][$field] ?? null;
        }

        return $values;
    }

    public function saveField(string $key, string $field, string $value, int $now): void
    {
        $this->hashes[$key][$field] = $value;
        $this->hashes[$key]['updated_at'] = (string) $now;

        if (!isset($this->hashes[$key]['created_at'])) {
            $this->hashes[$key]['created_at'] = (string) $now;
        }
    }

    public function clearField(string $key, string $field, int $now): void
    {
        unset($this->hashes[$key][$field]);
        $this->hashes[$key]['updated_at'] = (string) $now;
    }

    public function enable(string $key, int $now): bool
    {
        if (!isset($this->hashes[$key]['secret'])) {
            return false;
        }

        $this->hashes[$key]['enabled'] = '1';
        $this->hashes[$key]['enabled_at'] = (string) $now;
        $this->hashes[$key]['updated_at'] = (string) $now;

        return true;
    }

    public function disable(string $key, int $now): void
    {
        unset($this->hashes[$key]['enabled'], $this->hashes[$key]['enabled_at']);
        $this->hashes[$key]['updated_at'] = (string) $now;
    }

    public function delete(string $key): void
    {
        unset($this->hashes[$key]);
    }

    /**
     * @return array<string, string>
     */
    public function fields(string $key): array
    {
        return $this->hashes[$key] ?? [];
    }

    public function exists(string $key): bool
    {
        return array_key_exists($key, $this->hashes);
    }

    public function putField(string $key, string $field, string $value): void
    {
        $this->hashes[$key][$field] = $value;
    }
}
