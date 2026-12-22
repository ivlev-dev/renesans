<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Renesans\Auth\Contracts\UserInterface;

interface UserProviderInterface
{
    public function retrieveById(string $id): ?UserInterface;

    /**
     * @param array<string, mixed> $credentials
     */
    public function retrieveByCredentials(array $credentials): ?UserInterface;

    public function updatePassword(UserInterface $user, string $newPasswordHash): void;
}
