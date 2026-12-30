<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\ApiTokenOptions;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryApiTokenStore;
use Renesans\Auth\InMemoryPasswordResetStore;
use Renesans\Auth\InMemoryRememberTokenStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\PasswordResetException;
use Renesans\Auth\PasswordResetManager;
use Renesans\Auth\PasswordResetOptions;
use Renesans\Auth\PasswordResetStoreInterface;
use Renesans\Auth\PasswordResetToken;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Password\PasswordAlgorithm;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Password\PasswordPolicy;
use Renesans\Password\PasswordPolicyException;

final class PasswordResetManagerTest extends TestCase
{
    use AuthTestSupport;

    private int $now = 1000;

    private InMemoryUserProvider $provider;

    private InMemoryPasswordResetStore $store;

    private PasswordResetManager $manager;

    protected function setUp(): void
    {
        $this->now = 1000;
        $clock = function (): int {
            return $this->now;
        };
        $hasher = $this->fastHasher();
        $this->provider = new InMemoryUserProvider();
        $this->provider->add(
            new GenericUser('u-1', $hasher->hash('OldPass123'), ['user'], [], ['email' => 'alice@example.com']),
            ['email' => 'alice@example.com'],
        );
        $this->store = new InMemoryPasswordResetStore();
        $this->manager = new PasswordResetManager(
            $this->store,
            $this->provider,
            $hasher,
            new PasswordPolicy(minLength: 8),
            new PasswordResetOptions(ttl: 600, tokenBytes: 32),
            $clock,
        );
    }

    #[Test]
    public function itRequestsValidatesAndResetsPasswordOnce(): void
    {
        $result = $this->manager->request('u-1');

        self::assertSame('u-1', $result->userId());
        self::assertSame(1600, $result->expiresAt());
        self::assertNotSame('', $result->plainToken);
        self::assertSame(hash('sha256', $result->plainToken), $result->token->tokenHash);
        self::assertNull($this->store->findByTokenHash($result->plainToken));
        self::assertSame($result->token, $this->store->findByTokenHash(hash('sha256', $result->plainToken)));
        self::assertSame('u-1', $this->manager->validateToken($result->plainToken));
        self::assertSame(1, $this->store->count());

        $updated = $this->manager->resetPassword($result->plainToken, 'NewPass123');

        self::assertNotNull($updated);
        self::assertSame('u-1', $updated->getAuthIdentifier());
        self::assertNotNull($updated->getAuthPassword());
        $hasher = $this->fastHasher();
        self::assertTrue($hasher->verify('NewPass123', $updated->getAuthPassword()));
        $stored = $this->provider->retrieveById('u-1');
        self::assertNotNull($stored);
        self::assertTrue($hasher->verify('NewPass123', $stored->getAuthPassword() ?? ''));

        $authenticator = new PasswordAuthenticator($this->provider, $hasher);
        self::assertNull($authenticator->validate(['email' => 'alice@example.com', 'password' => 'OldPass123']));
        self::assertNotNull($authenticator->validate(['email' => 'alice@example.com', 'password' => 'NewPass123']));

        self::assertNull($this->manager->validateToken($result->plainToken));
        self::assertNull($this->manager->resetPassword($result->plainToken, 'Another123'));
        self::assertNull($this->manager->resetPassword('invalid-token', 'Another123'));
    }

    #[Test]
    public function newRequestInvalidatesPreviousTokenAndRevokeForUserWorks(): void
    {
        $first = $this->manager->request('u-1');
        $second = $this->manager->request('u-1');

        self::assertNull($this->manager->validateToken($first->plainToken));
        self::assertNull($this->manager->resetPassword($first->plainToken, 'NewPass123'));
        self::assertSame(1, $this->store->count());
        self::assertSame('u-1', $this->manager->validateToken($second->plainToken));

        $this->manager->revokeForUser('u-1');
        self::assertSame(0, $this->store->count());
        self::assertNull($this->manager->validateToken($second->plainToken));
        self::assertNull($this->manager->resetPassword($second->plainToken, 'NewPass123'));
    }

    #[Test]
    public function itRejectsExpiredTokensWithoutConsumingWeakPasswordTokens(): void
    {
        $result = $this->manager->request('u-1');

        try {
            $this->manager->resetPassword($result->plainToken, 'weak');
            self::fail('Expected PasswordPolicyException.');
        } catch (PasswordPolicyException) {
            self::addToAssertionCount(1);
        }

        self::assertSame('u-1', $this->manager->validateToken($result->plainToken));
        self::assertNotNull($this->manager->resetPassword($result->plainToken, 'ValidPass123'));

        $expired = $this->manager->request('u-1');
        $this->now = 1600;

        self::assertNull($this->manager->validateToken($expired->plainToken));
        self::assertNull($this->manager->resetPassword($expired->plainToken, 'ValidPass123'));
        self::assertSame(0, $this->store->count());
    }

    #[Test]
    public function itValidatesRequestsAndGarbageCollects(): void
    {
        try {
            $this->manager->request('');
            self::fail('Expected PasswordResetException.');
        } catch (PasswordResetException) {
            $this->addToAssertionCount(1);
        }

        $unknown = $this->manager->request('missing');
        self::assertSame('missing', $unknown->userId());
        self::assertNotSame('', $unknown->plainToken);
        self::assertSame(1600, $unknown->expiresAt());
        self::assertSame(hash('sha256', $unknown->plainToken), $unknown->token->tokenHash);
        self::assertNull($this->store->findByTokenHash($unknown->token->tokenHash));
        self::assertSame(0, $this->store->count());
        self::assertNull($this->manager->validateToken($unknown->plainToken));
        self::assertNull($this->manager->resetPassword($unknown->plainToken, 'NewPass123'));

        $result = $this->manager->request('u-1');
        $this->now = 1600;
        self::assertSame(1, $this->manager->gc(1600));
        self::assertSame(0, $this->store->count());
        self::assertSame('u-1', $result->userId());
    }

    #[Test]
    public function itPerformsSameStoreOperationsForKnownAndUnknownUsers(): void
    {
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', $hasher->hash('OldPass123'), ['user'], [], []));

        $run = function (string $userId) use ($hasher, $provider): array {
            $inner = new InMemoryPasswordResetStore();
            $spy = new class ($inner) implements PasswordResetStoreInterface {
                /** @var list<string> */
                public array $operations = [];

                public function __construct(private readonly InMemoryPasswordResetStore $inner)
                {
                }

                public function save(PasswordResetToken $token): void
                {
                    $this->operations[] = 'save';
                    $this->inner->save($token);
                }

                public function findByTokenHash(string $tokenHash): ?PasswordResetToken
                {
                    $this->operations[] = 'findByTokenHash';

                    return $this->inner->findByTokenHash($tokenHash);
                }

                public function consume(string $tokenHash, int $now): ?PasswordResetToken
                {
                    $this->operations[] = 'consume';

                    return $this->inner->consume($tokenHash, $now);
                }

                public function deleteByTokenHash(string $tokenHash): bool
                {
                    $this->operations[] = 'deleteByTokenHash';

                    return $this->inner->deleteByTokenHash($tokenHash);
                }

                public function deleteForUser(string $userId): void
                {
                    $this->operations[] = 'deleteForUser';
                    $this->inner->deleteForUser($userId);
                }

                public function gc(int $now): int
                {
                    $this->operations[] = 'gc';

                    return $this->inner->gc($now);
                }
            };
            $manager = new PasswordResetManager(
                $spy,
                $provider,
                $hasher,
                new PasswordPolicy(minLength: 8),
                new PasswordResetOptions(ttl: 600, tokenBytes: 32),
                static fn (): int => 1000,
            );
            $result = $manager->request($userId);

            return [$spy->operations, $inner, $result];
        };

        [$knownOperations, $knownStore, $knownResult] = $run('u-1');
        [$unknownOperations, $unknownStore, $unknownResult] = $run('missing');

        self::assertSame(['save', 'deleteByTokenHash'], $knownOperations);
        self::assertSame($knownOperations, $unknownOperations);
        self::assertSame(1, $knownStore->count());
        self::assertSame(0, $unknownStore->count());
        self::assertNull($unknownStore->findByTokenHash($unknownResult->token->tokenHash));
        self::assertNotNull($knownStore->findByTokenHash($knownResult->token->tokenHash));
        self::assertSame($knownResult->expiresAt(), $unknownResult->expiresAt());
        self::assertNotSame('', $unknownResult->plainToken);
    }

    #[Test]
    public function resetRevokesRegisterdSessionsRememberTokensAndApiTokens(): void
    {
        $hasher = $this->fastHasher();
        $provider = new InMemoryUserProvider();
        $provider->add(
            new GenericUser('u-1', $hasher->hash('OldPass123'), ['user'], [], ['email' => 'alice@example.com']),
            ['email' => 'alice@example.com'],
        );
        $rememberStore = new InMemoryRememberTokenStore();
        $rememberMe = new RememberMeManager($rememberStore, $provider, new RememberMeOptions(lifetime: 3600));
        $apiTokenStore = new InMemoryApiTokenStore();
        $apiTokens = new ApiTokenManager($apiTokenStore, new ApiTokenOptions(defaultTtl: 3600));
        $issued = $apiTokens->issue('u-1', 'CLI', ['posts.read']);
        $revokedSessionUsers = [];
        $manager = new PasswordResetManager(
            new InMemoryPasswordResetStore(),
            $provider,
            $hasher,
            new PasswordPolicy(minLength: 8),
            new PasswordResetOptions(ttl: 600),
            static fn (): int => 1000,
            null,
            [
                static function (string $userId) use ($rememberMe): void {
                    $rememberMe->clearForUser($userId);
                },
                static function (string $userId) use ($apiTokens): void {
                    $apiTokens->revokeAllForUser($userId);
                },
                static function (string $userId) use (&$revokedSessionUsers): void {
                    $revokedSessionUsers[] = $userId;
                },
            ],
        );
        $user = $provider->retrieveById('u-1');
        self::assertNotNull($user);
        $rememberMe->login(new \Renesans\Http\Message\ServerRequest('GET', 'https://example.com/'), $user);
        self::assertNotNull($apiTokens->find($issued->plainToken));

        $requested = $manager->request('u-1');
        self::assertNotNull($manager->resetPassword($requested->plainToken, 'NewPass123'));

        self::assertSame(['u-1'], $revokedSessionUsers);
        self::assertSame(0, $rememberStore->count());
        self::assertNull($apiTokens->find($issued->plainToken));
        self::assertTrue($apiTokenStore->all()[0]->isRevoked());
    }

    #[Test]
    public function defaultPolicyUsesHasherAlgorithmAndRejectsBcryptOverflow(): void
    {
        $bcrypt = new PasswordHasher(new PasswordHasherOptions(
            algorithm: PasswordAlgorithm::Bcrypt,
            bcryptCost: 4,
        ));
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', $bcrypt->hash('OldPass123')), ['email' => 'alice@example.com']);
        $store = new InMemoryPasswordResetStore();
        $manager = new PasswordResetManager(
            $store,
            $provider,
            $bcrypt,
            null,
            new PasswordResetOptions(ttl: 600),
            static fn (): int => 1000,
        );
        $requested = $manager->request('u-1');

        try {
            $manager->resetPassword($requested->plainToken, str_repeat('Aa1', 30));
            self::fail('Expected PasswordPolicyException');
        } catch (PasswordPolicyException $exception) {
            self::assertStringContainsString('72', implode(' ', $exception->getErrors()));
        }

        self::assertNotNull($manager->resetPassword($requested->plainToken, 'A1' . str_repeat('b', 70)));
        self::assertSame(0, $store->count());
    }

    #[Test]
    public function rejectsInvalidRevokerConfiguration(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PasswordResetManager(
            new InMemoryPasswordResetStore(),
            $this->provider,
            $this->fastHasher(),
            null,
            new PasswordResetOptions(),
            null,
            null,
            ['not-callable'],
        );
    }

}
