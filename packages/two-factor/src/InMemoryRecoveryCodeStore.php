<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;

final class InMemoryRecoveryCodeStore implements RecoveryCodeStoreInterface
{
    /**
     * @var array<string, list<string>>
     */
    private array $codes = [];

    public function __construct(
        private readonly RecoveryCodeManager $manager,
    ) {
    }

    public function store(string $userId, array $hashedCodes): void
    {
        self::assertUserId($userId);
        $normalized = self::normalizeHashes($hashedCodes);

        if ($normalized === []) {
            unset($this->codes[$userId]);

            return;
        }

        $this->codes[$userId] = $normalized;
    }

    public function get(string $userId): array
    {
        self::assertUserId($userId);

        return $this->codes[$userId] ?? [];
    }

    public function consume(string $userId, string $code): bool
    {
        self::assertUserId($userId);
        $hashes = $this->codes[$userId] ?? [];

        if ($hashes === []) {
            return false;
        }

        $remaining = $this->manager->verifyAndConsume($code, $hashes);

        if ($remaining === null) {
            return false;
        }

        if ($remaining === []) {
            unset($this->codes[$userId]);
        } else {
            $this->codes[$userId] = $remaining;
        }

        return true;
    }

    public function count(string $userId): int
    {
        self::assertUserId($userId);

        return count($this->codes[$userId] ?? []);
    }

    public function regenerate(string $userId, ?int $count = null): RecoveryCodesResult
    {
        self::assertUserId($userId);
        $result = $this->manager->generate($count);
        $this->store($userId, $result->hashedCodes);

        return $result;
    }

    public function clear(string $userId): void
    {
        self::assertUserId($userId);
        unset($this->codes[$userId]);
    }

    public function has(string $userId): bool
    {
        self::assertUserId($userId);

        return isset($this->codes[$userId]) && $this->codes[$userId] !== [];
    }

    /**
     * @param array<array-key, mixed> $hashedCodes
     * @return list<string>
     */
    private static function normalizeHashes(array $hashedCodes): array
    {
        if (!array_is_list($hashedCodes)) {
            throw new InvalidArgumentException('Hashed recovery codes must be a list.');
        }

        $normalized = [];

        foreach ($hashedCodes as $hash) {
            if (!is_string($hash) || $hash === '') {
                throw new InvalidArgumentException('Hashed recovery codes must be non-empty strings.');
            }

            $normalized[] = $hash;
        }

        return $normalized;
    }

    private static function assertUserId(string $userId): void
    {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new InvalidArgumentException('User ID must be a non-empty string without null bytes.');
        }
    }
}
