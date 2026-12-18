<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;

final readonly class TwoFactorChallenge
{
    public function __construct(
        public string $userId,
        public bool $remember,
        public int $expiresAt,
        public int $attempts = 0,
    ) {
        if (trim($this->userId) === '' || str_contains($this->userId, "\0")) {
            throw new InvalidArgumentException('Challenge user ID must be a non-empty string without null bytes.');
        }

        if ($this->expiresAt < 0) {
            throw new InvalidArgumentException('Challenge expiration must not be negative.');
        }

        if ($this->attempts < 0) {
            throw new InvalidArgumentException('Challenge attempts must not be negative.');
        }
    }

    public function isExpired(int $now): bool
    {
        return $now >= $this->expiresAt;
    }

    public function isExhausted(int $maxAttempts): bool
    {
        return $this->attempts >= $maxAttempts;
    }

    public function withAttempt(): self
    {
        return new self($this->userId, $this->remember, $this->expiresAt, $this->attempts + 1);
    }

    /**
     * @return array{userId: string, remember: bool, expiresAt: int, attempts: int}
     */
    public function toArray(): array
    {
        return [
            'userId' => $this->userId,
            'remember' => $this->remember,
            'expiresAt' => $this->expiresAt,
            'attempts' => $this->attempts,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $userId = $data['userId'] ?? null;
        $remember = $data['remember'] ?? null;
        $expiresAt = $data['expiresAt'] ?? null;
        $attempts = $data['attempts'] ?? null;

        if (!is_string($userId) || !is_bool($remember) || !is_int($expiresAt) || !is_int($attempts)) {
            return null;
        }

        try {
            return new self($userId, $remember, $expiresAt, $attempts);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
