<?php

declare(strict_types=1);

namespace Renesans\Auth\Contracts\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\Contracts\AuthException;
use Renesans\Auth\Contracts\AuthorizationException;
use Renesans\Auth\Contracts\UserInterface;

final class ContractsAliasesTest extends TestCase
{
    #[Test]
    public function legacyFqcnAliasesResolveToContracts(): void
    {
        self::assertTrue(interface_exists('Renesans\\Auth\\UserInterface'));
        self::assertTrue(class_exists('Renesans\\Auth\\AuthException'));
        self::assertTrue(class_exists('Renesans\\Auth\\AuthorizationException'));

        $exception = new \Renesans\Auth\AuthorizationException('posts.update', null);
        self::assertInstanceOf(AuthorizationException::class, $exception);
        self::assertInstanceOf(AuthException::class, $exception);
        self::assertInstanceOf(\Renesans\Auth\AuthException::class, $exception);
        self::assertSame(403, $exception->getCode());
        self::assertSame('posts.update', $exception->getAbility());
    }

    #[Test]
    public function implementationOfLegacyUserInterfaceSatisfiesContract(): void
    {
        $user = new class () implements \Renesans\Auth\UserInterface {
            public function getAuthIdentifier(): string
            {
                return 'legacy-1';
            }

            public function getAuthPassword(): ?string
            {
                return null;
            }

            public function getRoles(): array
            {
                return ['editor'];
            }

            public function getPermissions(): array
            {
                return ['posts.update'];
            }

            public function withPassword(string $passwordHash): static
            {
                return $this;
            }
        };

        self::assertInstanceOf(UserInterface::class, $user);
        self::assertSame('legacy-1', $user->getAuthIdentifier());
    }
}
