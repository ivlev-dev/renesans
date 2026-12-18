<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Redis\RedisClient;
use Renesans\TwoFactor\RedisTwoFactorStore;
use Renesans\TwoFactor\Tests\Support\RedisTwoFactorTestCase;
use Renesans\TwoFactor\TwoFactorException;

final class RedisTwoFactorStoreTest extends RedisTwoFactorTestCase
{
    private function store(RedisClient $client, string $namespace = 'two_factor:', ?Closure $clock = null): RedisTwoFactorStore
    {
        return new RedisTwoFactorStore($client, $this->keyPrefix . $namespace, $clock);
    }

    #[Test]
    public function managesSecretsPendingStateAndEnabledFlag(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $now = 100;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = $this->store($client, 'a:', $clock);
            $other = $this->store($client, 'b:', $clock);

            self::assertNull($store->getSecret('user-1'));
            self::assertNull($store->getPendingSecret('user-1'));
            self::assertSame([], $store->getPendingRecoveryCodes('user-1'));
            self::assertFalse($store->isEnabled('user-1'));

            $secret = "\x00\xffraw-secret";
            $store->storeSecret('user-1', $secret);
            self::assertSame($secret, $store->getSecret('user-1'));
            self::assertFalse($store->isEnabled('user-1'));
            self::assertNull($other->getSecret('user-1'));

            $raw = $client->hget($this->keyPrefix . 'a:user-1', 'secret');
            self::assertNotNull($raw);
            self::assertSame(base64_encode($secret), $raw);
            self::assertSame($secret, base64_decode($raw, true));
            $fields = $client->hgetall($this->keyPrefix . 'a:user-1');
            self::assertSame('100', $fields['created_at'] ?? null);
            self::assertSame('100', $fields['updated_at'] ?? null);

            $now = 110;
            $store->enable('user-1');
            self::assertTrue($store->isEnabled('user-1'));
            $fields = $client->hgetall($this->keyPrefix . 'a:user-1');
            self::assertSame('1', $fields['enabled'] ?? null);
            self::assertSame('110', $fields['enabled_at'] ?? null);
            self::assertSame('110', $fields['updated_at'] ?? null);
            self::assertSame('100', $fields['created_at'] ?? null);

            $store->disable('user-1');
            self::assertFalse($store->isEnabled('user-1'));
            self::assertSame($secret, $store->getSecret('user-1'));
            self::assertNull($client->hget($this->keyPrefix . 'a:user-1', 'enabled'));

            $store->storePendingSecret('user-1', 'pending-bytes');
            self::assertSame('pending-bytes', $store->getPendingSecret('user-1'));
            self::assertSame(base64_encode('pending-bytes'), $client->hget($this->keyPrefix . 'a:user-1', 'pending_secret'));
            $store->clearPendingSecret('user-1');
            self::assertNull($store->getPendingSecret('user-1'));

            $store->storePendingRecoveryCodes('user-1', ['h1', 'h2']);
            self::assertSame(['h1', 'h2'], $store->getPendingRecoveryCodes('user-1'));
            self::assertSame('["h1","h2"]', $client->hget($this->keyPrefix . 'a:user-1', 'pending_recovery_codes'));
            $store->storePendingRecoveryCodes('user-1', []);
            self::assertSame([], $store->getPendingRecoveryCodes('user-1'));

            $store->storePendingRecoveryCodes('user-1', ['h3']);
            $store->enable('user-1');
            $store->delete('user-1');
            self::assertNull($store->getSecret('user-1'));
            self::assertNull($store->getPendingSecret('user-1'));
            self::assertSame([], $store->getPendingRecoveryCodes('user-1'));
            self::assertFalse($store->isEnabled('user-1'));
            self::assertSame(0, $client->exists($this->keyPrefix . 'a:user-1'));
        });
    }

    #[Test]
    public function rejectsEnablingWithoutSecretAndCorruptedData(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $store = $this->store($client);

            try {
                $store->enable('user-1');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            $client->hset($this->keyPrefix . 'two_factor:user-2', ['secret' => 'not-base64!']);
            try {
                $store->getSecret('user-2');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            $client->hset($this->keyPrefix . 'two_factor:user-3', ['pending_secret' => '!!!']);
            try {
                $store->getPendingSecret('user-3');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            $client->hset($this->keyPrefix . 'two_factor:user-4', ['pending_recovery_codes' => '{invalid']);
            try {
                $store->getPendingRecoveryCodes('user-4');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            $client->hset($this->keyPrefix . 'two_factor:user-5', ['pending_recovery_codes' => '{"a":"b"}']);
            try {
                $store->getPendingRecoveryCodes('user-5');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function fastPathsPreserveTimestampsAndEnabledSecretLookup(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $now = 100;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = $this->store($client, 'fast:', $clock);
            $key = $this->keyPrefix . 'fast:user-1';

            $store->storeSecret('user-1', 'first');
            $now = 150;
            $store->storeSecret('user-1', 'second');
            $fields = $client->hgetall($key);
            self::assertSame('100', $fields['created_at'] ?? null);
            self::assertSame('150', $fields['updated_at'] ?? null);
            self::assertSame('second', $store->getSecret('user-1'));
            self::assertNull($store->getEnabledSecret('user-1'));

            $store->enable('user-1');
            self::assertSame('second', $store->getEnabledSecret('user-1'));
            $store->disable('user-1');
            self::assertNull($store->getEnabledSecret('user-1'));

            $store->storePendingSecret('user-1', 'pending');
            $now = 160;
            $store->clearPendingSecret('user-1');
            self::assertNull($store->getPendingSecret('user-1'));
            self::assertSame('160', $client->hget($key, 'updated_at'));

            $store->storePendingRecoveryCodes('user-1', ['h1']);
            $now = 170;
            $store->clearPendingRecoveryCodes('user-1');
            self::assertSame([], $store->getPendingRecoveryCodes('user-1'));
            self::assertSame('170', $client->hget($key, 'updated_at'));

            $client->hset($this->keyPrefix . 'fast:corrupted', [
                'secret' => 'not-base64!',
                'enabled' => '1',
            ]);

            try {
                $store->getEnabledSecret('corrupted');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            $client->hset($this->keyPrefix . 'fast:disabled-corrupted', [
                'secret' => 'not-base64!',
                'enabled' => '0',
            ]);
            self::assertNull($store->getEnabledSecret('disabled-corrupted'));

            $client->hset($this->keyPrefix . 'fast:enabled-missing-secret', ['enabled' => '1']);
            self::assertNull($store->getEnabledSecret('enabled-missing-secret'));

            foreach (['["ok",""]', '[1,2]', '["ok",null]', '[["nested"]]'] as $index => $payload) {
                $userId = 'bad-pending-' . $index;
                $client->hset($this->keyPrefix . 'fast:' . $userId, ['pending_recovery_codes' => $payload]);

                try {
                    $store->getPendingRecoveryCodes($userId);
                    self::fail('Expected TwoFactorException');
                } catch (TwoFactorException) {
                    $this->addToAssertionCount(1);
                }
            }
        });
    }

    #[Test]
    public function validatesUserIdsSecretsHashesAndPrefix(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $store = $this->store($client);

            foreach (
                [
                    static fn () => $store->getSecret(''),
                    static fn () => $store->getSecret("bad\0"),
                    static fn () => $store->storeSecret('', 'secret'),
                    static fn () => $store->storeSecret('user', ''),
                    static fn () => $store->storePendingSecret('user', ''),
                    static fn () => $store->clearPendingSecret(''),
                    static fn () => $store->storePendingRecoveryCodes('', ['h']),
                    static fn () => $store->getPendingRecoveryCodes(''),
                    static fn () => $store->clearPendingRecoveryCodes(''),
                    static fn () => $store->enable(''),
                    static fn () => $store->disable(''),
                    static fn () => $store->isEnabled(''),
                    static fn () => $store->delete(''),
                    static fn () => new RedisTwoFactorStore($client, ''),
                    static fn () => new RedisTwoFactorStore($client, "bad\0"),
                ] as $operation
            ) {
                try {
                    $operation();
                    self::fail('Expected InvalidArgumentException');
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }

            try {
                /** @phpstan-ignore-next-line */
                $store->storePendingRecoveryCodes('user', ['key' => 'h']);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                /** @phpstan-ignore-next-line */
                $store->storePendingRecoveryCodes('user', ['']);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });
    }
}
