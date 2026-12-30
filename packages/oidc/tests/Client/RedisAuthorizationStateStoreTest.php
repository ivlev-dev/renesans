<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Client;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Oidc\Client\OidcAuthorizationState;
use Renesans\Oidc\Client\RedisOidcAuthorizationStateStore;
use Renesans\Oidc\Tests\Support\RedisOidcTestCase;
use Renesans\Redis\RedisPoolOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

final class RedisAuthorizationStateStoreTest extends RedisOidcTestCase
{
    #[Test]
    public function roundtripConsumeIsOneTimeAndReplayIsRejected(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'state:';
        $store = new RedisOidcAuthorizationStateStore($client, $prefix, $this->clock(), allowPlaintext: true);
        $state = new OidcAuthorizationState(
            state: 'state-1',
            codeVerifier: 'verifier-1',
            redirectUri: 'https://client.example/callback',
            scopes: ['openid', 'profile'],
            nonce: 'nonce-1',
            createdAt: $this->now,
            expiresAt: $this->now + 600,
            maxAge: 120,
        );

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix, $state): array {
            $missing = $store->consume('unknown', $this->now);
            $store->save($state);
            $ttl = $client->ttl($prefix . 'state-1');
            $consumed = $store->consume('state-1', $this->now + 10);
            $replay = $store->consume('state-1', $this->now + 10);
            $exists = $client->exists($prefix . 'state-1');

            return [
                'missing' => $missing,
                'ttl' => $ttl,
                'consumed' => $consumed,
                'replay' => $replay,
                'exists' => $exists,
            ];
        });

        self::assertNull($result['missing']);
        self::assertIsInt($result['ttl']);
        self::assertGreaterThan(0, $result['ttl']);
        self::assertLessThanOrEqual(600, $result['ttl']);
        self::assertEquals($state, $result['consumed']);
        self::assertInstanceOf(OidcAuthorizationState::class, $result['consumed']);
        self::assertSame('verifier-1', $result['consumed']->codeVerifier);
        self::assertSame('nonce-1', $result['consumed']->nonce);
        self::assertSame(120, $result['consumed']->maxAge);
        self::assertNull($result['replay']);
        self::assertSame(0, $result['exists']);
    }

    #[Test]
    public function stateExpiresByClockAndCleanupRemovesExpiredAndCorruptedEntries(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'state:';
        $store = new RedisOidcAuthorizationStateStore($client, $prefix, $this->clock(), allowPlaintext: true);

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix): array {
            $store->save(new OidcAuthorizationState('expired', createdAt: $this->now, expiresAt: $this->now + 60));
            $this->now += 60;
            $expiredConsume = $store->consume('expired', $this->now);

            $store->save(new OidcAuthorizationState('old', createdAt: $this->now, expiresAt: $this->now + 10));
            $store->save(new OidcAuthorizationState('fresh', createdAt: $this->now, expiresAt: $this->now + 600));
            $this->now += 10;
            $client->set($prefix . 'corrupt', 'garbage');
            $removed = $store->cleanup($this->now);
            $fresh = $store->consume('fresh', $this->now);
            $corruptExists = $client->exists($prefix . 'corrupt');
            $old = $store->consume('old', $this->now);

            return [$expiredConsume, $removed, $fresh, $corruptExists, $old];
        });

        self::assertNull($result[0]);
        self::assertSame(2, $result[1]);
        self::assertInstanceOf(OidcAuthorizationState::class, $result[2]);
        self::assertSame('fresh', $result[2]->state);
        self::assertSame(0, $result[3]);
        self::assertNull($result[4]);
    }

    #[Test]
    public function concurrentConsumersAllowOnlyOneWinner(): void
    {
        $client = $this->createClient(null, new RedisPoolOptions(maxConnections: 16));
        $store = new RedisOidcAuthorizationStateStore($client, $this->redisPrefix . 'state:', $this->clock(), allowPlaintext: true);
        $state = new OidcAuthorizationState('concurrent', createdAt: $this->now, expiresAt: $this->now + 600);

        $result = $this->runInCoroutine(function () use ($store, $state): array {
            $store->save($state);
            $now = $this->now + 10;
            $futures = [];

            for ($index = 0; $index < 12; $index++) {
                $futures[] = async(static fn (): ?OidcAuthorizationState => $store->consume('concurrent', $now));
            }

            $consumed = 0;
            $rejected = 0;

            foreach ($futures as $future) {
                $value = await($future);

                if ($value !== null) {
                    $consumed++;
                } else {
                    $rejected++;
                }
            }

            return [$consumed, $rejected];
        });

        self::assertSame(1, $result[0]);
        self::assertSame(11, $result[1]);
    }

    #[Test]
    public function stateStoreFailsClosedWithoutKeyAndSupportsEncryptedRoundtrip(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'enc-state:';

        try {
            new RedisOidcAuthorizationStateStore($client, $prefix, $this->clock());
            self::fail('Expected fail-closed configuration error');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('allowPlaintext', $exception->getMessage());
        }

        $store = new RedisOidcAuthorizationStateStore($client, $prefix, $this->clock(), encryptionKey: 'state-encryption-key');
        $state = new OidcAuthorizationState(
            state: 'encrypted-state',
            codeVerifier: 'secret-verifier',
            redirectUri: 'https://client.example/callback',
            scopes: ['openid'],
            nonce: 'secret-nonce',
            createdAt: $this->now,
            expiresAt: $this->now + 600,
        );

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix, $state): array {
            $store->save($state);
            $raw = $client->get($prefix . 'encrypted-state');
            $peeked = $store->peek('encrypted-state', $this->now + 1);
            $consumed = $store->consume('encrypted-state', $this->now + 1);

            return [$raw, $peeked, $consumed];
        });

        self::assertIsString($result[0]);
        self::assertStringNotContainsString('secret-verifier', $result[0]);
        self::assertStringNotContainsString('secret-nonce', $result[0]);
        self::assertEquals($state, $result[1]);
        self::assertEquals($state, $result[2]);
    }

    #[Test]
    public function rejectsInvalidPrefixAndHandlesCorruptedPayload(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'state:';
        $store = new RedisOidcAuthorizationStateStore($client, $prefix, $this->clock(), allowPlaintext: true);

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix): array {
            $client->set($prefix . 'bad', 'not-json');

            return [$store->consume('bad', $this->now), $client->exists($prefix . 'bad')];
        });

        self::assertNull($result[0]);
        self::assertSame(0, $result[1]);

        $this->expectException(InvalidArgumentException::class);
        new RedisOidcAuthorizationStateStore($client, '  ');
    }
}
