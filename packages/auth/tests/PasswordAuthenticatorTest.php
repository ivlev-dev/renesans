<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Password\PasswordAlgorithm;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;

final class PasswordAuthenticatorTest extends TestCase
{
    use AuthTestSupport;

    #[Test]
    public function validatesValidCredentials(): void
    {
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1', $hasher->hash('Secret123'), ['user']);
        $provider->add($user, ['email' => 'alice@example.com']);
        $authenticator = new PasswordAuthenticator($provider, $hasher);

        $result = $authenticator->validate([
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ]);

        self::assertSame($user, $result);
    }

    #[Test]
    public function rejectsWrongPasswordAndKeepsStoredHash(): void
    {
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $hash = $hasher->hash('Secret123');
        $user = new GenericUser('u-1', $hash);
        $provider->add($user, ['email' => 'alice@example.com']);
        $authenticator = new PasswordAuthenticator($provider, $hasher);

        self::assertNull($authenticator->validate([
            'email' => 'alice@example.com',
            'password' => 'Wrong123',
        ]));
        self::assertSame($hash, $provider->retrieveById('u-1')?->getAuthPassword());
    }

    #[Test]
    public function rejectsUnknownUser(): void
    {
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', $hasher->hash('Secret123')), ['email' => 'alice@example.com']);
        $authenticator = new PasswordAuthenticator($provider, $hasher);

        self::assertNull($authenticator->validate([
            'email' => 'nobody@example.com',
            'password' => 'Secret123',
        ]));
    }

    #[Test]
    public function rejectsEmptyOrMissingOrInvalidPassword(): void
    {
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', $hasher->hash('Secret123')), ['email' => 'alice@example.com']);
        $authenticator = new PasswordAuthenticator($provider, $hasher);

        self::assertNull($authenticator->validate(['email' => 'alice@example.com']));
        self::assertNull($authenticator->validate(['email' => 'alice@example.com', 'password' => '']));
        self::assertNull($authenticator->validate(['email' => 'alice@example.com', 'password' => 123]));
        self::assertNull($authenticator->validate(['email' => 'alice@example.com', 'password' => ['x']]));
        self::assertNull($authenticator->validate([]));
    }

    #[Test]
    public function rejectsUserWithoutPasswordHash(): void
    {
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1'), ['email' => 'alice@example.com']);
        $authenticator = new PasswordAuthenticator($provider, $hasher);

        self::assertNull($authenticator->validate([
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ]));
    }

    #[Test]
    public function rejectsUserWithMalformedHashViaDummyVerificationPath(): void
    {
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', 'not-a-valid-hash'), ['email' => 'alice@example.com']);
        $authenticator = new PasswordAuthenticator($provider, $hasher);

        self::assertNull($authenticator->validate([
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ]));
        self::assertSame('not-a-valid-hash', $provider->retrieveById('u-1')?->getAuthPassword());
    }

    #[Test]
    public function doesNotPassPasswordToProvider(): void
    {
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', $hasher->hash('Secret123')), ['email' => 'alice@example.com']);
        $authenticator = new PasswordAuthenticator($provider, $hasher);

        self::assertNotNull($authenticator->validate([
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ]));
        self::assertNull($authenticator->validate([
            'email' => 'alice@example.com',
            'password' => 'Secret123',
            'username' => 'unknown',
        ]));
    }

    #[Test]
    public function rehashesOutdatedHashAndUpdatesProvider(): void
    {
        $oldHasher = new PasswordHasher(new PasswordHasherOptions(
            algorithm: PasswordAlgorithm::Bcrypt,
            bcryptCost: 4,
        ));
        $oldHash = $oldHasher->hash('Secret123');
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $user = new GenericUser('u-1', $oldHash, ['admin'], ['*'], ['name' => 'Alice']);
        $provider->add($user, ['email' => 'alice@example.com']);
        $authenticator = new PasswordAuthenticator($provider, $hasher);

        $result = $authenticator->validate([
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ]);

        self::assertInstanceOf(GenericUser::class, $result);
        $newHash = $result->getAuthPassword();
        self::assertNotNull($newHash);
        self::assertNotSame($oldHash, $newHash);
        self::assertStringStartsWith('$argon2id$', $newHash);
        self::assertTrue($hasher->verify('Secret123', $newHash));
        self::assertSame($newHash, $provider->retrieveById('u-1')?->getAuthPassword());
        self::assertSame(['admin'], $result->getRoles());
        self::assertSame(['*'], $result->getPermissions());
        self::assertSame('Alice', $result->getAttribute('name'));
    }

    #[Test]
    public function doesNotRehashCurrentHash(): void
    {
        $hasher = $this->fastHasher();
        $hash = $hasher->hash('Secret123');
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', $hash), ['email' => 'alice@example.com']);
        $authenticator = new PasswordAuthenticator($provider, $hasher);

        $result = $authenticator->validate([
            'email' => 'alice@example.com',
            'password' => 'Secret123',
        ]);

        self::assertSame($hash, $result?->getAuthPassword());
    }
}
