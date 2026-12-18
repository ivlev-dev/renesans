<?php

declare(strict_types=1);

namespace Renesans\Auth;

use Renesans\Password\PasswordHasher;

final class PasswordAuthenticator
{
    public function __construct(
        private readonly UserProviderInterface $provider,
        private readonly PasswordHasher $hasher,
    ) {
    }

    /**
     * @param array<string, mixed> $credentials
     */
    public function validate(array $credentials): ?UserInterface
    {
        $password = $credentials['password'] ?? null;

        if (!is_string($password) || $password === '') {
            return null;
        }

        $fields = $credentials;
        unset($fields['password']);

        $user = $this->provider->retrieveByCredentials($fields);

        if ($user === null) {
            $this->hasher->verifyDummy($password);

            return null;
        }

        $hash = $user->getAuthPassword() ?? '';

        if ($hash === '' || !$this->hasher->verify($password, $hash)) {
            if ($hash === '') {
                $this->hasher->verifyDummy($password);
            }

            return null;
        }

        if (!$this->hasher->needsRehash($hash)) {
            return $user;
        }

        $newHash = $this->hasher->hash($password);
        $this->provider->updatePassword($user, $newHash);

        return $user->withPassword($newHash);
    }
}
