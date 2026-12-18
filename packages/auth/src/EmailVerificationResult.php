<?php

declare(strict_types=1);

namespace Renesans\Auth;

final readonly class EmailVerificationResult
{
    public function __construct(
        public string $plainToken,
        public EmailVerificationToken $token,
    ) {
    }

    public function token(): EmailVerificationToken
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
