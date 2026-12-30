<?php

declare(strict_types=1);

namespace Renesans\Session\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\Tests\RedisTestCase;
use Renesans\Session\InvalidSessionException;
use Renesans\Session\RedisSessionStore;
use Renesans\Session\SessionCodec;
use Renesans\Session\SessionStoreException;

final class RedisSessionStoreTest extends RedisTestCase
{
    private string $sessionPrefix = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessionPrefix = 'renesans:session:test:' . bin2hex(random_bytes(6)) . ':';
        $this->keyPrefix = $this->sessionPrefix;
    }

    #[Test]
    public function itStoresReadsOverwritesAndDestroysSessions(): void
    {
        $client = $this->createClient();
        $store = new RedisSessionStore($client, $this->sessionPrefix, $this->clock($now));
        $now = 1000;
        $id = bin2hex(random_bytes(16));

        $result = $this->runInCoroutine(function () use ($store, $client, $id): array {
            $missing = $store->read($id);
            $store->write($id, ['user' => 42, 'nested' => ['a' => 1]], 60);
            $read = $store->read($id);
            $ttl = $client->ttl($this->sessionPrefix . $id);
            $store->write($id, ['user' => 43], 60);
            $overwritten = $store->read($id);
            $store->destroy($id);
            $afterDestroy = $store->read($id);

            return [
                'missing' => $missing,
                'read' => $read,
                'ttl' => $ttl,
                'overwritten' => $overwritten,
                'afterDestroy' => $afterDestroy,
            ];
        });

        self::assertNull($result['missing']);
        self::assertSame(['user' => 42, 'nested' => ['a' => 1]], $result['read']);
        self::assertGreaterThan(0, $result['ttl']);
        self::assertLessThanOrEqual(60, $result['ttl']);
        self::assertSame(['user' => 43], $result['overwritten']);
        self::assertNull($result['afterDestroy']);
    }

    #[Test]
    public function itDestroysAllSessionsForUser(): void
    {
        $client = $this->createClient();
        $store = new RedisSessionStore($client, $this->sessionPrefix, $this->clock($now));
        $otherStore = new RedisSessionStore($client, $this->sessionPrefix . 'other:', $this->clock($now));
        $now = 1000;
        $ids = [
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
        ];

        $result = $this->runInCoroutine(function () use ($store, $otherStore, $ids): array {
            $store->write($ids[0], ['data' => ['auth.user_id' => 'u-1']], 60);
            $store->write($ids[1], ['data' => ['auth.user_id' => 'u-1']], 60);
            $store->write($ids[2], ['data' => ['auth.user_id' => 'u-2']], 60);
            $store->write($ids[3], ['data' => ['user' => 'u-1']], 60);
            $otherStore->write($ids[0], ['data' => ['auth.user_id' => 'u-1']], 60);

            $removed = $store->destroyForUser('u-1', 'auth.user_id');
            $remaining = $store->read($ids[2]);
            $custom = $store->read($ids[3]);
            $customRemoved = $store->destroyForUser('u-1', 'user');
            $other = $otherStore->read($ids[0]);

            return [$removed, $remaining, $custom, $customRemoved, $other, $store->destroyForUser('')];
        });

        self::assertSame(2, $result[0]);
        self::assertSame(['data' => ['auth.user_id' => 'u-2']], $result[1]);
        self::assertSame(['data' => ['user' => 'u-1']], $result[2]);
        self::assertSame(1, $result[3]);
        self::assertSame(['data' => ['auth.user_id' => 'u-1']], $result[4]);
        self::assertSame(0, $result[5]);
    }

    #[Test]
    public function itRejectsInvalidInputs(): void
    {
        $client = $this->createClient();
        $store = new RedisSessionStore($client, $this->sessionPrefix, $this->clock($now));
        $now = 1000;

        $this->runInCoroutine(function () use ($store): void {
            self::assertNull($store->read('../bad'));
        });

        $this->expectException(InvalidSessionException::class);

        try {
            $this->runInCoroutine(function () use ($store): void {
                $store->write('../bad', ['a' => 1], 60);
            });
        } catch (SessionStoreException $error) {
            throw $error;
        }
    }

    #[Test]
    public function itRejectsInvalidTtlAndUnserializableData(): void
    {
        $client = $this->createClient();
        $store = new RedisSessionStore($client, $this->sessionPrefix, $this->clock($now));
        $now = 1000;

        try {
            $this->runInCoroutine(function () use ($store): void {
                $store->write('valid-id', ['a' => 1], 0);
            });
            self::fail('Expected invalid ttl exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->runInCoroutine(function () use ($store): void {
                $store->write('valid-id', ['object' => new \stdClass()], 60);
            });
            self::fail('Expected store exception');
        } catch (SessionStoreException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->runInCoroutine(function () use ($store): void {
                $store->gc(-1);
            });
            self::fail('Expected invalid gc exception');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itTouchesTtlAndActivityWithoutReplacingPayload(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisSessionStore($client, $this->sessionPrefix, $this->clock($now));
        $id = bin2hex(random_bytes(16));

        $result = $this->runInCoroutine(function () use ($store, $client, $id): array {
            $store->write($id, ['user' => 42, 'lastActivityAt' => 1000], 60);
            $before = $client->get($this->sessionPrefix . $id);
            $touchedMissing = $store->touch('missing-session', 60, 1100);
            $touched = $store->touch($id, 120, 1100);
            $after = $client->get($this->sessionPrefix . $id);
            $ttl = $client->ttl($this->sessionPrefix . $id);
            $read = $store->read($id);

            return [
                'before' => $before,
                'after' => $after,
                'touchedMissing' => $touchedMissing,
                'touched' => $touched,
                'ttl' => $ttl,
                'read' => $read,
            ];
        });

        self::assertIsString($result['before']);
        self::assertIsString($result['after']);
        self::assertFalse($result['touchedMissing']);
        self::assertTrue($result['touched']);
        self::assertSame(['user' => 42, 'lastActivityAt' => 1100], $result['read']);
        self::assertGreaterThan(0, $result['ttl']);
        self::assertLessThanOrEqual(120, $result['ttl']);
        self::assertNotSame(
            substr($result['before'], 0, SessionCodec::ENVELOPE_HEADER_LENGTH),
            substr($result['after'], 0, SessionCodec::ENVELOPE_HEADER_LENGTH),
        );
        self::assertSame(
            substr($result['before'], SessionCodec::ENVELOPE_HEADER_LENGTH),
            substr($result['after'], SessionCodec::ENVELOPE_HEADER_LENGTH),
        );

        $now = 1160;
        $expired = $this->runInCoroutine(function () use ($store, $id): ?array {
            return $store->read($id);
        });

        self::assertNull($expired);
    }

    #[Test]
    public function itHonorsClockForExpirationAndRead(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisSessionStore($client, $this->sessionPrefix, $this->clock($now));
        $id = bin2hex(random_bytes(16));

        $this->runInCoroutine(function () use ($store, $id): void {
            $store->write($id, ['value' => 'data'], 60);
            self::assertSame(['value' => 'data'], $store->read($id));
        });

        $now = 1060;

        $result = $this->runInCoroutine(function () use ($store, $client, $id): array {
            $read = $store->read($id);
            $exists = $client->exists($this->sessionPrefix . $id);

            return [$read, $exists];
        });

        self::assertNull($result[0]);
        self::assertSame(0, $result[1]);
    }

    #[Test]
    public function itRemovesCorruptedAndExpiredKeysDuringGcAndRespectsPrefix(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $store = new RedisSessionStore($client, $this->sessionPrefix, $this->clock($now));
        $otherPrefix = $this->sessionPrefix . 'other:';
        $otherStore = new RedisSessionStore($client, $otherPrefix, $this->clock($now));

        $this->runInCoroutine(function () use ($store, $otherStore, $client): void {
            $store->write('expired', ['a' => 1], 60);
            $store->write('active', ['a' => 2], 3600);
            $otherStore->write('active', ['a' => 3], 3600);
            $client->set($this->sessionPrefix . 'corrupt', 'garbage');
            $client->set(
                $this->sessionPrefix . 'future',
                SessionCodec::encodeEnvelope(['a' => 4], 5000),
            );
        });

        $now = 1060;

        $result = $this->runInCoroutine(function () use ($store, $otherStore, $client): array {
            $removed = $store->gc(86400);
            $corrupt = $client->exists($this->sessionPrefix . 'corrupt');
            $active = $client->exists($this->sessionPrefix . 'active');
            $future = $client->exists($this->sessionPrefix . 'future');
            $other = $otherStore->read('active');
            $prefixed = $client->exists($this->sessionPrefix . 'future');

            return [
                'removed' => $removed,
                'corrupt' => $corrupt,
                'active' => $active,
                'future' => $future,
                'other' => $other,
                'prefixed' => $prefixed,
            ];
        });

        self::assertSame(2, $result['removed']);
        self::assertSame(0, $result['corrupt']);
        self::assertSame(1, $result['active']);
        self::assertSame(1, $result['future']);
        self::assertSame(['a' => 3], $result['other']);
        self::assertSame(1, $result['prefixed']);
    }

    #[Test]
    public function itDeletesCorruptedPayloadsOnRead(): void
    {
        $client = $this->createClient();
        $store = new RedisSessionStore($client, $this->sessionPrefix, $this->clock($now));
        $now = 1000;
        $id = 'corrupted-id';

        $result = $this->runInCoroutine(function () use ($client, $store, $id): array {
            $client->set($this->sessionPrefix . $id, 'garbage');
            $read = $store->read($id);
            $exists = $client->exists($this->sessionPrefix . $id);

            return [$read, $exists];
        });

        self::assertNull($result[0]);
        self::assertSame(0, $result[1]);
    }

    #[Test]
    public function itWrapsRedisFailuresIntoStoreException(): void
    {
        $client = new RedisClient(
            new RedisOptions(host: '127.0.0.1', port: 1, connectTimeout: 0.2, commandTimeout: 0.2),
            null,
            $this->loop,
        );
        $store = new RedisSessionStore($client, 'renesans:session:fail:', $this->clock($now));
        $now = 1000;

        try {
            $this->runInCoroutine(function () use ($store): void {
                $store->read('session-id');
            }, 2.0);
            self::fail('Expected store exception');
        } catch (SessionStoreException) {
            self::addToAssertionCount(1);
        } finally {
            $client->close();
        }
    }

    #[Test]
    public function itRequiresCoroutineForRedisOperations(): void
    {
        $client = $this->createClient();
        $store = new RedisSessionStore($client, $this->sessionPrefix, $this->clock($now));
        $now = 1000;

        $this->expectException(SessionStoreException::class);
        $store->read('session-id');
    }

    #[Test]
    public function itRejectsEmptyPrefix(): void
    {
        $client = $this->createClient();

        $this->expectException(InvalidArgumentException::class);
        new RedisSessionStore($client, '');
    }

    private function clock(mixed &$now): \Closure
    {
        return static function () use (&$now): int {
            return (int) $now;
        };
    }
}
