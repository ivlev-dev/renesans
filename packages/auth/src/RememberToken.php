<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;

final readonly class RememberToken
{
    public function __construct(
        private string $selector,
        private string $userId,
        private string $validatorHash,
        private int $expiresAt,
    ) {
        if ($selector === '') {
            throw new InvalidArgumentException('Remember token selector must not be empty.');
        }

        if ($userId === '') {
            throw new InvalidArgumentException('Remember token user identifier must not be empty.');
        }

        if ($validatorHash === '') {
            throw new InvalidArgumentException('Remember token validator hash must not be empty.');
        }

        if ($expiresAt < 0) {
            throw new InvalidArgumentException('Remember token expiration timestamp must not be negative.');
        }
    }

    public function getSelector(): string
    {
        return $this->selector;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getValidatorHash(): string
    {
        return $this->validatorHash;
    }

    public function getExpiresAt(): int
    {
        return $this->expiresAt;
    }

    public function isExpired(int $now): bool
    {
        return $this->expiresAt <= $now;
    }
}
