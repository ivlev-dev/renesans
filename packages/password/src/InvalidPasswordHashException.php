<?php

declare(strict_types=1);

namespace Renesans\Password;

final class InvalidPasswordHashException extends PasswordException
{
    public function __construct(string $message = 'Password hash is invalid or uses an unsupported algorithm.')
    {
        parent::__construct($message);
    }
}
