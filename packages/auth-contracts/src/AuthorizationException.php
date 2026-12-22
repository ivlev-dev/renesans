<?php

declare(strict_types=1);

namespace Renesans\Auth\Contracts;

final class AuthorizationException extends AuthException
{
    public function __construct(
        private readonly ?string $ability = null,
        private readonly ?UserInterface $user = null,
        string $message = '',
    ) {
        parent::__construct(
            $message !== '' ? $message : ($ability !== null ? sprintf('This action is unauthorized: %s', $ability) : 'This action is unauthorized.'),
            403,
        );
    }

    public function getAbility(): ?string
    {
        return $this->ability;
    }

    public function getUser(): ?UserInterface
    {
        return $this->user;
    }
}
