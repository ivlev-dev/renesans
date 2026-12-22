<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Renesans\Auth\Contracts\UserInterface;
use Renesans\Cookie\Cookie;

final readonly class RememberAuthenticationResult
{
    public function __construct(
        public ?UserInterface $user = null,
        public ?Cookie $cookie = null,
        public ?Cookie $forgetCookie = null,
        public bool $viaRemember = false,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }

    public function isAuthenticated(): bool
    {
        return $this->user !== null;
    }
}
