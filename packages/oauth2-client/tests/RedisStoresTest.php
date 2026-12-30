<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\OAuth2\Client\AuthorizationState;
use Renesans\OAuth2\Client\OAuth2Token;
use Renesans\OAuth2\Client\RedisAuthorizationStateStore;
use Renesans\OAuth2\Client\RedisTokenStore;
use Renesans\Redis\RedisPoolOptions;
use Renesans\Redis\Tests\RedisTestCase;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

final class RedisStoresTest extends RedisTestCase
{
    private string $testPrefix = '';

    private int $now = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testPrefix = 'renesans:oauth2:client:test:' . bin2hex(random_bytes(6)) . ':';
        $this->keyPrefix = $this->testPrefix;
        $this->now = 1000;
    }

    #[Test]
    public function stateStoreRoundtripConsumeIsOneTimeAndReplayIsRejected(): void
    {
        $client = $this->createClient();
        $prefix = $this->testPrefix . 'state:';
        $store = new RedisAuthorizationStateStore($client, $prefix, $this->clock(), allowPlaintext: true);
        $state = new AuthorizationState(
            'state-1',
            'verifier-1',
            'https://app.example.com/callback',
            ['openid', 'profile'],
            'nonce-1',
            1000,
            1600,
        );

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix, $state): array {
            $missing = $store->consume('unknown', 1000);
            $store->save($state);
            $ttl = $client->ttl($prefix . 'state-1');
            $consumed = $store->consume('state-1', 1050);
            $replay = $store->consume('state-1', 1050);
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
        self::assertNull($result['replay']);
        self::assertSame(0, $result['exists']);
    }

    #[Test]
    public function stateStoreExpiresByStateExpiryAndConfiguredTtl(): void
    {
        $client = $this->createClient();
        $store = new RedisAuthorizationStateStore($client, $this->testPrefix . 'state:', $this->clock(), allowPlaintext: true);
        $ttlStore = new RedisAuthorizationStateStore($client, $this->testPrefix . 'ttl:', $this->clock(), 50, allowPlaintext: true);

        $result = $this->runInCoroutine(function () use ($store, $ttlStore): array {
            $store->save(new AuthorizationState('by-expiry', createdAt: 1000, expiresAt: 1060));
            $expired = $store->consume('by-expiry', 1060);

            $ttlStore->save(new AuthorizationState('ttl-state', createdAt: 1000, expiresAt: 5000));
            $ttlExpired = $ttlStore->consume('ttl-state', 1050);

            return [$expired, $ttlExpired];
        });

        self::assertNull($result[0]);
        self::assertNull($result[1]);
    }

    #[Test]
    public function stateStoreCleanupRemovesExpiredAndCorruptedEntries(): void
    {
        $client = $this->createClient();
        $prefix = $this->testPrefix . 'state:';
        $store = new RedisAuthorizationStateStore($client, $prefix, $this->clock(), allowPlaintext: true);

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix): array {
            $store->save(new AuthorizationState('old', createdAt: 1000, expiresAt: 1100));
            $this->now = 1100;
            $store->save(new AuthorizationState('fresh', createdAt: 1100, expiresAt: 1900));
            $client->set($prefix . 'corrupt', 'garbage');
            $removed = $store->cleanup(1100);
            $fresh = $store->consume('fresh', 1100);
            $corruptExists = $client->exists($prefix . 'corrupt');
            $old = $store->consume('old', 1100);

            return [$removed, $fresh, $corruptExists, $old];
        });

        self::assertSame(2, $result[0]);
        self::assertInstanceOf(AuthorizationState::class, $result[1]);
        self::assertSame('fresh', $result[1]->state);
        self::assertSame(0, $result[2]);
        self::assertNull($result[3]);
    }

    #[Test]
    public function stateStoreConcurrentConsumersAllowOnlyOneWinner(): void
    {
        $client = $this->createClient(null, new RedisPoolOptions(maxConnections: 16));
        $store = new RedisAuthorizationStateStore($client, $this->testPrefix . 'state:', $this->clock(), allowPlaintext: true);
        $state = new AuthorizationState('concurrent', createdAt: 1000, expiresAt: 1600);

        $result = $this->runInCoroutine(function () use ($store, $state): array {
            $store->save($state);
            $futures = [];

            for ($index = 0; $index < 12; $index++) {
                $futures[] = async(static fn (): ?AuthorizationState => $store->consume('concurrent', 1050));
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
    public function stateStoreRejectsInvalidConfigurationAndCorruptedPayload(): void
    {
        $client = $this->createClient();
        $prefix = $this->testPrefix . 'state:';
        $store = new RedisAuthorizationStateStore($client, $prefix, $this->clock(), allowPlaintext: true);

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix): array {
            $client->set($prefix . 'bad', 'not-json');

            return [$store->consume('bad', 100), $client->exists($prefix . 'bad')];
        });

        self::assertNull($result[0]);
        self::assertSame(0, $result[1]);

        try {
            new RedisAuthorizationStateStore($client, '   ');
            self::fail('Expected invalid prefix');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new RedisAuthorizationStateStore($client, $prefix, null, 0);
            self::fail('Expected invalid TTL');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function tokenStoreRoundtripsDefaultAndCustomKeys(): void
    {
        $client = $this->createClient();
        $prefix = $this->testPrefix . 'token:';
        $store = new RedisTokenStore($client, $prefix, $this->clock(), allowPlaintext: true);
        $token = new OAuth2Token(
            'access-1',
            'Bearer',
            'refresh-1',
            5000,
            ['openid', 'profile'],
            ['access_token' => 'access-1', 'expires_in' => 3600, 'nested' => ['a' => 1]],
        );
        $custom = new OAuth2Token('access-2', 'mac', null, 1060, ['api:read']);

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix, $token, $custom): array {
            $missing = $store->get();
            $store->save($token);
            $saved = $store->get();
            $hasDefault = $store->has();
            $ttlDefault = $client->ttl($prefix . 'default');
            $store->save($custom, 'user:42');
            $customStored = $store->get('user:42');
            $defaultStill = $store->get('default');
            $ttlCustom = $client->ttl($prefix . 'user:42');
            $store->clear('user:42');
            $missingCustom = $store->get('user:42');
            $hasCustom = $store->has('user:42');
            $store->clear();
            $clearedDefault = $store->get();

            return [
                'missing' => $missing,
                'saved' => $saved,
                'hasDefault' => $hasDefault,
                'ttlDefault' => $ttlDefault,
                'customStored' => $customStored,
                'defaultStill' => $defaultStill,
                'ttlCustom' => $ttlCustom,
                'missingCustom' => $missingCustom,
                'hasCustom' => $hasCustom,
                'clearedDefault' => $clearedDefault,
            ];
        });

        self::assertNull($result['missing']);
        self::assertEquals($token, $result['saved']);
        self::assertSame(['access_token' => 'access-1', 'expires_in' => 3600, 'nested' => ['a' => 1]], $result['saved']?->rawResponse);
        self::assertTrue($result['hasDefault']);
        self::assertIsInt($result['ttlDefault']);
        self::assertGreaterThan(0, $result['ttlDefault']);
        self::assertLessThanOrEqual(2592000, $result['ttlDefault']);
        self::assertEquals($custom, $result['customStored']);
        self::assertEquals($token, $result['defaultStill']);
        self::assertIsInt($result['ttlCustom']);
        self::assertGreaterThan(0, $result['ttlCustom']);
        self::assertLessThanOrEqual(60, $result['ttlCustom']);
        self::assertNull($result['missingCustom']);
        self::assertFalse($result['hasCustom']);
        self::assertNull($result['clearedDefault']);
    }

    #[Test]
    public function tokenStoreExpiresAccessOnlyTokenButKeepsRefreshToken(): void
    {
        $client = $this->createClient();
        $store = new RedisTokenStore($client, $this->testPrefix . 'token:', $this->clock(), allowPlaintext: true);
        $accessOnly = new OAuth2Token('access-only', expiresAt: 1001);
        $refreshable = new OAuth2Token('access-refresh', refreshToken: 'refresh-1', expiresAt: 1001);

        $result = $this->runInCoroutine(function () use ($store, $client, $accessOnly, $refreshable): array {
            $store->save($accessOnly, 'access');
            $store->save($refreshable, 'refresh');
            $ttlAccess = $client->ttl($this->testPrefix . 'token:access');
            $ttlRefresh = $client->ttl($this->testPrefix . 'token:refresh');
            \usleep(1_100_000);
            $accessAfter = $store->get('access');
            $refreshAfter = $store->get('refresh');
            $refreshHas = $store->has('refresh');

            return [$ttlAccess, $ttlRefresh, $accessAfter, $refreshAfter, $refreshHas];
        });

        self::assertIsInt($result[0]);
        self::assertGreaterThan(0, $result[0]);
        self::assertLessThanOrEqual(1, $result[0]);
        self::assertIsInt($result[1]);
        self::assertGreaterThan(0, $result[1]);
        self::assertLessThanOrEqual(2592000, $result[1]);
        self::assertNull($result[2]);
        self::assertEquals($refreshable, $result[3]);
        self::assertInstanceOf(OAuth2Token::class, $result[3]);
        self::assertTrue($result[3]->isExpired(2000));
        self::assertSame('refresh-1', $result[3]->refreshToken);
        self::assertTrue($result[4]);
    }

    #[Test]
    public function tokenStoreSkipsExpiredTokenWithoutRefreshAndRemovesCorruptedPayload(): void
    {
        $client = $this->createClient();
        $prefix = $this->testPrefix . 'token:';
        $store = new RedisTokenStore($client, $prefix, $this->clock(), allowPlaintext: true);

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix): array {
            $store->save(new OAuth2Token('expired', expiresAt: 1000));
            $expired = $store->get();
            $client->set($prefix . 'default', 'garbage');
            $corrupt = $store->get();
            $existsAfter = $client->exists($prefix . 'default');

            return [$expired, $corrupt, $existsAfter];
        });

        self::assertNull($result[0]);
        self::assertNull($result[1]);
        self::assertSame(0, $result[2]);
    }

    #[Test]
    public function redisStoresFailClosedWithoutEncryptionKeyOrExplicitOptIn(): void
    {
        $client = $this->createClient();
        $clock = $this->clock();
        $prefix = $this->testPrefix . 'failclosed:';

        foreach ([
            static fn (): object => new RedisTokenStore($client, $prefix, $clock),
            static fn (): object => new RedisAuthorizationStateStore($client, $prefix, $clock),
        ] as $factory) {
            try {
                $factory();
                self::fail('Expected fail-closed configuration error');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('allowPlaintext', $exception->getMessage());
            }
        }

        try {
            new RedisTokenStore($client, $prefix, $clock, encryptionKey: '');
            self::fail('Expected empty encryption key rejection');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('must not be empty', $exception->getMessage());
        }
    }

    #[Test]
    public function encryptedStoresProtectTokensAndStateAndRefreshTokensHaveTtl(): void
    {
        $client = $this->createClient();
        $tokenPrefix = $this->testPrefix . 'enc-token:';
        $statePrefix = $this->testPrefix . 'enc-state:';
        $tokenStore = new RedisTokenStore($client, $tokenPrefix, $this->clock(), 600, 'secret-encryption-key');
        $stateStore = new RedisAuthorizationStateStore($client, $statePrefix, $this->clock(), 600, 'secret-encryption-key');
        $token = new OAuth2Token('secret-access', 'Bearer', 'secret-refresh', 5000, ['openid']);
        $state = new AuthorizationState('state-enc', 'secret-verifier', 'https://app.example.com/cb', ['openid'], 'secret-nonce', 1000, 1600);

        $result = $this->runInCoroutine(function () use ($tokenStore, $stateStore, $client, $tokenPrefix, $statePrefix, $token, $state): array {
            $tokenStore->save($token);
            $stateStore->save($state);
            $rawToken = $client->get($tokenPrefix . 'default');
            $rawState = $client->get($statePrefix . 'state-enc');
            $ttl = $client->ttl($tokenPrefix . 'default');
            $loadedToken = $tokenStore->get();
            $loadedState = $stateStore->consume('state-enc', 1050);

            return [$rawToken, $rawState, $ttl, $loadedToken, $loadedState];
        });

        self::assertIsString($result[0]);
        self::assertStringNotContainsString('secret-access', $result[0]);
        self::assertStringNotContainsString('secret-refresh', $result[0]);
        self::assertIsString($result[1]);
        self::assertStringNotContainsString('secret-verifier', $result[1]);
        self::assertIsInt($result[2]);
        self::assertGreaterThan(0, $result[2]);
        self::assertLessThanOrEqual(2592000, $result[2]);
        self::assertEquals($token, $result[3]);
        self::assertEquals($state, $result[4]);

        $wrongKeyTokenStore = new RedisTokenStore($client, $tokenPrefix, $this->clock(), 600, 'wrong-key');
        $corruptToken = $this->runInCoroutine(function () use ($wrongKeyTokenStore): ?OAuth2Token {
            return $wrongKeyTokenStore->get();
        });
        self::assertNull($corruptToken);

        $injected = $this->runInCoroutine(function () use ($client, $tokenPrefix, $tokenStore): ?OAuth2Token {
            $client->set($tokenPrefix . 'injected', json_encode([
                'access_token' => 'injected-access',
                'token_type' => 'Bearer',
                'refresh_token' => null,
                'expires_at' => null,
                'scopes' => [],
                'raw_response' => null,
            ], JSON_THROW_ON_ERROR));

            return $tokenStore->get('injected');
        });
        self::assertNull($injected);
    }

    #[Test]
    public function tokenStoreRejectsEmptyKeyAndInvalidPrefix(): void
    {
        $client = $this->createClient();
        $store = new RedisTokenStore($client, $this->testPrefix . 'token:', allowPlaintext: true);

        try {
            $this->runInCoroutine(function () use ($store): void {
                $store->save(new OAuth2Token('access'), ' ');
            });
            self::fail('Expected empty key rejection');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new RedisTokenStore($client, '');
            self::fail('Expected invalid prefix');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    private function clock(): Closure
    {
        return function (): int {
            return $this->now;
        };
    }

    #[Test]
    public function tokenStoreCacheReflectsOverwritesAndExternalChanges(): void
    {
        $client = $this->createClient();
        $prefix = $this->testPrefix . 'token:';
        $store = new RedisTokenStore($client, $prefix, $this->clock(), allowPlaintext: true);
        $first = new OAuth2Token('access-1', 'Bearer', null, 5000, ['openid']);
        $second = new OAuth2Token('access-2', 'Bearer', null, 5000, ['profile']);

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix, $first, $second): array {
            $store->save($first);
            $loadedFirst = $store->get();
            $store->save($second);
            $loadedSecond = $store->get();

            $client->set($prefix . 'default', json_encode([
                'access_token' => 'external-3',
                'token_type' => 'Bearer',
                'refresh_token' => null,
                'expires_at' => null,
                'scopes' => ['api:read'],
                'raw_response' => null,
            ], JSON_THROW_ON_ERROR));
            $loadedExternal = $store->get();

            $client->set($prefix . 'default', 'garbage');
            $corrupt = $store->get();
            $existsAfterCorrupt = $client->exists($prefix . 'default');

            return [$loadedFirst, $loadedSecond, $loadedExternal, $corrupt, $existsAfterCorrupt];
        });

        self::assertInstanceOf(OAuth2Token::class, $result[0]);
        self::assertInstanceOf(OAuth2Token::class, $result[1]);
        self::assertInstanceOf(OAuth2Token::class, $result[2]);
        self::assertSame('access-1', $result[0]->accessToken);
        self::assertSame('access-2', $result[1]->accessToken);
        self::assertSame('external-3', $result[2]->accessToken);
        self::assertSame(['api:read'], $result[2]->scopes);
        self::assertNull($result[3]);
        self::assertSame(0, $result[4]);
    }

    #[Test]
    public function stateStoreBatchedCleanupRemovesMixedEntriesAndKeepsFresh(): void
    {
        $client = $this->createClient();
        $prefix = $this->testPrefix . 'state:';
        $store = new RedisAuthorizationStateStore($client, $prefix, $this->clock(), allowPlaintext: true);

        $result = $this->runInCoroutine(function () use ($store, $client, $prefix): array {
            $store->save(new AuthorizationState('expired-a', createdAt: 1000, expiresAt: 1050));
            $store->save(new AuthorizationState('expired-b', createdAt: 1000, expiresAt: 1050));
            $store->save(new AuthorizationState('fresh', createdAt: 1050, expiresAt: 1500));
            $client->set($prefix . 'corrupt-a', 'garbage');
            $client->set($prefix . 'corrupt-b', '{}');
            $removed = $store->cleanup(1100);

            return [
                'removed' => $removed,
                'expiredA' => $store->consume('expired-a', 1100),
                'expiredB' => $store->consume('expired-b', 1100),
                'corruptA' => $client->exists($prefix . 'corrupt-a'),
                'corruptB' => $client->exists($prefix . 'corrupt-b'),
                'fresh' => $store->consume('fresh', 1100),
            ];
        });

        self::assertSame(4, $result['removed']);
        self::assertNull($result['expiredA']);
        self::assertNull($result['expiredB']);
        self::assertSame(0, $result['corruptA']);
        self::assertSame(0, $result['corruptB']);
        self::assertSame('fresh', $result['fresh']?->state);
    }
}
