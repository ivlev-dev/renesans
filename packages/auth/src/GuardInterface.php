<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\Contracts\UserInterface;

interface GuardInterface
{
    public function authenticate(ServerRequestInterface $request): ?UserInterface;

    public function login(ServerRequestInterface $request, UserInterface $user): void;

    public function logout(ServerRequestInterface $request): void;
}
