<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Auth\EmailVerificationManager;
use Renesans\Auth\EmailVerificationOptions;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\RedisEmailVerificationStore;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Auth\UserInterface;
use Renesans\Redis\Tests\RedisTestCase;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;

final class RedisEmailVerificationStoreTest extends RedisTestCase
{
    use AuthTestSupport;

    private string $prefix = '';

    private InMemoryUserProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'renesans:auth:email-verification:test:' . bin2hex(random_bytes(6)) . ':';
        $this->keyPrefix = $this->prefix;
        $this->provider = new InMemoryUserProvider();
        $this->provider->add(
            new GenericUser('u-1', null, ['user'], [], ['email' => 'alice@example.com']),
            ['email' => 'alice@example.com'],
        );
        $this->provider->add(
            new GenericUser('u-2', null, ['user'], [], ['email' => 'bob@example.com']),
            ['email' => 'bob@example.com'],
        );
    }

    #[Test]
    public function itPersistsHashedTokensWithTtlInvalidatesOldAndVerifiesOnce(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = $this->clock($now);
        $store = new RedisEmailVerificationStore($client, $this->prefix, $clock);
        $manager = new EmailVerificationManager(
            $store,
            $this->provider,
            new EmailVerificationOptions(ttl: 600, tokenBytes: 32),
            $clock,
        );

        $result = $this->runInCoroutine(function () use ($manager, $client): array {
            $first = $manager->request('u-1');
            $firstHash = hash('sha256', $first->plainToken);
            $key = $this->prefix . 'token:' . $firstHash;
            $raw = $client->get($key);
            $ttl = $client->ttl($key);
            $validated = $manager->validateToken($first->plainToken);
            $second = $manager->request('u-1');
            $firstStillExists = $client->exists($key);
            $firstVerified = $manager->verify($first->plainToken);
            $verifiedUser = $manager->verify($second->plainToken);
            $replay = $manager->verify($second->plainToken);

            return [$first, $raw, $ttl, $validated, $second, $firstStillExists, $firstVerified, $verifiedUser, $replay];
        });

        self::assertIsString($result[1]);
        self::assertStringNotContainsString($result[0]->plainToken, $result[1]);
        self::assertGreaterThan(0, $result[2]);
        self::assertLessThanOrEqual(600, $result[2]);
        self::assertSame('u-1', $result[3]);
        self::assertSame(0, $result[5]);
        self::assertNull($result[6]);
        self::assertNotNull($result[7]);
        self::assertSame('u-1', $result[7]->getAuthIdentifier());
        self::assertNull($result[8]);
    }

    #[Test]
    public function itHandlesExpiryRevocationGcAndCorruptedEntries(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = $this->clock($now);
        $store = new RedisEmailVerificationStore($client, $this->prefix, $clock);
        $manager = new EmailVerificationManager(
            $store,
            $this->provider,
            new EmailVerificationOptions(ttl: 600, tokenBytes: 32),
            $clock,
        );

        $result = $this->runInCoroutine(function () use ($store, $manager, $client, &$now): array {
            $expired = $manager->request('u-1');
            $now = 1600;
            $validateExpired = $manager->validateToken($expired->plainToken);
            $verifyExpired = $manager->verify($expired->plainToken);
            $again = $manager->request('u-2');
            $now = 2200;
            $gcRemoved = $manager->gc(2200);
            $revoked = $manager->request('u-1');
            $manager->revokeForUser('u-1');
            $afterRevoke = $manager->verify($revoked->plainToken);
            $client->set($this->prefix . 'token:corrupt', 'garbage');
            $corruptFound = $store->findByTokenHash('corrupt');
            $corruptExists = $client->exists($this->prefix . 'token:corrupt');
            $client->set($this->prefix . 'token:corrupt2', 'garbage');
            $now = 3000;
            $corruptGc = $store->gc(3000);
            $remaining = $store->count();

            return [$validateExpired, $verifyExpired, $again, $gcRemoved, $afterRevoke, $corruptFound, $corruptExists, $corruptGc, $remaining];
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
    public function itVerifiesTokenAtomicallyAcrossConcurrentRequests(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = $this->clock($now);
        $store = new RedisEmailVerificationStore($client, $this->prefix, $clock);
        $verified = 0;
        $manager = new EmailVerificationManager(
            $store,
            $this->provider,
            new EmailVerificationOptions(ttl: 600, tokenBytes: 32),
            $clock,
            static function (UserInterface $user) use (&$verified): void {
                $verified++;
            },
        );

        $result = $this->runInCoroutine(function () use ($manager, $store): array {
            $issued = $manager->request('u-1');
            $futures = [
                async(static fn (): ?UserInterface => $manager->verify($issued->plainToken)),
                async(static fn (): ?UserInterface => $manager->verify($issued->plainToken)),
            ];
            $verifiedUsers = all($futures)->await();

            return [$verifiedUsers, $store->count()];
        });

        $nonNull = array_values(array_filter($result[0], static fn (?UserInterface $user): bool => $user !== null));
        self::assertCount(1, $nonNull);
        self::assertSame('u-1', $nonNull[0]->getAuthIdentifier());
        self::assertSame(1, $verified);
        self::assertSame(0, $result[1]);
    }

    private function clock(mixed &$now): \Closure
    {
        return static function () use (&$now): int {
            return (int) $now;
        };
    }
}
