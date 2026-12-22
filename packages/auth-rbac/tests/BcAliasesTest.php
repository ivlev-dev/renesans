<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\Contracts\AuthException;
use Renesans\Auth\Contracts\AuthorizationException;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Auth\Rbac\AccessControl;
use Renesans\Auth\Rbac\Gate;
use Renesans\Auth\Rbac\InMemoryAccessControlRegistry;

final class BcAliasesTest extends TestCase
{
    #[Test]
    public function legacyRbacAndGateFqcnRemainAvailable(): void
    {
        self::assertTrue(class_exists('Renesans\\Auth\\Gate'));
        self::assertTrue(class_exists('Renesans\\Auth\\Rbac\\AccessControl'));
        self::assertTrue(class_exists('Renesans\\Auth\\Rbac\\Gate'));
        self::assertTrue(class_exists('Renesans\\Auth\\Rbac\\InMemoryAccessControlRegistry'));

        $legacyGate = new \Renesans\Auth\Gate();
        self::assertInstanceOf(Gate::class, $legacyGate);
        self::assertSame($legacyGate, $legacyGate->useAccessControl(new InMemoryAccessControlRegistry()));

        $accessControl = new AccessControl(new InMemoryAccessControlRegistry([
            'roles' => ['editor' => ['permissions' => ['posts.update']]],
        ]));
        self::assertInstanceOf(\Renesans\Auth\Rbac\AccessControl::class, $accessControl);
    }

    #[Test]
    public function legacyContractsAliasesWorkWithGate(): void
    {
        self::assertTrue(interface_exists('Renesans\\Auth\\UserInterface'));
        self::assertTrue(class_exists('Renesans\\Auth\\AuthException'));
        self::assertTrue(class_exists('Renesans\\Auth\\AuthorizationException'));

        $user = new class () implements \Renesans\Auth\UserInterface {
            public function getAuthIdentifier(): string
            {
                return 'u-legacy';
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
        $gate = new \Renesans\Auth\Gate();
        self::assertTrue($gate->allows($user, 'posts.update'));
        self::assertTrue($gate->allowsRole($user, 'editor'));

        try {
            $gate->authorize($user, 'posts.delete');
            self::fail('Expected legacy AuthorizationException');
        } catch (\Renesans\Auth\AuthorizationException $exception) {
            self::assertInstanceOf(AuthorizationException::class, $exception);
            self::assertInstanceOf(AuthException::class, $exception);
            self::assertSame('posts.delete', $exception->getAbility());
            self::assertSame($user, $exception->getUser());
        }
    }
}
