<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;
use Renesans\Application\Application;
use Renesans\Cache\CacheItemPool;
use Renesans\Bindings\Cache\CacheServiceProvider;
use Renesans\Cache\Exception\CacheException;
use Renesans\Cache\SimpleCache;
use Renesans\Cache\Store\FileStore;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\Store\RedisStore;
use Renesans\Cache\Store\StoreInterface;
use Renesans\Config\Config;
use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Testing\ServiceAvailability;

final class CacheServiceProviderTest extends TestCase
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

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config): Application
    {
        $app = new Application($this->makeTempDirectory(), new Config($config));
        $app->register(new CacheServiceProvider());
        $app->boot();

        return $app;
    }

    private function redisClient(): RedisClient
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
                clientName: 'renesans-cache-provider-test',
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
        return 'renesans:cache:provider:' . bin2hex(random_bytes(8)) . ':';
    }

    /**
     * @return array<string, mixed>
     */
    private static function redisConnectionConfig(): array
    {
        $password = getenv('REDIS_PASSWORD');
        $password = is_string($password) && $password !== '' ? $password : null;
        $database = getenv('REDIS_DB');
        $database = is_string($database) && $database !== '' ? (int) $database : 0;

        return [
            'host' => 'redis',
            'port' => 6379,
            'password' => $password,
            'database' => $database,
            'connect_timeout' => 2.0,
            'command_timeout' => 5.0,
            'tls' => false,
        ];
    }

    #[Test]
    public function itRegistersDefaultMemoryStore(): void
    {
        $app = $this->app([
            'cache' => [
                'stores' => [
                    'default' => ['driver' => 'memory'],
                ],
            ],
        ]);
        $store = $app->get(StoreInterface::class);
        $pool = $app->get(CacheItemPoolInterface::class);
        $cache = $app->get(CacheInterface::class);

        self::assertInstanceOf(MemoryStore::class, $store);
        self::assertInstanceOf(CacheItemPool::class, $pool);
        self::assertInstanceOf(SimpleCache::class, $cache);
        self::assertSame($pool, $app->get(CacheItemPool::class));
        self::assertSame($cache, $app->get(SimpleCache::class));
        self::assertSame($store, $app->get('cache.store.default'));

        $cache->set('simple', 'value');
        self::assertSame('value', $cache->get('simple'));
        $item = $pool->getItem('psr');
        $item->set('value');
        $pool->save($item);
        self::assertSame('value', $cache->get('psr'));
    }

    #[Test]
    public function itRegistersAllConfiguredStoresAndUsesDefault(): void
    {
        $directory = $this->makeTempDirectory() . '/cache';
        $app = $this->app([
            'cache' => [
                'default' => 'files',
                'prefix' => 'app:',
                'stores' => [
                    'memory' => ['driver' => 'memory'],
                    'files' => [
                        'driver' => 'file',
                        'path' => $directory,
                        'namespace' => 'files-namespace',
                    ],
                ],
            ],
        ]);

        $default = $app->get(StoreInterface::class);
        $memory = $app->get('cache.store.memory');
        $files = $app->get('cache.store.files');

        self::assertInstanceOf(FileStore::class, $default);
        self::assertSame($default, $files);
        self::assertInstanceOf(MemoryStore::class, $memory);
        self::assertDirectoryExists($directory);

        $cache = $app->get(CacheInterface::class);
        $pool = $app->get(CacheItemPoolInterface::class);
        $cache->set('from-simple', 'simple');
        self::assertSame('simple', $cache->get('from-simple'));
        $item = $pool->getItem('from_pool');
        $item->set('pool');
        self::assertTrue($pool->save($item));
        self::assertSame('pool', $cache->get('from_pool'));
    }

    #[Test]
    public function itUsesDefaultStoreNameWhenCacheDefaultIsOmitted(): void
    {
        $app = $this->app([
            'cache' => [
                'stores' => [
                    'default' => ['driver' => 'memory'],
                ],
            ],
        ]);

        self::assertInstanceOf(MemoryStore::class, $app->get(StoreInterface::class));
    }

    #[Test]
    public function itUsesPrefixAsDefaultFileNamespaceSoNamespacesDoNotInterfere(): void
    {
        $directory = $this->makeTempDirectory();
        $appA = $this->app([
            'cache' => [
                'prefix' => 'prefix-a:',
                'stores' => [
                    'default' => ['driver' => 'file', 'path' => $directory],
                ],
            ],
        ]);
        $appB = $this->app([
            'cache' => [
                'prefix' => 'prefix-b:',
                'stores' => [
                    'default' => ['driver' => 'file', 'path' => $directory],
                ],
            ],
        ]);
        $cacheA = $appA->get(CacheInterface::class);
        $cacheB = $appB->get(CacheInterface::class);
        $cacheA->set('key', 'a');
        $cacheB->set('key', 'b');

        self::assertTrue($cacheA->clear());
        self::assertFalse($cacheA->has('key'));
        self::assertSame('b', $cacheB->get('key'));
        self::assertNull($cacheA->get('key'));
    }

    #[Test]
    public function itRegistersRedisStoreFromDiClientWithoutClosingIt(): void
    {
        ServiceAvailability::requireRedis($this);
        $client = $this->redisClient();
        $prefix = $this->prefix();
        $app = new Application($this->makeTempDirectory(), new Config([
            'cache' => [
                'stores' => [
                    'default' => [
                        'driver' => 'redis',
                        'prefix' => $prefix,
                    ],
                ],
            ],
        ]));
        $app->getContainer()->value(RedisClient::class, $client);
        $app->register(new CacheServiceProvider());
        $app->boot();
        $store = $app->get(StoreInterface::class);
        $cache = $app->get(CacheInterface::class);

        self::assertInstanceOf(RedisStore::class, $store);

        $this->runCoroutine(function () use ($cache, $store, $client, $prefix): void {
            $cache->set('key', 'value');
            self::assertSame('value', $cache->get('key'));
            $cache->set('ttl', 'value', 10);
            self::assertSame('value', $cache->get('ttl'));
            self::assertTrue($cache->delete('key'));
            self::assertTrue($store->clear());

            $redisKeys = [];
            $cursor = '0';

            do {
                $response = $client->command('SCAN', $cursor, 'MATCH', $prefix . '*', 'COUNT', 100);
                $cursor = (string) $response[0];
                $redisKeys = array_merge($redisKeys, $response[1]);
            } while ($cursor !== '0');

            self::assertSame([], $redisKeys);
        });

        $app->shutdown();

        $this->runCoroutine(static function () use ($client): void {
            self::assertTrue($client->ping());
            self::assertFalse($client->getPool()->isClosed());
        });
    }

    #[Test]
    public function itUsesSafeDefaultRedisPrefixAndKeepsForeignKeysOnClear(): void
    {
        ServiceAvailability::requireRedis($this);
        $client = $this->redisClient();
        $app = new Application($this->makeTempDirectory(), new Config([
            'cache' => [
                'stores' => [
                    'default' => [
                        'driver' => 'redis',
                    ],
                ],
            ],
        ]));
        $app->getContainer()->value(RedisClient::class, $client);
        $app->register(new CacheServiceProvider());
        $app->boot();
        $store = $app->get(StoreInterface::class);
        self::assertInstanceOf(RedisStore::class, $store);
        $sessionKey = 'renesans:session:' . bin2hex(random_bytes(8));

        $this->runCoroutine(function () use ($client, $store, $sessionKey): void {
            $client->command('SET', $sessionKey, 'session-value');
            $store->set('own', 'cache-value', null);
            self::assertTrue($store->clear());
            self::assertNull($store->get('own'));
            self::assertSame('session-value', $client->command('GET', $sessionKey));
            $client->command('DEL', $sessionKey);
        });

        $property = new \ReflectionProperty(RedisStore::class, 'namespace');
        $namespace = $property->getValue($store);
        self::assertIsString($namespace);
        self::assertStringStartsWith('renesans:cache:', $namespace);
        $app->shutdown();
    }

    #[Test]
    public function itBuildsRedisStoreFromConnectionArrayAndClosesClientOnShutdown(): void
    {
        ServiceAvailability::requireRedis($this);
        $prefix = $this->prefix();
        $app = $this->app([
            'cache' => [
                'stores' => [
                    'default' => [
                        'driver' => 'redis',
                        'connection' => self::redisConnectionConfig(),
                        'prefix' => $prefix,
                    ],
                ],
            ],
        ]);
        $store = $app->get(StoreInterface::class);
        $cache = $app->get(CacheInterface::class);

        self::assertInstanceOf(RedisStore::class, $store);
        $property = new \ReflectionProperty(RedisStore::class, 'redis');
        $client = $property->getValue($store);
        self::assertInstanceOf(RedisClient::class, $client);
        self::assertFalse($client->getPool()->isClosed());

        $this->runCoroutine(function () use ($cache, $store): void {
            $cache->set('key', ['a' => 1]);
            self::assertSame(['a' => 1], $cache->get('key'));
            $cache->setMultiple(['one' => 1, 'two' => 2], 10);
            self::assertSame(['one' => 1, 'two' => 2], $cache->getMultiple(['one', 'two']));
            self::assertTrue($store->clear());
        });

        $app->shutdown();

        self::assertTrue($client->getPool()->isClosed());
    }

    #[Test]
    public function itResolvesNamedRedisConnectionFromConfig(): void
    {
        ServiceAvailability::requireRedis($this);
        $prefix = $this->prefix();
        $app = $this->app([
            'redis' => [
                'connections' => [
                    'cache' => self::redisConnectionConfig(),
                ],
            ],
            'cache' => [
                'stores' => [
                    'default' => [
                        'driver' => 'redis',
                        'connection' => 'cache',
                        'prefix' => $prefix,
                    ],
                ],
            ],
        ]);
        $store = $app->get(StoreInterface::class);
        self::assertInstanceOf(RedisStore::class, $store);

        $this->runCoroutine(function () use ($store): void {
            $store->set('key', 'value', null);
            self::assertSame('value', $store->get('key')?->value);
            self::assertTrue($store->clear());
        });

        $property = new \ReflectionProperty(RedisStore::class, 'redis');
        $client = $property->getValue($store);
        self::assertInstanceOf(RedisClient::class, $client);
        $app->shutdown();
        self::assertTrue($client->getPool()->isClosed());
    }

    #[Test]
    public function itUsesRootRedisConfigWhenStoreConnectionIsOmitted(): void
    {
        ServiceAvailability::requireRedis($this);
        $prefix = $this->prefix();
        $app = $this->app([
            'redis' => self::redisConnectionConfig(),
            'cache' => [
                'stores' => [
                    'default' => [
                        'driver' => 'redis',
                        'prefix' => $prefix,
                    ],
                ],
            ],
        ]);
        $store = $app->get(StoreInterface::class);
        self::assertInstanceOf(RedisStore::class, $store);

        $this->runCoroutine(function () use ($store): void {
            $store->set('key', 'value', null);
            self::assertSame('value', $store->get('key')?->value);
            self::assertTrue($store->clear());
        });

        $property = new \ReflectionProperty(RedisStore::class, 'redis');
        $client = $property->getValue($store);
        self::assertInstanceOf(RedisClient::class, $client);
        $app->shutdown();
        self::assertTrue($client->getPool()->isClosed());
    }

    #[Test]
    public function itSupportsRedisPoolConfiguration(): void
    {
        ServiceAvailability::requireRedis($this);
        $prefix = $this->prefix();
        $app = $this->app([
            'cache' => [
                'stores' => [
                    'default' => [
                        'driver' => 'redis',
                        'connection' => self::redisConnectionConfig() + [
                            'pool' => [
                                'max_connections' => 2,
                                'min_connections' => 0,
                                'max_idle' => 2,
                                'idle_timeout' => 10.0,
                                'acquire_timeout' => 2.0,
                            ],
                        ],
                        'prefix' => $prefix,
                    ],
                ],
            ],
        ]);
        $store = $app->get(StoreInterface::class);
        self::assertInstanceOf(RedisStore::class, $store);

        $this->runCoroutine(function () use ($store): void {
            $store->set('key', 'value', null);
            self::assertSame('value', $store->get('key')?->value);
            self::assertTrue($store->clear());
        });

        $property = new \ReflectionProperty(RedisStore::class, 'redis');
        $client = $property->getValue($store);
        self::assertInstanceOf(RedisClient::class, $client);
        $app->shutdown();
        self::assertTrue($client->getPool()->isClosed());
    }

    #[Test]
    public function itConfiguresFileStoreAllowedClasses(): void
    {
        $directory = $this->makeTempDirectory() . '/cache';
        $app = $this->app([
            'cache' => [
                'stores' => [
                    'default' => [
                        'driver' => 'file',
                        'path' => $directory,
                        'allowed_classes' => [\stdClass::class],
                    ],
                ],
            ],
        ]);
        $cache = $app->get(CacheInterface::class);
        $object = new \stdClass();
        $object->name = 'cache';

        $cache->set('object', $object);
        self::assertEquals($object, $cache->get('object'));
    }

    #[Test]
    public function itThrowsOnInvalidConfiguration(): void
    {
        $invalidConfigs = [
            [],
            ['cache' => []],
            ['cache' => ['stores' => []]],
            ['cache' => ['stores' => ['other' => ['driver' => 'memory']]]],
            ['cache' => ['default' => 123, 'stores' => ['default' => ['driver' => 'memory']]]],
            ['cache' => ['default' => '', 'stores' => ['default' => ['driver' => 'memory']]]],
            ['cache' => ['default' => 'missing', 'stores' => ['default' => ['driver' => 'memory']]]],
            ['cache' => ['stores' => 'not-an-array']],
            ['cache' => ['stores' => ['default' => 'not-an-array']]],
            ['cache' => ['stores' => [0 => ['driver' => 'memory']]]],
            ['cache' => ['stores' => ['default' => []]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'unknown']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 123]]]],
            ['cache' => ['prefix' => 123, 'stores' => ['default' => ['driver' => 'memory']]]],
            ['cache' => ['prefix' => '', 'stores' => ['default' => ['driver' => 'memory']]]],
            ['cache' => ['prefix' => '   ', 'stores' => ['default' => ['driver' => 'memory']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'file']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'file', 'path' => 123]]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'file', 'path' => '']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'file', 'path' => '/tmp', 'namespace' => 123]]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'file', 'path' => '/tmp', 'allowed_classes' => 'invalid']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'file', 'path' => '/tmp', 'allowed_classes' => [123]]]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis', 'allowed_classes' => 'invalid']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis', 'prefix' => 123]]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis', 'prefix' => '']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis', 'prefix' => '   ']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis', 'connection' => '']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis', 'connection' => 123]]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis', 'connection' => 'missing']]]],
            ['redis' => ['connections' => ['cache' => 'invalid']], 'cache' => ['stores' => ['default' => ['driver' => 'redis', 'connection' => 'cache']]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis', 'connection' => ['host' => 'redis', 'port' => 0]]]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis', 'connection' => self::redisConnectionConfig() + ['pool' => 'invalid']]]]],
            ['cache' => ['stores' => ['default' => ['driver' => 'redis', 'connection' => self::redisConnectionConfig() + ['pool' => ['max_connections' => 'invalid']]]]]],
        ];

        foreach ($invalidConfigs as $config) {
            try {
                $app = $this->app($config);
                $app->get(StoreInterface::class);
                self::fail('Expected CacheException for invalid configuration');
            } catch (CacheException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itDoesNotTreatAutowirableRedisClientClassAsRegistered(): void
    {
        $app = new Application($this->makeTempDirectory(), new Config([
            'cache' => [
                'stores' => [
                    'default' => ['driver' => 'redis'],
                ],
            ],
        ]));
        $container = $app->getContainer();
        self::assertTrue($container->has(RedisClient::class));
        self::assertFalse($container->isRegistered(RedisClient::class));

        $app->register(new CacheServiceProvider());

        try {
            $app->boot();
            self::fail('Expected CacheException for missing RedisClient registration');
        } catch (CacheException $exception) {
            self::assertStringContainsString('RedisClient', $exception->getMessage());
        }
    }

    #[Test]
    public function itThrowsWhenFileStorePathIsNotADirectory(): void
    {
        $base = $this->makeTempDirectory();
        $path = $base . '/regular-file';
        file_put_contents($path, 'content');

        try {
            $this->app([
                'cache' => [
                    'stores' => [
                        'default' => ['driver' => 'file', 'path' => $path],
                    ],
                ],
            ]);
            self::fail('Expected CacheException for invalid file store path');
        } catch (CacheException) {
            self::addToAssertionCount(1);
        }
    }
}
