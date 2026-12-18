<?php

declare(strict_types=1);

namespace App\Provider;

use App\Entity\User;
use InvalidArgumentException;
use Renesans\Auth\UserInterface;
use Renesans\Auth\UserProviderInterface;
use Renesans\Orm\EntityManager;

final class OrmUserProvider implements UserProviderInterface
{
    public function __construct(
        private readonly EntityManager $entityManager,
    ) {
    }

    public function retrieveById(string $id): ?UserInterface
    {
        if ($id === '' || !ctype_digit($id)) {
            return null;
        }

        $user = $this->entityManager->find(User::class, (int) $id);

        return $user instanceof User ? $user : null;
    }

    /**
     * @param array<string, mixed> $credentials
     */
    public function retrieveByCredentials(array $credentials): ?UserInterface
    {
        $identifier = $credentials['email'] ?? $credentials['username'] ?? null;

        if (!is_string($identifier) || trim($identifier) === '') {
            return null;
        }

        return $this->findByEmail($identifier);
    }

    public function findByEmail(string $email): ?User
    {
        $normalized = strtolower(trim($email));

        if ($normalized === '') {
            return null;
        }

        $user = $this->entityManager->findOneBy(User::class, ['email' => $normalized]);

        return $user instanceof User ? $user : null;
    }

    public function updatePassword(UserInterface $user, string $newPasswordHash): void
    {
        if (!$user instanceof User) {
            throw new InvalidArgumentException('OrmUserProvider can only update App\\Entity\\User passwords.');
        }

        $user->setPasswordHash($newPasswordHash);
        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }
}
