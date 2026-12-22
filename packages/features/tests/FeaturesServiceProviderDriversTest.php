<?php

declare(strict_types=1);

namespace Renesans\Features\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\Features\Audit\FeatureAuditEvent;
use Renesans\Features\Audit\InMemoryFeatureAuditLog;
use Renesans\Features\FeatureException;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;
use Renesans\Bindings\Features\FeaturesServiceProvider;
use Renesans\Features\Store\DatabaseFeatureStore;
use Renesans\Features\Store\RedisFeatureStore;
use Renesans\Features\Tests\Support\FakeRedisServer;
use Renesans\Features\Tests\Support\RecordingConnection;
use Renesans\Features\Tests\Support\RuntimeTestCase;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use stdClass;
use Throwable;

final class FeaturesServiceProviderDriversTest extends RuntimeTestCase
{
    /**
     * @var list<Application>
     */
    private array $apps = [];

    /**
     * @var list<string>
     */
    private array $paths = [];

    /**
     * @var list<RedisClient>
     */
    private array $clients = [];

    /**
     * @var list<FakeRedisServer>
     */
    private array $servers = [];

    /**
     * @var list<ConnectionInterface>
     */
    private array $connections = [];

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            try {
                if (!$connection->isClosed()) {
                    $this->runCoroutine(static fn () => $connection->close(), 2.0);
                }
            } catch (Throwable) {
                try {
                    if (!$connection->isClosed()) {
                        $connection->close();
                    }
                } catch (Throwable) {
                }
            }
        }
        $this->connections = [];

        foreach ($this->apps as $app) {
            if (!$app->isShutdown()) {
                try {
                    $app->shutdown();
                } catch (Throwable) {
                }
            }
        }
        $this->apps = [];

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

        foreach ($this->paths as $path) {
            $this->removePath($path);
        }
        $this->paths = [];

        parent::tearDown();
    }

    private function removePath(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $this->removePath($path . '/' . $entry);
            }
        }

        @rmdir($path);
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-features-drivers-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config = [], ?callable $configure = null): Application
    {
        $app = new Application($this->tempDirectory(), new Config($config), new Env());

        if ($configure !== null) {
            $configure($app);
        }

        $app->register(new FeaturesServiceProvider());
        $app->boot();
        $this->apps[] = $app;

        return $app;
    }

    private function fakeServer(): FakeRedisServer
    {
        $server = new FakeRedisServer();
        $this->servers[] = $server;

        return $server;
    }

    private function redisClient(int $port, float $connectTimeout = 1.0, float $commandTimeout = 2.0): RedisClient
    {
        $client = new RedisClient(
            new RedisOptions(
                host: '127.0.0.1',
                port: $port,
                database: 0,
                connectTimeout: $connectTimeout,
                commandTimeout: $commandTimeout,
                clientName: 'renesans-features-provider-test',
            ),
            null,
            $this->loop,
        );
        $this->clients[] = $client;

        return $client;
    }

    private function unusedPort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($probe === false) {
            self::fail('Unable to allocate a temporary port');
        }

        $address = stream_socket_get_name($probe, false);
        fclose($probe);

        if (!is_string($address)) {
            self::fail('Unable to resolve a temporary port');
        }

        return (int) substr($address, (int) strrpos($address, ':') + 1);
    }

    private function sqlite(): ConnectionInterface
    {
        $connection = (new SqliteDriver())->connect(
            new ConnectionOptions(driver: 'sqlite', database: ':memory:'),
            $this->loop,
        );
        $this->connections[] = $connection;

        return $connection;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function assertRejects(array $config, ?callable $configure = null): void
    {
        $app = $this->app($config, $configure);

        try {
            $app->get(FeatureManager::class);
            self::fail('Expected FeatureException for configuration: ' . var_export($config, true));
        } catch (FeatureException) {
            self::addToAssertionCount(1);
        } finally {
            if (!$app->isShutdown()) {
                try {
                    $app->shutdown();
                } catch (Throwable) {
                }
            }
        }
    }

    #[Test]
    public function supportsRedisStoreWithRegisteredClientAndDoesNotConnectInConstructor(): void
    {
        $server = $this->fakeServer();
        $client = $this->redisClient($server->port());
        $prefix = 'renesans:features:provider:' . bin2hex(random_bytes(4)) . ':';

        $app = $this->app([
            'features' => [
                'store' => [
                    'driver' => 'redis',
                    'prefix' => $prefix,
                    'ttl' => 30,
                ],
            ],
        ], static function (Application $app) use ($client): void {
            $app->getContainer()->value(RedisClient::class, $client);
        });

        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        $store = $manager->store();
        self::assertInstanceOf(RedisFeatureStore::class, $store);
        self::assertSame($prefix, $store->prefix());

        $this->runCoroutine(function () use ($manager, $store, $client): void {
            $manager->define(new FeatureFlag('provider-flag', true, 'Provider'));
            self::assertTrue($manager->isEnabled('provider-flag'));
            $ttl = $client->ttl($store->prefix() . 'flag:' . hash('sha256', 'provider-flag'));
            self::assertGreaterThan(0, $ttl);
            self::assertLessThanOrEqual(30, $ttl);
            $manager->forget('provider-flag');
            self::assertFalse($manager->has('provider-flag'));
        });

        $lazyClient = $this->redisClient($this->unusedPort(), 0.1, 0.1);
        $lazyApp = $this->app([
            'features' => [
                'store' => ['driver' => 'redis'],
            ],
        ], static function (Application $app) use ($lazyClient): void {
            $app->getContainer()->value(RedisClient::class, $lazyClient);
        });
        $lazyManager = $lazyApp->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $lazyManager);
        self::assertInstanceOf(RedisFeatureStore::class, $lazyManager->store());
    }

    #[Test]
    public function supportsRedisStoreWithConnectionArrayNamedAndRootConfig(): void
    {
        $server = $this->fakeServer();
        $port = $server->port();

        $app = $this->app([
            'features' => [
                'store' => [
                    'driver' => 'redis',
                    'prefix' => 'renesans:features:cfg:' . bin2hex(random_bytes(4)) . ':',
                    'connection' => [
                        'host' => '127.0.0.1',
                        'port' => $port,
                        'database' => 0,
                        'connect_timeout' => 0.5,
                        'command_timeout' => 2.0,
                        'pool' => [
                            'max_connections' => 2,
                            'max_idle' => 2,
                            'idle_timeout' => 5.0,
                            'acquire_timeout' => 1.0,
                        ],
                    ],
                ],
            ],
        ]);
        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        self::assertInstanceOf(RedisFeatureStore::class, $manager->store());
        $this->runCoroutine(static function () use ($manager): void {
            $manager->define(new FeatureFlag('cfg-flag', true));
            self::assertTrue($manager->isEnabled('cfg-flag'));
            $manager->forget('cfg-flag');
            self::assertFalse($manager->has('cfg-flag'));
        });

        $namedApp = $this->app([
            'redis' => [
                'connections' => [
                    'flags' => [
                        'host' => '127.0.0.1',
                        'port' => $port,
                        'database' => 0,
                        'connect_timeout' => 0.5,
                        'command_timeout' => 2.0,
                    ],
                ],
            ],
            'features' => [
                'store' => [
                    'driver' => 'redis',
                    'connection' => 'flags',
                    'prefix' => 'renesans:features:named:' . bin2hex(random_bytes(4)) . ':',
                ],
            ],
        ]);
        $namedManager = $namedApp->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $namedManager);
        $this->runCoroutine(static function () use ($namedManager): void {
            $namedManager->define(new FeatureFlag('named-flag', true));
            self::assertTrue($namedManager->isEnabled('named-flag'));
        });

        $rootApp = $this->app([
            'redis' => [
                'host' => '127.0.0.1',
                'port' => $port,
                'database' => 0,
                'connect_timeout' => 0.5,
                'command_timeout' => 2.0,
                'client_name' => 'renesans-features-root-test',
            ],
            'features' => [
                'store' => [
                    'driver' => 'redis',
                    'prefix' => 'renesans:features:root:' . bin2hex(random_bytes(4)) . ':',
                ],
            ],
        ]);
        $rootManager = $rootApp->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $rootManager);
        $this->runCoroutine(static function () use ($rootManager): void {
            $rootManager->define(new FeatureFlag('root-flag', true));
            self::assertTrue($rootManager->isEnabled('root-flag'));
        });
    }

    #[Test]
    public function rejectsInvalidRedisConfiguration(): void
    {
        $dummy = $this->redisClient($this->unusedPort(), 0.1, 0.1);
        $cases = [
            ['features' => ['store' => ['driver' => 'redis']]],
            ['features' => ['store' => ['driver' => 'redis', 'client' => 123]]],
            ['features' => ['store' => ['driver' => 'redis', 'client' => '']]],
            ['features' => ['store' => ['driver' => 'redis', 'client' => 'missing.redis']]],
            ['features' => ['store' => ['driver' => 'redis', 'connection' => 123]]],
            ['features' => ['store' => ['driver' => 'redis', 'connection' => '']]],
            ['features' => ['store' => ['driver' => 'redis', 'connection' => 'missing']]],
            ['features' => ['store' => ['driver' => 'redis', 'connection' => ['host' => 123]]]],
            ['features' => ['store' => ['driver' => 'redis', 'connection' => ['host' => '127.0.0.1', 'pool' => 'bad']]]],
            ['features' => ['store' => ['driver' => 'redis', 'connection' => ['host' => '127.0.0.1', 'pool' => ['max_connections' => 'abc']]]]],
            ['features' => ['store' => ['driver' => 'redis', 'client' => $dummy, 'prefix' => '']]],
            ['features' => ['store' => ['driver' => 'redis', 'client' => $dummy, 'prefix' => 123]]],
            ['features' => ['store' => ['driver' => 'redis', 'client' => $dummy, 'ttl' => 0]]],
            ['features' => ['store' => ['driver' => 'redis', 'client' => $dummy, 'ttl' => -1]]],
            ['features' => ['store' => ['driver' => 'redis', 'client' => $dummy, 'ttl' => '30']]],
        ];

        foreach ($cases as $config) {
            $this->assertRejects($config);
        }
    }

    #[Test]
    public function supportsDatabaseStoreWithSqliteConnectionAndEnsureSchema(): void
    {
        $connection = $this->sqlite();

        $app = $this->app([
            'features' => [
                'store' => [
                    'driver' => 'db',
                    'connection' => $connection,
                    'table' => 'feature_flags',
                    'cache_ttl' => 0,
                    'ensure_schema' => true,
                ],
            ],
        ]);

        $this->runCoroutine(function () use ($app, $connection): void {
            $manager = $app->get(FeatureManager::class);
            self::assertInstanceOf(FeatureManager::class, $manager);
            $store = $manager->store();
            self::assertInstanceOf(DatabaseFeatureStore::class, $store);
            self::assertSame('feature_flags', $store->tableName());
            self::assertFalse($store->cacheEnabled());

            $manager->define(new FeatureFlag('db-flag', true, 'DB'));
            self::assertTrue($manager->isEnabled('db-flag'));
            self::assertSame('DB', $manager->get('db-flag')?->description);
            self::assertSame(1, $connection->query('SELECT COUNT(*) AS aggregate FROM feature_flags')->scalar());
            $manager->forget('db-flag');
            self::assertFalse($manager->has('db-flag'));
            self::assertSame(0, $connection->query('SELECT COUNT(*) AS aggregate FROM feature_flags')->scalar());
        });

        $recording = new RecordingConnection('sqlite');
        $recordingApp = $this->app([
            'features' => [
                'store' => [
                    'driver' => 'database',
                    'connection' => 'app.feature_db',
                    'table' => 'custom_flags',
                    'ensure_schema' => true,
                ],
            ],
        ], static function (Application $app) use ($recording): void {
            $app->getContainer()->value('app.feature_db', $recording);
        });
        $recordingManager = $recordingApp->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $recordingManager);
        self::assertInstanceOf(DatabaseFeatureStore::class, $recordingManager->store());
        self::assertCount(1, $recording->executions);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "custom_flags"', $recording->executions[0]['sql']);
        $recordingManager->set(new FeatureFlag('recorded', true));
        self::assertCount(2, $recording->executions);
        self::assertStringContainsString('INSERT INTO "custom_flags"', $recording->executions[1]['sql']);
        self::assertSame('recorded', $recording->executions[1]['params'][0]);
    }

    #[Test]
    public function wiresOptionalAuditSinkFromConfiguration(): void
    {
        $events = [];
        $app = $this->app([
            'features' => [
                'audit' => static function (FeatureAuditEvent $event) use (&$events): void {
                    $events[] = $event;
                },
                'flags' => ['seed' => true],
            ],
        ]);
        $manager = $app->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $manager);
        $manager->define(new FeatureFlag('audited', true), 'alice');
        self::assertCount(1, $events);
        self::assertSame(FeatureAuditEvent::ACTION_CREATED, $events[0]->action);
        self::assertSame('audited', $events[0]->flag);
        self::assertSame('alice', $events[0]->actor);

        $log = new InMemoryFeatureAuditLog();
        $logApp = $this->app([
            'features' => [
                'audit' => $log,
            ],
        ]);
        $logManager = $logApp->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $logManager);
        $logManager->set(new FeatureFlag('log-flag', false), 'ops');
        self::assertCount(1, $log->events());
        self::assertSame('ops', $log->events()[0]->actor);

        $serviceLog = new InMemoryFeatureAuditLog();
        $serviceApp = $this->app([
            'features' => [
                'audit' => 'app.feature_audit',
            ],
        ], static function (Application $app) use ($serviceLog): void {
            $app->getContainer()->value('app.feature_audit', $serviceLog);
        });
        $serviceManager = $serviceApp->get(FeatureManager::class);
        self::assertInstanceOf(FeatureManager::class, $serviceManager);
        $serviceManager->forget('missing');
        $serviceManager->define(new FeatureFlag('service-audit', true));
        $serviceManager->forget('service-audit');
        self::assertCount(2, $serviceLog->events());
        self::assertSame(FeatureAuditEvent::ACTION_CREATED, $serviceLog->events()[0]->action);
        self::assertSame(FeatureAuditEvent::ACTION_DELETED, $serviceLog->events()[1]->action);
    }

    #[Test]
    public function rejectsInvalidDatabaseAndAuditConfiguration(): void
    {
        $connection = new RecordingConnection('sqlite');
        $cases = [
            [['features' => ['store' => ['driver' => 'database']]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => 123]]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => '']]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => 'missing.db']]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => $connection, 'table' => 123]]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => $connection, 'table' => '']]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => $connection, 'table' => 'bad name']]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => $connection, 'table' => 'features;DROP']]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => $connection, 'cache_ttl' => 'fast']]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => $connection, 'cache_ttl' => -1]]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => $connection, 'cache_ttl' => -0.5]]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => $connection, 'cache_ttl' => true]]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => $connection, 'cache_ttl' => INF]]], null],
            [['features' => ['store' => ['driver' => 'database', 'connection' => $connection, 'ensure_schema' => 'yes']]], null],
            [['features' => ['audit' => 123]], null],
            [['features' => ['audit' => '']], null],
            [['features' => ['audit' => 'missing.audit']], null],
            [['features' => ['audit' => new stdClass()]], null],
            [['features' => ['audit' => 'bad.audit']], static function (Application $app): void {
                $app->getContainer()->value('bad.audit', new stdClass());
            }],
        ];

        foreach ($cases as [$config, $configure]) {
            $this->assertRejects($config, $configure);
        }

        $oracle = new RecordingConnection('oracle');
        $this->assertRejects(
            ['features' => ['store' => ['driver' => 'database', 'connection' => $oracle]]],
        );

        $this->assertRejects(
            ['features' => ['store' => ['driver' => 'database', 'connection' => 'wrong.type']]],
            static function (Application $app): void {
                $app->getContainer()->value('wrong.type', new stdClass());
            },
        );
    }
}
