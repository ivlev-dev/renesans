<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordResetManager;
use Renesans\Auth\PasswordResetOptions;
use Renesans\Auth\PasswordResetToken;
use Renesans\Auth\RedisPasswordResetStore;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Password\PasswordPolicy;
use Renesans\Redis\Tests\RedisTestCase;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;

final class RedisPasswordResetStoreTest extends RedisTestCase
{
    use AuthTestSupport;

    private string $prefix = '';

    private InMemoryUserProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'renesans:auth:password-reset:test:' . bin2hex(random_bytes(6)) . ':';
        $this->keyPrefix = $this->prefix;
        $this->provider = new InMemoryUserProvider();
        $this->provider->add(
            new GenericUser('u-1', $this->fastHasher()->hash('OldPass123'), ['user'], [], ['email' => 'alice@example.com']),
            ['email' => 'alice@example.com'],
        );
    }

    #[Test]
    public function itPersistsHashedTokensWithTtlInvalidatesOldAndResetsOnce(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = $this->clock($now);
        $store = new RedisPasswordResetStore($client, $this->prefix, $clock);
        $manager = new PasswordResetManager(
            $store,
            $this->provider,
            $this->fastHasher(),
            new PasswordPolicy(minLength: 8),
            new PasswordResetOptions(ttl: 600, tokenBytes: 32),
            $clock,
        );

        $result = $this->runInCoroutine(function () use ($store, $manager, $client): array {
            $first = $manager->request('u-1');
            $firstHash = hash('sha256', $first->plainToken);
            $key = $this->prefix . 'token:' . $firstHash;
            $raw = $client->get($key);
            $ttl = $client->ttl($key);
            $validated = $manager->validateToken($first->plainToken);
            $second = $manager->request('u-1');
            $firstStillExists = $client->exists($key);
            $firstValidated = $manager->validateToken($first->plainToken);
            $secondValidated = $manager->validateToken($second->plainToken);
            $secondHash = hash('sha256', $second->plainToken);
            $consumed = $store->consume($secondHash, 1000);
            $consumedAgain = $store->consume($secondHash, 1000);

            return [$first, $raw, $ttl, $validated, $second, $firstStillExists, $firstValidated, $secondValidated, $consumed, $consumedAgain];
        });

        self::assertIsString($result[1]);
        self::assertStringNotContainsString($result[0]->plainToken, $result[1]);
        self::assertGreaterThan(0, $result[2]);
        self::assertLessThanOrEqual(600, $result[2]);
        self::assertSame('u-1', $result[3]);
        self::assertSame(0, $result[5]);
        self::assertNull($result[6]);
        self::assertSame('u-1', $result[7]);
        self::assertNotNull($result[8]);
        self::assertNull($result[9]);

        $this->runInCoroutine(function () use ($manager): void {
            $reset = $manager->request('u-1');
            $updated = $manager->resetPassword($reset->plainToken, 'NewPass123');

            self::assertNotNull($updated);
            self::assertTrue($this->fastHasher()->verify('NewPass123', $updated->getAuthPassword() ?? ''));
            self::assertNull($manager->resetPassword($reset->plainToken, 'Another123'));
            self::assertNull($manager->validateToken($reset->plainToken));
        });
    }

    #[Test]
    public function itHandlesExpiryRevocationGcAndCorruptedEntries(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = $this->clock($now);
        $store = new RedisPasswordResetStore($client, $this->prefix, $clock);
        $manager = new PasswordResetManager(
            $store,
            $this->provider,
            $this->fastHasher(),
            new PasswordPolicy(minLength: 8),
            new PasswordResetOptions(ttl: 600, tokenBytes: 32),
            $clock,
        );

        $result = $this->runInCoroutine(function () use ($store, $manager, $client, &$now): array {
            $expired = $manager->request('u-1');
            $now = 1600;
            $validateExpired = $manager->validateToken($expired->plainToken);
            $resetExpired = $manager->resetPassword($expired->plainToken, 'NewPass123');
            $again = $manager->request('u-1');
            $now = 2200;
            $gcRemoved = $manager->gc(2200);
            $revoked = $manager->request('u-1');
            $manager->revokeForUser('u-1');
            $afterRevoke = $manager->validateToken($revoked->plainToken);
            $client->set($this->prefix . 'token:corrupt', 'garbage');
            $corruptFound = $store->findByTokenHash('corrupt');
            $corruptExists = $client->exists($this->prefix . 'token:corrupt');
            $client->set($this->prefix . 'token:corrupt2', 'garbage');
            $now = 3000;
            $corruptGc = $store->gc(3000);
            $remaining = $store->count();

            return [$validateExpired, $resetExpired, $again, $gcRemoved, $afterRevoke, $corruptFound, $corruptExists, $corruptGc, $remaining];
        });

        self::assertNull($result[0]);
        self::assertNull($result[1]);
        self::assertNotNull($result[2]);
        self::assertSame(1, $result[3]);
        self::assertNull($result[4]);
        self::assertNull($result[5]);
        self::assertSame(0, $result[6]);
        self::assertSame(1, $result[7]);
        self::assertSame(0, $result[8]);
    }

    #[Test]
    public function itConsumesTokenAtomicallyAcrossConcurrentRequests(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisPasswordResetStore($client, $this->prefix, $this->clock($now));

        $result = $this->runInCoroutine(function () use ($store): array {
            $token = new PasswordResetToken('u-1', hash('sha256', 'concurrent-reset'), 1100, 1000);
            $store->save($token);
            $futures = [
                async(static fn (): ?PasswordResetToken => $store->consume($token->tokenHash, 1000)),
                async(static fn (): ?PasswordResetToken => $store->consume($token->tokenHash, 1000)),
            ];
            $consumed = all($futures)->await();
            $storedAfter = $store->findByTokenHash($token->tokenHash);
            $next = new PasswordResetToken('u-1', hash('sha256', 'after-replay'), 1100, 1000);
            $store->save($next);
            $store->deleteForUser('u-1');
            $afterDeleteForUser = $store->findByTokenHash($next->tokenHash);

            return [$consumed, $storedAfter, $afterDeleteForUser];
        });

        $nonNull = array_values(array_filter($result[0], static fn (?PasswordResetToken $token): bool => $token !== null));
        self::assertCount(1, $nonNull);
        self::assertNull($result[1]);
        self::assertNull($result[2]);
    }

    private function clock(mixed &$now): \Closure
    {
        return static function () use (&$now): int {
            return (int) $now;
        };
    }
}
