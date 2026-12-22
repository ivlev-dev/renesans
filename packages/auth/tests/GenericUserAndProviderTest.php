<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\UserInterface;

final class GenericUserAndProviderTest extends TestCase
{
    #[Test]
    public function genericUserExposesIdentityRolesPermissionsAndAttributes(): void
    {
        $user = new GenericUser(
            'u-1',
            'hash',
            ['admin', 'editor'],
            ['posts.create', '*'],
            ['name' => 'Alice', 'email' => 'alice@example.com', 'age' => 30],
        );

        self::assertInstanceOf(UserInterface::class, $user);
        self::assertSame('u-1', $user->getAuthIdentifier());
        self::assertSame('hash', $user->getAuthPassword());
        self::assertSame(['admin', 'editor'], $user->getRoles());
        self::assertSame(['posts.create', '*'], $user->getPermissions());
        self::assertSame('Alice', $user->getName());
        self::assertSame('alice@example.com', $user->getEmail());
        self::assertSame(30, $user->getAttribute('age'));
        self::assertNull($user->getAttribute('missing'));
        self::assertSame('fallback', $user->getAttribute('missing', 'fallback'));
        self::assertTrue($user->hasAttribute('email'));
        self::assertFalse($user->hasAttribute('missing'));
        self::assertSame(['name' => 'Alice', 'email' => 'alice@example.com', 'age' => 30], $user->getAttributes());
    }

    #[Test]
    public function genericUserIsImmutable(): void
    {
        $user = new GenericUser('u-1', 'old', ['user'], ['posts.read'], ['name' => 'Alice']);

        $withPassword = $user->withPassword('new');
        $withRoles = $user->withRoles(['admin']);
        $withPermissions = $user->withPermissions(['*']);
        $withAttributes = $user->withAttributes(['email' => 'a@example.com']);

        self::assertNotSame($user, $withPassword);
        self::assertSame('old', $user->getAuthPassword());
        self::assertSame('new', $withPassword->getAuthPassword());
        self::assertSame(['user'], $withPassword->getRoles());
        self::assertSame(['posts.read'], $withPassword->getPermissions());
        self::assertSame('Alice', $withPassword->getAttribute('name'));
        self::assertSame(['admin'], $withRoles->getRoles());
        self::assertSame('old', $withRoles->getAuthPassword());
        self::assertSame(['*'], $withPermissions->getPermissions());
        self::assertSame(['email' => 'a@example.com'], $withAttributes->getAttributes());
        self::assertNull($withAttributes->getName());
    }

    #[Test]
    public function genericUserRejectsInvalidValues(): void
    {
        $cases = [
            static fn (): object => (new ReflectionClass(GenericUser::class))->newInstance(''),
            static fn (): object => (new ReflectionClass(GenericUser::class))->newInstance("a\0b"),
            static fn (): object => (new ReflectionClass(GenericUser::class))->newInstance('id', null, ['admin' => true]),
            static fn (): object => (new ReflectionClass(GenericUser::class))->newInstance('id', null, ['']),
            static fn (): object => (new ReflectionClass(GenericUser::class))->newInstance('id', null, [], ['a' => true]),
            static fn (): object => (new ReflectionClass(GenericUser::class))->newInstance('id', null, [], [1]),
            static fn (): object => (new ReflectionClass(GenericUser::class))->newInstance('id', null, [], [], [1 => 'v']),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function inMemoryProviderAddsAndRetrievesUsers(): void
    {
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1', 'hash-1', ['user'], [], ['name' => 'Alice']);

        $provider->add($user, ['email' => 'alice@example.com', 'username' => 'alice']);

        self::assertSame(1, $provider->count());
        self::assertSame(['u-1' => $user], $provider->users());
        self::assertSame($user, $provider->retrieveById('u-1'));
        self::assertNull($provider->retrieveById('missing'));
        self::assertSame($user, $provider->retrieveByCredentials(['email' => 'alice@example.com']));
        self::assertSame($user, $provider->retrieveByCredentials([
            'email' => 'alice@example.com',
            'username' => 'alice',
        ]));
        self::assertNull($provider->retrieveByCredentials(['email' => 'alice@example.com', 'username' => 'bob']));
        self::assertNull($provider->retrieveByCredentials(['email' => 'other@example.com']));
        self::assertSame($user, $provider->retrieveByCredentials(['email' => 'alice@example.com', 'password' => 'ignored']));
        self::assertNull($provider->retrieveByCredentials(['password' => 'secret']));
        self::assertNull($provider->retrieveByCredentials(['email' => 123]));
    }

    #[Test]
    public function inMemoryProviderReturnsFirstMatchingUserWithSharedCredentials(): void
    {
        $provider = new InMemoryUserProvider();
        $first = new GenericUser('u-1');
        $second = new GenericUser('u-2');
        $provider->add($first, ['email' => 'shared@example.com', 'username' => 'one']);
        $provider->add($second, ['email' => 'shared@example.com', 'username' => 'two']);

        self::assertSame($first, $provider->retrieveByCredentials(['email' => 'shared@example.com']));
        self::assertSame($second, $provider->retrieveByCredentials(['email' => 'shared@example.com', 'username' => 'two']));
        self::assertNull($provider->retrieveByCredentials(['email' => 'shared@example.com', 'username' => 'missing']));
        self::assertSame($second, $provider->retrieveByCredentials(['username' => 'two']));
    }

    #[Test]
    public function inMemoryProviderIgnoresPasswordInCredentials(): void
    {
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1', 'hash');
        $provider->add($user, ['email' => 'alice@example.com']);

        self::assertSame($user, $provider->retrieveByCredentials(['email' => 'alice@example.com', 'password' => 'secret']));
    }

    #[Test]
    public function inMemoryProviderUpdatesPasswordImmutably(): void
    {
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1', 'old-hash', ['admin'], ['*'], ['name' => 'Alice']);
        $provider->add($user, ['email' => 'alice@example.com']);

        $provider->updatePassword($user, 'new-hash');

        $updated = $provider->retrieveById('u-1');
        self::assertInstanceOf(GenericUser::class, $updated);
        self::assertSame('new-hash', $updated->getAuthPassword());
        self::assertSame(['admin'], $updated->getRoles());
        self::assertSame(['*'], $updated->getPermissions());
        self::assertSame('Alice', $updated->getAttribute('name'));
        self::assertSame('old-hash', $user->getAuthPassword());
    }

    #[Test]
    public function inMemoryProviderRejectsInvalidOperations(): void
    {
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1');
        $provider->add($user, ['email' => 'alice@example.com']);

        try {
            $provider->add($user, ['email' => 'other@example.com']);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $provider->updatePassword(new GenericUser('missing'), 'hash');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        foreach ([['password' => 'x'], ['' => 'x'], ['email' => 1]] as $credentials) {
            try {
                $provider->add(new GenericUser('u-' . uniqid()), $credentials);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
