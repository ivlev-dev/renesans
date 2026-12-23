<?php

declare(strict_types=1);

namespace Renesans\Features\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureStoreException;
use Renesans\Features\Store\RedisFeatureStore;
use Renesans\Features\Tests\Support\FakeRedisServer;
use Renesans\Features\Tests\Support\RuntimeTestCase;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Throwable;

final class RedisFeatureStoreTest extends RuntimeTestCase
{
    /**
     * @var list<FakeRedisServer>
     */
    private array $servers = [];

    /**
     * @var list<RedisClient>
     */
    private array $clients = [];

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (Throwable) {
            }
        }
        $this->clients = [];

        foreach ($this->servers as $server) {
            $server->stop();
        }
        $this->servers = [];

        parent::tearDown();
    }

    private function fakeServer(): FakeRedisServer
    {
        $server = new FakeRedisServer();
        $this->servers[] = $server;

        return $server;
    }

    private function clientForPort(int $port, ?string $password = null, int $database = 0): RedisClient
    {
        $client = new RedisClient(
            new RedisOptions(
                host: '127.0.0.1',
                port: $port,
                password: $password,
                database: $database,
                connectTimeout: 1.0,
                commandTimeout: 2.0,
                clientName: 'renesans-features-test',
            ),
            null,
            $this->loop,
        );
        $this->clients[] = $client;

        return $client;
    }

    #[Test]
    public function itStoresGetsListsAndDeletesFlagsThroughRedisProtocol(): void
    {
        $server = $this->fakeServer();
        $client = $this->clientForPort($server->port());
        $prefix = 'renesans:features:test:' . bin2hex(random_bytes(4)) . ':';
        $store = new RedisFeatureStore($client, $prefix);
        $other = new RedisFeatureStore($client, 'renesans:features:other:' . bin2hex(random_bytes(4)) . ':');
        $flag = new FeatureFlag(
            'checkout-v2',
            true,
            'Новый checkout',
            25,
            ['control' => 40, 'new' => 60],
            ['alice@example.com'],
            ['bob@example.com'],
        );

        $this->runCoroutine(function () use ($store, $other, $prefix, $flag, $client): void {
            self::assertNull($store->get('checkout-v2'));
            self::assertSame([], $store->all());

            $store->set($flag);
            self::assertEquals($flag, $store->get('checkout-v2'));
            self::assertEquals(['checkout-v2' => $flag], $store->all());

            $other->set(new FeatureFlag('checkout-v2', false));
            self::assertTrue($store->get('checkout-v2')?->enabled);
            self::assertFalse($other->get('checkout-v2')?->enabled);

            $updated = new FeatureFlag('checkout-v2', false, null, 0, [], [], ['alice@example.com']);
            $store->set($updated);
            self::assertEquals($updated, $store->get('checkout-v2'));

            $specialName = "flag:*? [x] \\ \n юникод";
            $special = new FeatureFlag($specialName, true, 'Special');
            $store->set($special);
            self::assertEquals($special, $store->get($specialName));
            self::assertSame(['checkout-v2', $specialName], self::sortedKeys($store->all()));

            $store->delete('checkout-v2');
            self::assertNull($store->get('checkout-v2'));
            $store->delete('missing');
            self::assertEquals([$specialName => $special], $store->all());

            $client->set($prefix . 'flag:' . hash('sha256', 'corrupt'), '{bad');

            try {
                $store->get('corrupt');
                self::fail('Corrupt Redis payload must fail');
            } catch (FeatureStoreException $error) {
                self::assertStringContainsString('JSON', $error->getMessage());
            }

            try {
                $store->all();
                self::fail('Corrupt Redis payload must fail while listing');
            } catch (FeatureStoreException) {
                self::addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function itAppliesOptionalTtlAndValidatesConstructorOptions(): void
    {
        $server = $this->fakeServer();
        $client = $this->clientForPort($server->port());
        $prefix = 'renesans:features:ttl:' . bin2hex(random_bytes(4)) . ':';
        $store = new RedisFeatureStore($client, $prefix, 30);
        $key = $prefix . 'flag:' . hash('sha256', 'ttl-flag');

        $this->runCoroutine(function () use ($store, $client, $key): void {
            $store->set(new FeatureFlag('ttl-flag', true));
            $ttl = $client->ttl($key);
            self::assertGreaterThan(0, $ttl);
            self::assertLessThanOrEqual(30, $ttl);
        });

        $invalidClient = new RedisClient(
            new RedisOptions(host: '127.0.0.1', port: $server->port()),
            null,
            $this->loop,
        );
        $this->clients[] = $invalidClient;

        $cases = [
            static fn () => new RedisFeatureStore($invalidClient, ''),
            static fn () => new RedisFeatureStore($invalidClient, '   '),
            static fn () => new RedisFeatureStore($invalidClient, "bad\0prefix"),
            static fn () => new RedisFeatureStore($invalidClient, 'prefix:', 0),
            static fn () => new RedisFeatureStore($invalidClient, 'prefix:', -5),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected invalid Redis store configuration to fail');
            } catch (FeatureStoreException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itWrapsRedisConnectionFailures(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($probe === false) {
            self::fail('Unable to allocate a temporary port');
        }

        $address = stream_socket_get_name($probe, false);
        fclose($probe);

        if (!is_string($address)) {
            self::fail('Unable to resolve temporary port');
        }

        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        $client = new RedisClient(
            new RedisOptions(
                host: '127.0.0.1',
                port: $port,
                connectTimeout: 0.2,
                commandTimeout: 0.2,
            ),
            null,
            $this->loop,
        );
        $this->clients[] = $client;
        $store = new RedisFeatureStore($client, 'renesans:features:down:');

        try {
            $this->runCoroutine(static fn () => $store->get('alpha'));
            self::fail('Expected Redis failure to be wrapped');
        } catch (FeatureStoreException $error) {
            self::assertStringContainsString('Redis feature store operation failed', $error->getMessage());
        }
    }

    #[Test]
    public function itPersistsFlagsInRealRedisWhenAvailable(): void
    {
        $host = getenv('REDIS_HOST');
        $host = is_string($host) && $host !== '' ? $host : 'redis';
        $port = getenv('REDIS_PORT');
        $port = is_string($port) && $port !== '' ? (int) $port : 6379;
        $passwordEnv = getenv('REDIS_PASSWORD');
        $password = is_string($passwordEnv) && $passwordEnv !== '' ? $passwordEnv : null;
        $databaseEnv = getenv('REDIS_DB');
        $database = is_string($databaseEnv) && $databaseEnv !== '' ? (int) $databaseEnv : 15;

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(sprintf('tcp://%s:%d', $host, $port), $errno, $errstr, 0.25);

        if (!is_resource($socket)) {
            self::markTestSkipped(sprintf('Redis is not available at %s:%d: [%d] %s', $host, $port, $errno, $errstr));
        }

        fclose($socket);

        $client = new RedisClient(
            new RedisOptions(
                host: $host,
                port: $port,
                password: $password,
                database: $database,
                connectTimeout: 0.5,
                commandTimeout: 2.0,
                clientName: 'renesans-features-redis-test',
                tls: false,
            ),
            null,
            $this->loop,
        );
        $this->clients[] = $client;

        try {
            $this->runCoroutine(static fn (): bool => $client->ping(), 2.0);
        } catch (Throwable $error) {
            self::markTestSkipped('Redis is not available: ' . $error->getMessage());
        }

        $prefix = 'renesans:features:test:' . bin2hex(random_bytes(6)) . ':';
        $store = new RedisFeatureStore($client, $prefix);
        $flag = new FeatureFlag('real-redis-flag', true, 'Real Redis', 10, ['a' => 100], ['alice'], ['bob']);

        try {
            $this->runCoroutine(function () use ($store, $flag): void {
                $store->set($flag);
                self::assertEquals($flag, $store->get($flag->name));
                self::assertEquals([$flag->name => $flag], $store->all());
                $store->delete($flag->name);
                self::assertNull($store->get($flag->name));
            });
        } finally {
            try {
                $this->runCoroutine(function () use ($client, $prefix): void {
                    $keys = $client->command('KEYS', $prefix . '*');

                    if (is_array($keys) && $keys !== []) {
                        $client->del(...array_values(array_map(
                            static fn (mixed $key): string => is_string($key) ? $key : (string) $key,
                            $keys,
                        )));
                    }
                });
            } catch (Throwable) {
            }
        }
    }

    /**
     * @param array<string, FeatureFlag> $flags
     * @return list<string>
     */
    private static function sortedKeys(array $flags): array
    {
        $keys = array_keys($flags);
        sort($keys, SORT_STRING);

        return $keys;
    }
}
