<?php

declare(strict_types=1);

namespace Renesans\Auth;

final readonly class ApiTokenAuthenticationResult
{
    public function __construct(
        public UserInterface $user,
        public ApiToken $token,
    ) {
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return $this->token->permissions;
    }

    public function userId(): string
    {
        return $this->user->getAuthIdentifier();
    }
}
