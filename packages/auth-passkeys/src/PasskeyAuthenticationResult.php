<?php

declare(strict_types=1);

namespace Renesans\Auth\Passkeys;

use Renesans\Auth\UserInterface;
use Renesans\WebAuthn\AuthenticatedCredential;

final readonly class PasskeyAuthenticationResult
{
    public function __construct(
        public AuthenticatedCredential $credential,
        public UserInterface $user,
        public bool $remember = false,
    ) {
    }

    public function credential(): AuthenticatedCredential
    {
        return $this->credential;
    }

    public function user(): UserInterface
    {
        return $this->user;
    }

    public function userId(): string
    {
        return $this->user->getAuthIdentifier();
    }

    public function remember(): bool
    {
        return $this->remember;
    }
}
