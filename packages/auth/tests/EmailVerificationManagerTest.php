<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditTrail;
use Renesans\Auth\Audit\InMemoryAuditLog;
use Renesans\Auth\EmailVerificationException;
use Renesans\Auth\EmailVerificationManager;
use Renesans\Auth\EmailVerificationOptions;
use Renesans\Auth\EmailVerificationStoreInterface;
use Renesans\Auth\EmailVerificationToken;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryEmailVerificationStore;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Auth\UserInterface;

final class EmailVerificationManagerTest extends TestCase
{
    use AuthTestSupport;

    private int $now = 1000;

    private InMemoryUserProvider $provider;

    private InMemoryEmailVerificationStore $store;

    private EmailVerificationManager $manager;

    /**
     * @var list<string>
     */
    private array $verifiedIds = [];

    protected function setUp(): void
    {
        $this->now = 1000;
        $clock = function (): int {
            return $this->now;
        };
        $this->provider = new InMemoryUserProvider();
        $this->provider->add(
            new GenericUser('u-1', null, ['user'], [], ['email' => 'alice@example.com']),
            ['email' => 'alice@example.com'],
        );
        $this->provider->add(
            new GenericUser('u-2', null, ['user'], [], ['email' => 'bob@example.com']),
            ['email' => 'bob@example.com'],
        );
        $this->store = new InMemoryEmailVerificationStore();
        $this->verifiedIds = [];
        $this->manager = new EmailVerificationManager(
            $this->store,
            $this->provider,
            new EmailVerificationOptions(ttl: 600, tokenBytes: 32),
            $clock,
            function (UserInterface $user): void {
                $this->verifiedIds[] = $user->getAuthIdentifier();
            },
        );
    }

    #[Test]
    public function itRequestsValidatesAndVerifiesOnce(): void
    {
        $result = $this->manager->request('u-1');

        self::assertSame('u-1', $result->userId());
        self::assertSame(1600, $result->expiresAt());
        self::assertNotSame('', $result->plainToken);
        self::assertSame(hash('sha256', $result->plainToken), $result->token->tokenHash);
        self::assertNull($this->store->findByTokenHash($result->plainToken));
        self::assertSame($result->token, $this->store->findByTokenHash(hash('sha256', $result->plainToken)));
        self::assertSame('u-1', $this->manager->validateToken($result->plainToken));

        $user = $this->manager->verify($result->plainToken);

        self::assertNotNull($user);
        self::assertSame('u-1', $user->getAuthIdentifier());
        self::assertSame(['u-1'], $this->verifiedIds);
        self::assertNull($this->manager->verify($result->plainToken));
        self::assertNull($this->manager->verify('invalid-token'));
        self::assertSame(0, $this->store->count());
    }

    #[Test]
    public function newRequestInvalidatesPreviousTokenAndRevokeForUserWorks(): void
    {
        $first = $this->manager->request('u-1');
        $second = $this->manager->request('u-1');

        self::assertNull($this->manager->verify($first->plainToken));
        self::assertSame(1, $this->store->count());
        self::assertSame('u-1', $this->manager->validateToken($second->plainToken));

        $this->manager->revokeForUser('u-1');
        self::assertSame(0, $this->store->count());
        self::assertNull($this->manager->verify($second->plainToken));
    }

    #[Test]
    public function itRejectsExpiredTokensAndMissingUsersAndGarbageCollects(): void
    {
        $result = $this->manager->request('u-1');
        $this->now = 1600;

        self::assertNull($this->manager->validateToken($result->plainToken));
        self::assertNull($this->manager->verify($result->plainToken));

        $other = $this->manager->request('u-2');
        $this->now = 2200;
        self::assertNull($this->manager->verify($other->plainToken));

        $active = $this->manager->request('u-1');
        $this->now = 2800;
        self::assertSame(1, $this->manager->gc(2800));
        self::assertSame(0, $this->store->count());
        self::assertSame('u-1', $active->userId());
    }

    #[Test]
    public function itValidatesRequestInput(): void
    {
        try {
            $this->manager->request('');
            self::fail('Expected EmailVerificationException.');
        } catch (EmailVerificationException) {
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
        self::assertNull($this->manager->verify($unknown->plainToken));
    }

    #[Test]
    public function itLogsUnknownUserIntersallyWithoutChangingExternalResult(): void
    {
        $log = new \Renesans\Auth\Audit\InMemoryAuditLog();
        $manager = new EmailVerificationManager(
            $this->store,
            $this->provider,
            new EmailVerificationOptions(ttl: 600, tokenBytes: 32),
            function (): int {
                return $this->now;
            },
            audit: new \Renesans\Auth\Audit\AuditTrail($log, function (): int {
                return $this->now;
            }),
        );

        $result = $manager->request('missing');

        self::assertSame('missing', $result->userId());
        self::assertCount(1, $log->all());
        self::assertSame(\Renesans\Auth\Audit\AuditAction::EMAIL_VERIFICATION_REQUESTED, $log->all()[0]->action);
        self::assertSame(\Renesans\Auth\Audit\AuditOutcome::FAILURE, $log->all()[0]->outcome);
        self::assertSame('user_not_found', $log->all()[0]->metadata['reason'] ?? null);
    }

    #[Test]
    public function itPerformsSameStoreOperationsForKnownAndUnknownUsers(): void
    {
        $provider = new InMemoryUserProvider();
        $provider->add(new GenericUser('u-1', null, ['user'], [], []));

        $run = function (string $userId) use ($provider): array {
            $inner = new InMemoryEmailVerificationStore();
            $spy = new class ($inner) implements EmailVerificationStoreInterface {
                /** @var list<string> */
                public array $operations = [];

                public function __construct(private readonly InMemoryEmailVerificationStore $inner)
                {
                }

                public function save(EmailVerificationToken $token): void
                {
                    $this->operations[] = 'save';
                    $this->inner->save($token);
                }

                public function findByTokenHash(string $tokenHash): ?EmailVerificationToken
                {
                    $this->operations[] = 'findByTokenHash';

                    return $this->inner->findByTokenHash($tokenHash);
                }

                public function consume(string $tokenHash, int $now): ?EmailVerificationToken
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
            $manager = new EmailVerificationManager(
                $spy,
                $provider,
                new EmailVerificationOptions(ttl: 600, tokenBytes: 32),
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
    public function tokenIsBoundToEmailAndVerificationIsAudited(): void
    {
        $log = new InMemoryAuditLog();
        $manager = new EmailVerificationManager(
            $this->store,
            $this->provider,
            new EmailVerificationOptions(ttl: 600, tokenBytes: 32),
            function (): int {
                return $this->now;
            },
            null,
            new AuditTrail($log, function (): int {
                return $this->now;
            }),
        );

        $result = $manager->request('u-1');
        self::assertSame('alice@example.com', $result->token->email);
        self::assertSame('alice@example.com', $this->store->findByTokenHash($result->token->tokenHash)?->email);

        self::assertNull($manager->verify($result->plainToken, 'other@example.com'));
        $failed = $log->all()[count($log->all()) - 1];
        self::assertSame(AuditAction::EMAIL_VERIFICATION_FAILED, $failed->action);
        self::assertSame('email_mismatch', $failed->metadata['reason'] ?? null);

        $second = $manager->request('u-1');
        $user = $manager->verify($second->plainToken, 'ALICE@Example.com');
        self::assertNotNull($user);
        self::assertSame('u-1', $user->getAuthIdentifier());
        $completed = $log->all()[count($log->all()) - 1];
        self::assertSame(AuditAction::EMAIL_VERIFICATION_COMPLETED, $completed->action);
        self::assertSame('u-1', $completed->actorId);

        $manager->verify('invalid-token');
        $invalid = $log->all()[count($log->all()) - 1];
        self::assertSame(AuditAction::EMAIL_VERIFICATION_FAILED, $invalid->action);
        self::assertSame('invalid_token', $invalid->metadata['reason'] ?? null);
    }

    #[Test]
    public function emailChangeInvalidatesPreviouslyIssuedToken(): void
    {
        $result = $this->manager->request('u-1', 'Old@Example.com');
        self::assertSame('old@example.com', $result->token->email);

        $updatedProvider = new InMemoryUserProvider();
        $updatedProvider->add(
            new GenericUser('u-1', null, ['user'], [], ['email' => 'new@example.com']),
            ['email' => 'new@example.com'],
        );
        $manager = new EmailVerificationManager(
            $this->store,
            $updatedProvider,
            new EmailVerificationOptions(ttl: 600, tokenBytes: 32),
            function (): int {
                return $this->now;
            },
        );

        self::assertNull($manager->verify($result->plainToken));
        self::assertSame([], $this->verifiedIds);
    }

}
