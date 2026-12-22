<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Renesans\OAuth2\Client\AuthorizationState;
use Renesans\OAuth2\Client\InMemoryAuthorizationStateStore;
use Renesans\OAuth2\Client\InMemoryTokenStore;
use Renesans\OAuth2\Client\OAuth2Token;

final class StoresTest extends TestCase
{
    public function testStateStoreConsumeIsOneTime(): void
    {
        $store = new InMemoryAuthorizationStateStore();
        $state = new AuthorizationState('s1', 'verifier', 'https://app/cb', ['openid'], 'nonce', 100, 700);
        $store->save($state);

        $consumed = $store->consume('s1', 150);
        self::assertSame($state, $consumed);
        self::assertNull($store->consume('s1', 150));
    }

    public function testStateStoreReturnsNullForUnknownState(): void
    {
        $store = new InMemoryAuthorizationStateStore();

        self::assertNull($store->consume('missing', 100));
    }

    public function testStateStoreExpiresByStateExpiresAt(): void
    {
        $store = new InMemoryAuthorizationStateStore();
        $store->save(new AuthorizationState('s1', createdAt: 100, expiresAt: 200));

        self::assertNull($store->consume('s1', 200));
    }

    public function testStateStoreExpiresByTtl(): void
    {
        $store = new InMemoryAuthorizationStateStore(ttl: 50);
        $store->save(new AuthorizationState('s1', createdAt: 100, expiresAt: 1000));

        self::assertNull($store->consume('s1', 150));
    }

    public function testStateStoreCleanupRemovesOnlyExpired(): void
    {
        $store = new InMemoryAuthorizationStateStore();
        $store->save(new AuthorizationState('old', createdAt: 100, expiresAt: 200));
        $store->save(new AuthorizationState('fresh', createdAt: 300, expiresAt: 900));

        self::assertSame(1, $store->cleanup(300));
        self::assertSame(1, $store->count(300));
        self::assertNotNull($store->consume('fresh', 300));
        self::assertNull($store->consume('old', 300));
    }

    public function testStateStoreRejectsInvalidTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InMemoryAuthorizationStateStore(0);
    }

    public function testAuthorizationStateDefaultsAndExpiry(): void
    {
        $state = new AuthorizationState('s1', createdAt: 500);

        self::assertSame(500, $state->createdAt);
        self::assertSame(1100, $state->expiresAt);
        self::assertFalse($state->isExpired(1099));
        self::assertTrue($state->isExpired(1100));
        self::assertTrue($state->isExpired(1090, 10));
    }

    public function testAuthorizationStateRejectsEmptyState(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AuthorizationState(' ');
    }

    public function testTokenStoreStoresAndClears(): void
    {
        $store = new InMemoryTokenStore();
        $token = new OAuth2Token('access', expiresAt: 100);

        self::assertNull($store->get());
        $store->save($token);
        self::assertSame($token, $store->get());
        self::assertTrue($store->has());
        self::assertSame($token, $store->get('default'));

        $store->save(new OAuth2Token('other'), 'custom');
        self::assertSame('other', $store->get('custom')?->accessToken);
        self::assertSame($token, $store->get());

        $store->clear('custom');
        self::assertNull($store->get('custom'));
        $store->clear();
        self::assertNull($store->get());
    }

    public function testTokenStoreReturnsExpiredTokenForRefresh(): void
    {
        $store = new InMemoryTokenStore();
        $token = new OAuth2Token('access', refreshToken: 'ref', expiresAt: 1);
        $store->save($token);

        $loaded = $store->get();
        self::assertNotNull($loaded);
        self::assertSame($token, $loaded);
        self::assertTrue($loaded->isExpired(100));
    }

    public function testTokenStoreRejectsEmptyKeyOnSave(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new InMemoryTokenStore())->save(new OAuth2Token('access'), ' ');
    }
}
