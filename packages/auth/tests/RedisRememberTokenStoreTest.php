<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Auth\RedisRememberTokenStore;
use Renesans\Auth\RememberToken;
use Renesans\Redis\Tests\RedisTestCase;

final class RedisRememberTokenStoreTest extends RedisTestCase
{
    private string $prefix = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'renesans:auth:remember:test:' . bin2hex(random_bytes(6)) . ':';
        $this->keyPrefix = $this->prefix;
    }

    #[Test]
    public function itSavesFindsRotatesAndDeletesTokensWithTtl(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisRememberTokenStore($client, $this->prefix, $this->clock($now));

        $result = $this->runInCoroutine(function () use ($store, $client): array {
            $store->save(new RememberToken('selector-1', 'user-1', hash('sha256', 'validator-1'), 1060));
            $found = $store->find('selector-1');
            $ttl = $client->ttl($this->prefix . 'token:selector-1');
            $store->save(new RememberToken('selector-1', 'user-1', hash('sha256', 'validator-2'), 1100));
            $rotated = $store->find('selector-1');
            $store->delete('selector-1');
            $afterDelete = $store->find('selector-1');

            return [$found, $ttl, $rotated, $afterDelete];
        });

        self::assertInstanceOf(RememberToken::class, $result[0]);
        self::assertSame('user-1', $result[0]->getUserId());
        self::assertSame(hash('sha256', 'validator-1'), $result[0]->getValidatorHash());
        self::assertSame(1060, $result[0]->getExpiresAt());
        self::assertGreaterThan(0, $result[1]);
        self::assertLessThanOrEqual(60, $result[1]);
        self::assertInstanceOf(RememberToken::class, $result[2]);
        self::assertSame(hash('sha256', 'validator-2'), $result[2]->getValidatorHash());
        self::assertNull($result[3]);
    }

    #[Test]
    public function itConsumesAtomicallyAndDetectsReplay(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisRememberTokenStore($client, $this->prefix, $this->clock($now));

        $result = $this->runInCoroutine(function () use ($store, $client): array {
            $store->save(new RememberToken('consume-1', 'user-1', hash('sha256', 'validator'), 1060));
            $mismatch = $store->consume('consume-1', hash('sha256', 'wrong'), 1000);
            $first = $store->consume('consume-1', hash('sha256', 'validator'), 1000);
            $second = $store->consume('consume-1', hash('sha256', 'validator'), 1000);
            $tokenExists = $client->exists($this->prefix . 'token:consume-1');

            return [$mismatch, $first, $second, $tokenExists];
        });

        self::assertFalse($result[0]->isConsumed());
        self::assertTrue($result[1]->isConsumed());
        self::assertSame('user-1', $result[1]->token?->getUserId());
        self::assertTrue($result[2]->isReuse());
        self::assertSame('user-1', $result[2]->reusedUserId);
        self::assertSame(0, $result[3]);
    }

    #[Test]
    public function itDeletesAllTokensForUser(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisRememberTokenStore($client, $this->prefix, $this->clock($now));

        $result = $this->runInCoroutine(function () use ($store): array {
            $store->save(new RememberToken('sel-a', 'user-1', hash('sha256', 'a'), 1060));
            $store->save(new RememberToken('sel-b', 'user-1', hash('sha256', 'b'), 1060));
            $store->save(new RememberToken('sel-c', 'user-2', hash('sha256', 'c'), 1060));
            $store->deleteForUser('user-1');

            return [$store->find('sel-a'), $store->find('sel-b'), $store->find('sel-c')];
        });

        self::assertNull($result[0]);
        self::assertNull($result[1]);
        self::assertInstanceOf(RememberToken::class, $result[2]);
    }

    #[Test]
    public function itHonorsClockAndRemovesExpiredTokensOnFind(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisRememberTokenStore($client, $this->prefix, $this->clock($now));

        $this->runInCoroutine(function () use ($store): void {
            $store->save(new RememberToken('sel-exp', 'user-1', hash('sha256', 'v'), 1060));
        });

        $now = 1060;

        $result = $this->runInCoroutine(function () use ($store, $client): array {
            $found = $store->find('sel-exp');
            $exists = $client->exists($this->prefix . 'token:sel-exp');

            return [$found, $exists];
        });

        self::assertNull($result[0]);
        self::assertSame(0, $result[1]);
    }

    #[Test]
    public function itGarbageCollectsExpiredAndCorruptedEntries(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisRememberTokenStore($client, $this->prefix, $this->clock($now));

        $this->runInCoroutine(function () use ($store, $client): void {
            $store->save(new RememberToken('sel-exp', 'user-1', hash('sha256', 'v'), 1060));
            $store->save(new RememberToken('sel-active', 'user-2', hash('sha256', 'v'), 5000));
            $client->set($this->prefix . 'token:corrupt', 'garbage');
        });

        $now = 1060;

        $result = $this->runInCoroutine(function () use ($store, $client): array {
            $removed = $store->gc(1060);
            $active = $store->find('sel-active');
            $corruptExists = $client->exists($this->prefix . 'token:corrupt');
            $expiredExists = $client->exists($this->prefix . 'token:sel-exp');

            return [$removed, $active, $corruptExists, $expiredExists];
        });

        self::assertSame(2, $result[0]);
        self::assertInstanceOf(RememberToken::class, $result[1]);
        self::assertSame(0, $result[2]);
        self::assertSame(0, $result[3]);
    }

    #[Test]
    public function itIgnoresTokensWhoseTtlIsAlreadyExpiredAndRejectsEmptyPrefix(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisRememberTokenStore($client, $this->prefix, $this->clock($now));

        $result = $this->runInCoroutine(function () use ($store, $client): array {
            $store->save(new RememberToken('sel-old', 'user-1', hash('sha256', 'v'), 900));

            return [$store->find('sel-old'), $client->exists($this->prefix . 'token:sel-old')];
        });

        self::assertNull($result[0]);
        self::assertSame(0, $result[1]);

        $this->expectException(InvalidArgumentException::class);
        new RedisRememberTokenStore($client, '');
    }

    #[Test]
    public function itReassignsUserIndexWhenSelectorMovesAndCleansUpIndexOnDelete(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisRememberTokenStore($client, $this->prefix, $this->clock($now));

        $result = $this->runInCoroutine(function () use ($store): array {
            $store->save(new RememberToken('sel-move', 'user-1', hash('sha256', 'a'), 1060));
            $store->save(new RememberToken('sel-move', 'user-2', hash('sha256', 'b'), 1160));
            $store->deleteForUser('user-1');
            $stillThere = $store->find('sel-move');
            $store->deleteForUser('user-2');
            $afterDelete = $store->find('sel-move');

            return [$stillThere, $afterDelete];
        });

        self::assertInstanceOf(RememberToken::class, $result[0]);
        self::assertSame('user-2', $result[0]->getUserId());
        self::assertNull($result[1]);
    }

    private function clock(mixed &$now): \Closure
    {
        return static function () use (&$now): int {
            return (int) $now;
        };
    }
}
