<?php

declare(strict_types=1);

namespace Renesans\Session\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionProperty;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Cookie\SameSite;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Session\FileSessionStore;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\RedisSessionStore;
use Renesans\Session\SessionException;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;
use Renesans\Bindings\Session\SessionServiceProvider;
use Renesans\Session\SessionStoreInterface;
use Throwable;

final class SessionServiceProviderTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            $this->removePath($path);
        }

        $this->paths = [];
        parent::tearDown();
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-session-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    private function removePath(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $this->removePath($path . '/' . $entry);
            }
        }

        @rmdir($path);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config): Application
    {
        return new Application($this->tempDirectory(), new Config($config), new Env());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function bootedApp(array $config): Application
    {
        $app = $this->app($config);
        $app->register(new SessionServiceProvider());
        $app->boot();

        return $app;
    }

    private static function redisClient(Application $app): RedisClient
    {
        return new RedisClient(
            new RedisOptions(host: '127.0.0.1', port: 1, connectTimeout: 0.1),
            null,
            $app->getLoop(),
        );
    }

    private static function storePrefix(RedisSessionStore $store): string
    {
        $property = new ReflectionProperty(RedisSessionStore::class, 'prefix');

        $value = $property->getValue($store);
        self::assertIsString($value);

        return $value;
    }

    #[Test]
    public function itRegistersDefaultFileStackLazilyFromEmptyConfig(): void
    {
        $app = $this->bootedApp([]);
        $basePath = $app->basePath();
        $directory = $basePath . '/storage/sessions';
        self::assertDirectoryDoesNotExist($directory);

        $store = $app->get(SessionStoreInterface::class);
        $options = $app->get(SessionOptions::class);
        $manager = $app->get(SessionManager::class);
        $middleware = $app->get(SessionMiddleware::class);

        self::assertInstanceOf(FileSessionStore::class, $store);
        self::assertSame($store, $app->get(FileSessionStore::class));
        self::assertDirectoryExists($directory);
        self::assertEquals(SessionOptions::default(), $options);
        self::assertSame($options, $app->get(SessionOptions::class));
        self::assertInstanceOf(SessionManager::class, $manager);
        self::assertSame($manager, $app->get(SessionManager::class));
        self::assertSame($store, $manager->getStore());
        self::assertSame($options, $manager->getOptions());
        self::assertInstanceOf(SessionMiddleware::class, $middleware);
        self::assertSame($middleware, $app->get(SessionMiddleware::class));

        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], 'ok');
            }
        };
        $response = $middleware->process(new ServerRequest('GET', 'https://example.com/'), $handler);
        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $response->getHeader('Set-Cookie'));

        $app->shutdown();
    }

    #[Test]
    public function itBuildsOptionsAndMemoryStoreFromConfig(): void
    {
        $now = 1000;
        $app = $this->bootedApp([
            'session' => [
                'driver' => 'memory',
                'cookie_name' => 'sid',
                'cookie_lifetime' => 3600,
                'idle_timeout' => 600,
                'absolute_timeout' => 7200,
                'secure' => false,
                'http_only' => false,
                'same_site' => 'strict',
                'cookie_path' => '/app',
                'domain' => 'example.com',
                'partitioned' => true,
                'signer' => 'secret-key',
                'gc_probability' => 0,
                'id_bytes' => 16,
                'clock' => static function () use (&$now): int {
                    return $now;
                },
            ],
        ]);

        $store = $app->get(SessionStoreInterface::class);
        $options = $app->get(SessionOptions::class);
        $manager = $app->get(SessionManager::class);

        self::assertInstanceOf(InMemorySessionStore::class, $store);
        self::assertSame($store, $app->get(InMemorySessionStore::class));
        self::assertInstanceOf(SessionOptions::class, $options);
        self::assertSame('sid', $options->cookieName);
        self::assertSame(3600, $options->cookieLifetime);
        self::assertSame(600, $options->idleTimeout);
        self::assertSame(7200, $options->absoluteTimeout);
        self::assertFalse($options->secure);
        self::assertFalse($options->httpOnly);
        self::assertSame(SameSite::Strict, $options->sameSite);
        self::assertSame('/app', $options->path);
        self::assertSame('example.com', $options->domain);
        self::assertTrue($options->partitioned);
        self::assertNotNull($options->signer);
        self::assertSame(0, $options->gcProbability);
        self::assertSame(16, $options->idBytes);
        self::assertInstanceOf(SessionManager::class, $manager);
        self::assertSame(1000, $manager->now());

        $session = $manager->start(new ServerRequest('GET', 'https://example.com/'));
        $session->set('key', 'value');
        $cookie = $manager->save($session);
        self::assertNotNull($cookie);
        self::assertSame('sid', $cookie->name);
        self::assertNotSame($session->id(), $cookie->value);
        self::assertStringContainsString('.', $cookie->value);

        $app->shutdown();
    }

    #[Test]
    public function itAcceptsSameSiteEnumAndListOfSignerSecrets(): void
    {
        $app = $this->bootedApp([
            'session' => [
                'driver' => 'memory',
                'same_site' => SameSite::None,
                'secure' => true,
                'signer' => ['new-secret', 'old-secret'],
                'domain' => '',
            ],
        ]);

        $options = $app->get(SessionOptions::class);
        self::assertSame(SameSite::None, $options->sameSite);
        self::assertNotNull($options->signer);
        self::assertNull($options->domain);
        $app->shutdown();
    }

    #[Test]
    public function itUsesExplicitConfigObjectsAsOverrides(): void
    {
        $store = new InMemorySessionStore();
        $options = new SessionOptions(cookieName: 'cfg_session', secure: false, gcProbability: 0);
        $manager = new SessionManager($store, $options);
        $middleware = new SessionMiddleware($manager);

        $app = $this->bootedApp([
            'session' => [
                'driver' => 'unknown-ignored-when-store-object-is-provided',
                'store' => $store,
                'options' => $options,
                'manager' => $manager,
                'middleware' => $middleware,
            ],
        ]);

        self::assertSame($store, $app->get(SessionStoreInterface::class));
        self::assertSame($options, $app->get(SessionOptions::class));
        self::assertSame($manager, $app->get(SessionManager::class));
        self::assertSame($middleware, $app->get(SessionMiddleware::class));

        $app->shutdown();
    }

    #[Test]
    public function itRespectsServicesRegisteredInContainerBeforeBoot(): void
    {
        $app = $this->app([
            'session' => [
                'driver' => 'memory',
                'cookie_name' => 'from_config',
            ],
        ]);
        $store = new InMemorySessionStore();
        $options = new SessionOptions(cookieName: 'from_di', secure: false, gcProbability: 0);
        $manager = new SessionManager($store, $options);
        $middleware = new SessionMiddleware($manager);
        $container = $app->getContainer();
        $container->value(SessionStoreInterface::class, $store);
        $container->value(SessionOptions::class, $options);
        $container->value(SessionManager::class, $manager);
        $container->value(SessionMiddleware::class, $middleware);

        $app->register(new SessionServiceProvider());
        $app->boot();

        self::assertSame($store, $app->get(SessionStoreInterface::class));
        self::assertSame($options, $app->get(SessionOptions::class));
        self::assertSame($manager, $app->get(SessionManager::class));
        self::assertSame($middleware, $app->get(SessionMiddleware::class));

        $app->shutdown();
    }

    #[Test]
    public function itReusesPreRegisteredStoreAndBuildsRemainingServices(): void
    {
        $app = $this->app([
            'session' => [
                'driver' => 'memory',
                'cookie_name' => 'built_cookie',
            ],
        ]);
        $store = new InMemorySessionStore();
        $app->getContainer()->value(SessionStoreInterface::class, $store);
        $app->register(new SessionServiceProvider());
        $app->boot();

        self::assertSame($store, $app->get(SessionStoreInterface::class));
        $options = $app->get(SessionOptions::class);
        self::assertInstanceOf(SessionOptions::class, $options);
        self::assertSame('built_cookie', $options->cookieName);
        self::assertSame($store, $app->get(SessionManager::class)->getStore());

        $app->shutdown();
    }

    #[Test]
    public function itBuildsRedisStoreFromRegisteredClientWithoutClosingIt(): void
    {
        $app = $this->app([]);
        $client = self::redisClient($app);
        $app->getContainer()->value(RedisClient::class, $client);

        $app->getConfig()->set('session', [
            'driver' => 'redis',
            'redis' => [
                'prefix' => 'custom:session:',
                'client' => RedisClient::class,
            ],
        ]);
        $app->register(new SessionServiceProvider());
        $app->boot();

        try {
            $store = $app->get(SessionStoreInterface::class);
            self::assertInstanceOf(RedisSessionStore::class, $store);
            self::assertSame($store, $app->get(RedisSessionStore::class));
            self::assertSame('custom:session:', self::storePrefix($store));

            $app->shutdown();
            self::assertFalse($client->getPool()->isClosed());
        } finally {
            if (!$client->getPool()->isClosed()) {
                $client->close();
            }
        }
    }

    #[Test]
    public function itBuildsRedisStoreFromConnectionConfigAndClosesClientOnShutdown(): void
    {
        $app = $this->bootedApp([
            'session' => [
                'driver' => 'redis',
                'redis' => [
                    'prefix' => 'conn:session:',
                    'client' => [
                        'host' => '127.0.0.1',
                        'port' => 1,
                        'connect_timeout' => 0.1,
                    ],
                ],
            ],
        ]);

        $store = $app->get(SessionStoreInterface::class);
        self::assertInstanceOf(RedisSessionStore::class, $store);
        self::assertSame('conn:session:', self::storePrefix($store));

        $property = new ReflectionProperty(RedisSessionStore::class, 'redis');
        $client = $property->getValue($store);
        self::assertInstanceOf(RedisClient::class, $client);
        self::assertFalse($client->getPool()->isClosed());

        $app->shutdown();
        self::assertTrue($client->getPool()->isClosed());
    }

    #[Test]
    public function itResolvesNamedRedisConnection(): void
    {
        $app = $this->bootedApp([
            'redis' => [
                'connections' => [
                    'sessions' => [
                        'host' => '127.0.0.1',
                        'port' => 1,
                        'connect_timeout' => 0.1,
                    ],
                ],
            ],
            'session' => [
                'driver' => 'redis',
                'redis' => [
                    'prefix' => 'named:session:',
                    'connection' => 'sessions',
                ],
            ],
        ]);

        $store = $app->get(SessionStoreInterface::class);
        self::assertInstanceOf(RedisSessionStore::class, $store);
        self::assertSame('named:session:', self::storePrefix($store));

        $property = new ReflectionProperty(RedisSessionStore::class, 'redis');
        $client = $property->getValue($store);
        self::assertInstanceOf(RedisClient::class, $client);
        $app->shutdown();
        self::assertTrue($client->getPool()->isClosed());
    }

    #[Test]
    public function itUsesRootRedisConfigWhenRedisSectionIsOmitted(): void
    {
        $app = $this->bootedApp([
            'redis' => [
                'host' => '127.0.0.1',
                'port' => 1,
                'connect_timeout' => 0.1,
            ],
            'session' => [
                'driver' => 'redis',
                'prefix' => 'root:session:',
            ],
        ]);

        $store = $app->get(SessionStoreInterface::class);
        self::assertInstanceOf(RedisSessionStore::class, $store);
        self::assertSame('root:session:', self::storePrefix($store));

        $property = new ReflectionProperty(RedisSessionStore::class, 'redis');
        $client = $property->getValue($store);
        self::assertInstanceOf(RedisClient::class, $client);
        $app->shutdown();
        self::assertTrue($client->getPool()->isClosed());
    }

    #[Test]
    public function itIsLazyForHeavyDependenciesDuringBoot(): void
    {
        $app = $this->app([
            'session' => [
                'driver' => 'redis',
                'redis' => ['prefix' => 'lazy:'],
            ],
        ]);

        $app->register(new SessionServiceProvider());
        $app->boot();

        try {
            $app->get(SessionStoreInterface::class);
            self::fail('Expected SessionException for missing Redis client');
        } catch (SessionException $exception) {
            self::assertStringContainsString('Redis', $exception->getMessage());
        }
    }

    #[Test]
    public function itRejectsInvalidConfiguration(): void
    {
        $invalidConfigs = [
            ['session' => 'invalid'],
            ['session' => ['driver' => 'unknown']],
            ['session' => ['driver' => 123]],
            ['session' => ['driver' => 'file', 'directory' => '']],
            ['session' => ['driver' => 'file', 'directory' => 123]],
            ['session' => ['driver' => 'memory', 'cookie_name' => 123]],
            ['session' => ['driver' => 'memory', 'cookie_lifetime' => 'abc']],
            ['session' => ['driver' => 'memory', 'secure' => 'yes']],
            ['session' => ['driver' => 'memory', 'same_site' => 'invalid']],
            ['session' => ['driver' => 'memory', 'same_site' => 123]],
            ['session' => ['driver' => 'memory', 'domain' => 123]],
            ['session' => ['driver' => 'memory', 'signer' => 123]],
            ['session' => ['driver' => 'memory', 'signer' => [123]]],
            ['session' => ['driver' => 'memory', 'signer' => []]],
            ['session' => ['driver' => 'memory', 'idle_timeout' => 3600, 'absolute_timeout' => 1800]],
            ['session' => ['driver' => 'memory', 'cookie_name' => 'bad name']],
            ['session' => ['driver' => 'memory', 'options' => 'bad']],
            ['session' => ['driver' => 'memory', 'manager' => 'bad']],
            ['session' => ['driver' => 'memory', 'middleware' => 'bad']],
            ['session' => ['driver' => 'memory', 'clock' => 'missing.clock.service']],
            ['session' => ['driver' => 'memory', 'store' => '']],
            ['session' => ['driver' => 'memory', 'store' => 'missing.store.service']],
            ['session' => ['driver' => 'memory', 'store' => 123]],
            ['session' => ['driver' => 'file', 'store' => ['driver' => 'unknown']]],
            ['session' => ['driver' => 'redis']],
            ['session' => ['driver' => 'redis', 'redis' => 123]],
            ['session' => ['driver' => 'redis', 'redis' => ['prefix' => '']]],
            ['session' => ['driver' => 'redis', 'redis' => ['client' => 123]]],
            ['session' => ['driver' => 'redis', 'redis' => ['client' => 'missing.client']]],
            ['session' => ['driver' => 'redis', 'redis' => ['connection' => '']]],
            ['session' => ['driver' => 'redis', 'redis' => ['connection' => 'missing']]],
            ['session' => ['driver' => 'redis', 'redis' => ['client' => ['host' => '127.0.0.1', 'port' => 0]]]],
            ['session' => ['driver' => 'redis', 'redis' => ['client' => ['host' => '127.0.0.1', 'port' => 1, 'pool' => 'invalid']]]],
            ['session' => ['driver' => 'redis', 'redis' => ['client' => ['host' => '127.0.0.1', 'port' => 1, 'pool' => ['max_connections' => 'bad']]]]],
            ['session' => ['driver' => 'redis', 'redis' => ['client' => ['host' => '127.0.0.1', 'port' => 1, 'pool' => ['idle_timeout' => true]]]]],
        ];

        foreach ($invalidConfigs as $index => $config) {
            $app = $this->app($config);
            $app->register(new SessionServiceProvider());

            try {
                $app->boot();
                $app->get(SessionMiddleware::class);
                self::fail('Expected SessionException for invalid configuration #' . $index);
            } catch (SessionException) {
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
    }
}
