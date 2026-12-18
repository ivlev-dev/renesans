<?php

declare(strict_types=1);

namespace Renesans\Auth;

final readonly class IssuedApiToken
{
    public function __construct(
        public ApiToken $token,
        public string $plainToken,
    ) {
    }

    public function token(): ApiToken
    {
        return $this->token;
    }

    public function plainToken(): string
    {
        return $this->plainToken;
    }

    public function id(): string
    {
        return $this->token->id;
    }

    public function userId(): string
    {
        return $this->token->userId;
    }

    public function fingerprint(): string
    {
        return $this->token->fingerprint;
    }
}
