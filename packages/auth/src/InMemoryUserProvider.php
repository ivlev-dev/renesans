<?php

declare(strict_types=1);

namespace Renesans\Auth;

use InvalidArgumentException;
use Renesans\Auth\Contracts\UserInterface;

final class InMemoryUserProvider implements UserProviderInterface
{
    /**
     * @var array<string, UserInterface>
     */
    private array $users = [];

    /**
     * @var array<string, array<string, string>>
     */
    private array $credentials = [];

    /**
     * @var array<array-key, array<array-key, list<string>>>
     */
    private array $credentialIndex = [];

    /**
     * @param array<array-key, mixed> $credentials
     */
    public function add(UserInterface $user, array $credentials = []): void
    {
        $id = $user->getAuthIdentifier();

        if (isset($this->users[$id])) {
            throw new InvalidArgumentException(sprintf('User "%s" is already registered in the provider.', $id));
        }

        $normalized = [];

        foreach ($credentials as $key => $value) {
            if (!is_string($key) || $key === '' || $key === 'password') {
                throw new InvalidArgumentException('Credentials must be keyed by non-empty non-password field names.');
            }

            if (!is_string($value)) {
                throw new InvalidArgumentException('Credential values must be strings.');
            }

            $normalized[$key] = $value;
        }

        $this->users[$id] = $user;
        $this->credentials[$id] = $normalized;

        foreach ($normalized as $field => $value) {
            $this->credentialIndex[$field][$value][] = $id;
        }
    }

    public function retrieveById(string $id): ?UserInterface
    {
        return $this->users[$id] ?? null;
    }

    public function retrieveByCredentials(array $credentials): ?UserInterface
    {
        $fields = [];

        foreach ($credentials as $key => $value) {
            if ($key === '' || $key === 'password') {
                continue;
            }

            if (!is_string($value)) {
                return null;
            }

            $fields[$key] = $value;
        }

        if ($fields === []) {
            return null;
        }

        $firstField = array_key_first($fields);
        $firstValue = $fields[$firstField];
        $candidates = $this->credentialIndex[$firstField][$firstValue] ?? null;

        if ($candidates === null) {
            return null;
        }

        if (count($fields) === 1) {
            return $this->users[$candidates[0]] ?? null;
        }

        foreach ($candidates as $id) {
            $stored = $this->credentials[$id];

            foreach ($fields as $key => $value) {
                if (!array_key_exists($key, $stored) || $stored[$key] !== $value) {
                    continue 2;
                }
            }

            return $this->users[$id] ?? null;
        }

        return null;
    }

    public function updatePassword(UserInterface $user, string $newPasswordHash): void
    {
        $id = $user->getAuthIdentifier();

        if (!isset($this->users[$id])) {
            throw new InvalidArgumentException(sprintf('User "%s" is not registered in the provider.', $id));
        }

        $this->users[$id] = $user->withPassword($newPasswordHash);
    }

    /**
     * @return array<string, UserInterface>
     */
    public function users(): array
    {
        return $this->users;
    }

    public function count(): int
    {
        return count($this->users);
    }
}
