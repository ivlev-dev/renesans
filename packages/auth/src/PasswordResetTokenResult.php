<?php

declare(strict_types=1);

namespace Renesans\Auth;

final readonly class PasswordResetTokenResult
{
    public function __construct(
        public string $plainToken,
        public PasswordResetToken $token,
    ) {
    }

    public function token(): PasswordResetToken
    {
        return $this->token;
    }

    public function userId(): string
    {
        return $this->token->userId;
    }

    public function expiresAt(): int
    {
        return $this->token->expiresAt;
    }
}
