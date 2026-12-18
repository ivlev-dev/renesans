<?php

declare(strict_types=1);

namespace Renesans\WebAuthn;

use InvalidArgumentException;

final readonly class WebAuthnUser
{
    public function __construct(
        public string $userId,
        public string $userName,
        public string $displayName,
    ) {
        if ($this->userId === '') {
            throw new InvalidArgumentException('WebAuthn user ID must not be empty.');
        }

        if ($this->userName === '') {
            throw new InvalidArgumentException('WebAuthn user name must not be empty.');
        }

        if ($this->displayName === '') {
            throw new InvalidArgumentException('WebAuthn display name must not be empty.');
        }
    }
}
