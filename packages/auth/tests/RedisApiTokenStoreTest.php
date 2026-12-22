<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Auth\ApiToken;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\ApiTokenOptions;
use Renesans\Auth\RedisApiTokenStore;
use Renesans\Redis\Tests\RedisTestCase;

final class RedisApiTokenStoreTest extends RedisTestCase
{
    private string $prefix = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'renesans:auth:api-token:test:' . bin2hex(random_bytes(6)) . ':';
        $this->keyPrefix = $this->prefix;
    }

    #[Test]
    public function itStoresListsTouchesAndRevokesTokensWithTtl(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = $this->clock($now);
        $store = new RedisApiTokenStore($client, $this->prefix, $clock);
        $manager = new ApiTokenManager($store, new ApiTokenOptions(defaultTtl: 3600), $clock);

        $result = $this->runInCoroutine(function () use ($store, $manager, $client, &$now): array {
            $first = $manager->issue('u-1', 'CI', ['posts.read'], 1060, ['env' => 'ci']);
            $found = $manager->find($first->plainToken);
            $raw = $client->get($this->prefix . 'token:' . $first->token->id);
            $ttl = $client->ttl($this->prefix . 'token:' . $first->token->id);
            $second = $manager->issue('u-1', 'Second');
            $list = $manager->listForUser('u-1');
            $now = 1050;
            $manager->touch($first->token->id);
            $touched = $store->findById($first->token->id);
            $revoked = $manager->revoke($first->token->id);
            $afterRevoke = $manager->find($first->plainToken);
            $revokedCount = $manager->revokeAllForUser('u-1');
            $afterRevokeAll = $manager->find($second->plainToken);

            return [$first, $found, $raw, $ttl, $list, $touched, $revoked, $afterRevoke, $revokedCount, $afterRevokeAll];
        });

        self::assertNotNull($result[1]);
        self::assertSame('u-1', $result[1]->userId);
        self::assertSame(['posts.read'], $result[1]->permissions);
        self::assertSame(['env' => 'ci'], $result[1]->metadata);
        self::assertIsString($result[2]);
        self::assertStringNotContainsString($result[0]->plainToken, $result[2]);
        self::assertGreaterThan(0, $result[3]);
        self::assertLessThanOrEqual(60, $result[3]);
        self::assertCount(2, $result[4]);
        self::assertSame(1050, $result[5]?->lastUsedAt);
        self::assertTrue($result[6]?->isRevoked());
        self::assertNull($result[7]);
        self::assertSame(1, $result[8]);
        self::assertNull($result[9]);
    }

    #[Test]
    public function itHonorsClockAndGarbageCollectsExpiredAndCorruptedEntries(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = $this->clock($now);
        $store = new RedisApiTokenStore($client, $this->prefix, $clock);
        $manager = new ApiTokenManager($store, new ApiTokenOptions(), $clock);

        $result = $this->runInCoroutine(function () use ($store, $manager, $client, &$now): array {
            $expiring = $manager->issue('u-1', 'Expiring', [], 1060);
            $active = $manager->issue('u-2', 'Active');
            $client->set($this->prefix . 'token:corrupt', 'garbage');
            $now = 1060;
            $removed = $store->gc(1060);
            $expiredFound = $manager->find($expiring->plainToken);
            $activeFound = $manager->find($active->plainToken);
            $expiredExists = $client->exists($this->prefix . 'token:' . $expiring->token->id);
            $corruptExists = $client->exists($this->prefix . 'token:corrupt');

            return [$removed, $expiredFound, $activeFound, $expiredExists, $corruptExists];
        });

        self::assertSame(2, $result[0]);
        self::assertNull($result[1]);
        self::assertNotNull($result[2]);
        self::assertSame(0, $result[3]);
        self::assertSame(0, $result[4]);
    }

    #[Test]
    public function itUpdatesTouchesRevokesAndReassignsUserIndexWithoutLosingPayloadOrTtl(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = $this->clock($now);
        $store = new RedisApiTokenStore($client, $this->prefix, $clock);
        $manager = new ApiTokenManager($store, new ApiTokenOptions(), $clock);

        $result = $this->runInCoroutine(function () use ($store, $manager, $client, &$now) {
            $first = $manager->issue('u-1', 'Scoped', ['posts.read'], 1060, ['env' => 'ci']);
            $now = 1010;
            $manager->touch($first->token->id);
            $touched = $store->findBySelector($first->token->id);
            $ttl = $client->ttl($this->prefix . 'token:' . $first->token->id);
            $revokedCount = $store->revokeAllForUser('u-1', 1020);
            $afterRevokeAll = $store->findBySelector($first->token->id);
            $second = $manager->issue('u-1', 'Second', [], 1060);
            $store->save(new ApiToken(
                id: $second->token->id,
                name: 'Moved',
                userId: 'u-2',
                expiresAt: 1060,
                createdAt: $now,
                tokenHash: '',
                fingerprint: '',
            ));
            $u1Ids = array_map(static fn (ApiToken $token): string => $token->id, $store->listForUser('u-1'));
            $u2Ids = array_map(static fn (ApiToken $token): string => $token->id, $store->listForUser('u-2'));
            $now = 1060;
            $expiredRevoked = $store->revoke($second->token->id, 1060);
            $expiredFound = $store->findBySelector($second->token->id);
            $u2AfterExpired = $store->listForUser('u-2');

            return [$first, $touched, $ttl, $revokedCount, $afterRevokeAll, $second, $u1Ids, $u2Ids, $expiredRevoked, $expiredFound, $u2AfterExpired];
        });

        self::assertInstanceOf(ApiToken::class, $result[1]);
        self::assertSame(1010, $result[1]->lastUsedAt);
        self::assertSame(['posts.read'], $result[1]->permissions);
        self::assertSame(['env' => 'ci'], $result[1]->metadata);
        self::assertGreaterThan(0, $result[2]);
        self::assertLessThanOrEqual(50, $result[2]);
        self::assertSame(1, $result[3]);
        self::assertSame(1020, $result[4]?->revokedAt);
        self::assertContains($result[0]->token->id, $result[6]);
        self::assertNotContains($result[5]->token->id, $result[6]);
        self::assertContains($result[5]->token->id, $result[7]);
        self::assertNotNull($result[8]);
        self::assertSame(1060, $result[8]->revokedAt);
        self::assertSame('u-2', $result[8]->userId);
        self::assertNull($result[9]);
        self::assertSame([], $result[10]);
    }

    private function clock(mixed &$now): \Closure
    {
        return static function () use (&$now): int {
            return (int) $now;
        };
    }
}
