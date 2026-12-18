<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests\Store;

require_once __DIR__ . '/../TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Cache\Exception\RedisStoreException;
use Renesans\Cache\Store\CacheEntry;
use Renesans\Cache\Store\RedisStore;
use Renesans\Cache\Tests\TestCase;
use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;

use function Renesans\Coroutine\delay;

final class RedisStoreTest extends TestCase
{
    /** @var list<RedisClient> */
    private array $clients = [];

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
        $client = new RedisClient(
            new RedisOptions(
                host: 'redis',
                port: 6379,
                password: null,
                database: 0,
                connectTimeout: 2.0,
                commandTimeout: 5.0,
                clientName: 'renesans-cache-test',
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
    public function itTreatsCorruptedPayloadAsMissAndDeletesIt(): void
    {
        $client = $this->client();
        $prefix = $this->prefix();
        $store = new RedisStore($client, $prefix);
        $redisKey = $prefix . hash('sha256', 'broken');

        $this->runCoroutine(function () use ($client, $store, $redisKey): void {
            $client->command('SET', $redisKey, 'not-a-serialized-value');

            self::assertNull($store->get('broken'));
            self::assertFalse($store->has('broken'));
        });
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
}
