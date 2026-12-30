<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests\Store;

require_once __DIR__ . '/../TestCase.php';
require_once __DIR__ . '/../Fixtures/CacheStatus.php';
require_once __DIR__ . '/../Fixtures/InjectionProbe.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Cache\Exception\RedisStoreException;
use Renesans\Cache\Store\CacheEntry;
use Renesans\Cache\Store\RedisStore;
use Renesans\Cache\Tests\Fixtures\CacheStatus;
use Renesans\Cache\Tests\Fixtures\InjectionProbe;
use Renesans\Cache\Tests\TestCase;
use Renesans\Cache\CacheItemPool;
use Renesans\Cache\TagAwareCacheItemPool;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Testing\ServiceAvailability;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class RedisStoreTest extends TestCase
{
    /** @var list<RedisClient> */
    private array $clients = [];

    protected function setUp(): void
    {
        ServiceAvailability::requireRedis($this);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->clients = [];
        parent::tearDown();
    }

    private function client(): RedisClient
    {
        $password = getenv('REDIS_PASSWORD');
        $password = is_string($password) && $password !== '' ? $password : null;
        $database = getenv('REDIS_DB');
        $database = is_string($database) && $database !== '' ? (int) $database : 0;
        $client = new RedisClient(
            new RedisOptions(
                host: 'redis',
                port: 6379,
                password: $password,
                database: $database,
                connectTimeout: 2.0,
                commandTimeout: 5.0,
                clientName: 'renesans-cache-test',
                tls: false,
            ),
            null,
            Loop::get(),
        );
        $this->clients[] = $client;

        return $client;
    }

    private function prefix(): string
    {
        return 'renesans:cache:test:' . bin2hex(random_bytes(8)) . ':';
    }

    private static function redisKey(RedisStore $store, string $key): string
    {
        $method = new \ReflectionMethod($store, 'redisKey');

        return (string) $method->invoke($store, $key);
    }

    #[Test]
    public function itStoresGetsDeletesAndClearsEntries(): void
    {
        $client = $this->client();
        $store = new RedisStore($client, $this->prefix());

        $this->runCoroutine(function () use ($store): void {
            self::assertNull($store->get('missing'));
            self::assertFalse($store->has('missing'));
            self::assertFalse($store->delete('missing'));

            $store->set('key', ['a' => 1], null);
            $entry = $store->get('key');

            self::assertInstanceOf(CacheEntry::class, $entry);
            self::assertSame(['a' => 1], $entry->value);
            self::assertNull($entry->expiresAt);
            self::assertTrue($store->has('key'));
            self::assertTrue($store->delete('key'));
            self::assertFalse($store->has('key'));

            $store->set('null', null, null);
            $entry = $store->get('null');
            self::assertInstanceOf(CacheEntry::class, $entry);
            self::assertNull($entry->value);
            self::assertTrue($store->has('null'));

            $store->set('first', 'one', null);
            $store->set('second', 'two', null);
            self::assertTrue($store->clear());
            self::assertNull($store->get('first'));
            self::assertNull($store->get('second'));
        });
    }

    #[Test]
    public function itSupportsArbitraryKeysThroughHashing(): void
    {
        $client = $this->client();
        $store = new RedisStore($client, $this->prefix());
        $key = "special key:{}/\\@\n\0 unicode ключ";

        $this->runCoroutine(function () use ($store, $key): void {
            $store->set($key, 'value', null);

            self::assertSame('value', $store->get($key)?->value);
            self::assertTrue($store->delete($key));
            self::assertNull($store->get($key));
        });
    }

    #[Test]
    public function itExpiresEntriesWithMillisecondTtl(): void
    {
        $client = $this->client();
        $store = new RedisStore($client, $this->prefix());

        $this->runCoroutine(function () use ($store): void {
            $store->set('past', 'value', microtime(true) - 1);
            self::assertNull($store->get('past'));
            self::assertFalse($store->has('past'));

            $store->set('ttl', 'value', microtime(true) + 0.15);
            self::assertSame('value', $store->get('ttl')?->value);
            self::assertTrue($store->has('ttl'));

            delay(0.25);

            self::assertNull($store->get('ttl'));
            self::assertFalse($store->has('ttl'));
        });
    }

    #[Test]
    public function itClearsOnlyKeysWithItsOwnPrefix(): void
    {
        $client = $this->client();
        $prefixA = $this->prefix();
        $prefixB = $this->prefix();
        $storeA = new RedisStore($client, $prefixA);
        $storeB = new RedisStore($client, $prefixB);

        $this->runCoroutine(function () use ($storeA, $storeB): void {
            $storeA->set('shared', 'a', null);
            $storeB->set('shared', 'b', null);
            $storeA->set('second', 'a2', null);

            self::assertTrue($storeA->clear());
            self::assertFalse($storeA->has('shared'));
            self::assertFalse($storeA->has('second'));
            self::assertTrue($storeB->has('shared'));
            self::assertSame('b', $storeB->get('shared')?->value);

            self::assertTrue($storeB->clear());
            self::assertFalse($storeB->has('shared'));
        });
    }

    #[Test]
    public function itDoesNotDeleteForeignKeysWhenClearingWidePrefix(): void
    {
        $client = $this->client();
        $store = new RedisStore($client, 'renesans:');
        $otherStore = new RedisStore($client, $this->prefix());
        $sessionKey = 'renesans:session:' . bin2hex(random_bytes(8));
        $lockKey = 'renesans:cache-lock:' . bin2hex(random_bytes(8));

        $this->runCoroutine(function () use ($client, $store, $otherStore, $sessionKey, $lockKey): void {
            $store->set('own', 'value', null);
            $otherStore->set('other', 'other-value', null);
            $client->command('SET', $sessionKey, 'session-value');
            $client->command('SET', $lockKey, 'lock-token');

            self::assertTrue($store->clear());
            self::assertNull($store->get('own'));
            self::assertSame('other-value', $otherStore->get('other')?->value);
            self::assertSame('session-value', $client->command('GET', $sessionKey));
            self::assertSame('lock-token', $client->command('GET', $lockKey));

            $client->command('DEL', $sessionKey, $lockKey);
            $otherStore->clear();
        });
    }

    #[Test]
    public function itRejectsEmptyPrefix(): void
    {
        $client = $this->client();

        foreach (['', '   '] as $prefix) {
            try {
                new RedisStore($client, $prefix);
                self::fail('Expected RedisStoreException for an empty prefix');
            } catch (RedisStoreException $error) {
                self::assertStringContainsString('prefix', strtolower($error->getMessage()));
            }
        }
    }

    #[Test]
    public function itTreatsCorruptedPayloadAsMissAndDeletesIt(): void
    {
        $client = $this->client();
        $prefix = $this->prefix();
        $store = new RedisStore($client, $prefix);
        $redisKey = self::redisKey($store, 'broken');

        $this->runCoroutine(function () use ($client, $store, $redisKey): void {
            $client->command('SET', $redisKey, 'not-a-serialized-value');

            self::assertNull($store->get('broken'));
            self::assertFalse($store->has('broken'));
        });
    }

    #[Test]
    public function itRejectsDisallowedObjectsAndAllowsExplicitlyConfiguredClasses(): void
    {
        $client = $this->client();
        $prefix = $this->prefix();
        $store = new RedisStore($client, $prefix);
        $allowedStore = new RedisStore($client, $prefix . 'allowed:', [\stdClass::class, CacheStatus::class]);

        $this->runCoroutine(function () use ($store, $allowedStore): void {
            $object = new \stdClass();
            $object->name = 'cache';

            try {
                $store->set('object', $object, null);
                self::fail('Expected RedisStoreException for a disallowed object');
            } catch (RedisStoreException) {
                self::addToAssertionCount(1);
            }

            try {
                $store->set('enum', CacheStatus::Active, null);
                self::fail('Expected RedisStoreException for a disallowed enum');
            } catch (RedisStoreException) {
                self::addToAssertionCount(1);
            }

            $allowedStore->set('object', $object, null);
            $allowedStore->set('enum', CacheStatus::Active, null);
            $allowedStore->set('array', ['status' => CacheStatus::Inactive], null);

            self::assertEquals($object, $allowedStore->get('object')?->value);
            self::assertSame(CacheStatus::Active, $allowedStore->get('enum')?->value);
            self::assertSame(['status' => CacheStatus::Inactive], $allowedStore->get('array')?->value);
        });
    }

    #[Test]
    public function itDoesNotInstantiateInjectedObjectsFromRedisValues(): void
    {
        $client = $this->client();
        $prefix = $this->prefix();
        $store = new RedisStore($client, $prefix);
        $redisKey = self::redisKey($store, 'injected');
        $probe = new InjectionProbe();
        $payload = serialize($probe);
        unset($probe);
        gc_collect_cycles();
        InjectionProbe::$wakeups = 0;
        InjectionProbe::$destructs = 0;

        $this->runCoroutine(function () use ($client, $store, $redisKey, $payload): void {
            $client->command('SET', $redisKey, $payload);

            self::assertNull($store->get('injected'));
            self::assertFalse($store->has('injected'));
        });

        self::assertSame(0, InjectionProbe::$wakeups);
        self::assertSame(0, InjectionProbe::$destructs);
    }

    #[Test]
    public function itWrapsRedisErrorsInRedisStoreException(): void
    {
        $client = $this->client();
        $store = new RedisStore($client, $this->prefix());
        $client->close();

        $this->runCoroutine(function () use ($store): void {
            try {
                $store->get('key');
                self::fail('Expected RedisStoreException');
            } catch (RedisStoreException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        });
    }

    #[Test]
    public function itSynchronizesLockedSectionsAndTagAwareOperations(): void
    {
        $client = $this->client();
        $store = new RedisStore($client, $this->prefix());
        $pool = new TagAwareCacheItemPool(new CacheItemPool($store));
        $counter = 0;

        $this->runCoroutine(static function () use ($store, $pool, &$counter): void {
            $futures = [];

            for ($index = 0; $index < 4; $index++) {
                $futures[] = async(static function () use ($store, &$counter): void {
                    $store->withLock('counter', static function () use (&$counter): void {
                        $current = $counter;
                        delay(0.01);
                        $counter = $current + 1;
                    });
                });
            }

            Future::all($futures)->await();

            $first = $pool->getItem('first');
            $first->set('one');
            $second = $pool->getItem('second');
            $second->set('two');

            Future::all([
                async(static fn (): bool => $pool->saveWithTags($first, ['shared'])),
                async(static fn (): bool => $pool->saveWithTags($second, ['shared'])),
            ])->await();

            self::assertTrue($pool->invalidateTag('shared'));
            self::assertFalse($pool->hasItem('first'));
            self::assertFalse($pool->hasItem('second'));
        });

        self::assertSame(4, $counter);
    }

    #[Test]
    public function itRenewsLockTtlDuringLongCriticalSection(): void
    {
        $client = $this->client();
        $store = new RedisStore($client, $this->prefix(), [], 120);
        $lockKeyMethod = new \ReflectionMethod(RedisStore::class, 'lockKey');

        $this->runCoroutine(static function () use ($client, $store, $lockKeyMethod): void {
            $store->withLock('long', static function () use ($client, $store, $lockKeyMethod): void {
                $lockKey = $lockKeyMethod->invoke($store, 'long');
                self::assertIsString($lockKey);
                delay(0.2);
                $pttl = (int) $client->command('PTTL', $lockKey);
                self::assertGreaterThan(0, $pttl);
            });
        });
    }

    #[Test]
    public function itSupportsBatchGetSetAndDelete(): void
    {
        $client = $this->client();
        $prefix = $this->prefix();
        $store = new RedisStore($client, $prefix);
        $redisKey = self::redisKey($store, 'broken');

        $this->runCoroutine(function () use ($client, $store, $redisKey): void {
            self::assertSame([], $store->getMany([]));
            self::assertTrue($store->deleteMany([]));

            $expiresAt = microtime(true) + 30;
            $store->setMany([
                'one' => new CacheEntry('1', null),
                'two' => new CacheEntry('2', $expiresAt),
                'past' => new CacheEntry('old', microtime(true) - 1),
            ]);

            $entries = $store->getMany(['one', 'two', 'missing']);
            self::assertSame(['one', 'two'], array_keys($entries));
            self::assertSame('1', $entries['one']->value);
            self::assertSame('2', $entries['two']->value);
            self::assertNull($store->get('past'));

            $client->command('SET', $redisKey, 'not-a-serialized-value');
            $batch = $store->getMany(['one', 'broken']);
            self::assertSame(['one'], array_keys($batch));
            self::assertFalse($store->has('broken'));

            self::assertTrue($store->deleteMany(['one', 'two']));
            self::assertTrue($store->deleteMany(['one', 'two']));
            self::assertSame([], $store->getMany(['one', 'two']));
        });
    }
}
