<?php

declare(strict_types=1);

namespace Renesans\RateLimit\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionProperty;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\RateLimit\CallableKeyResolver;
use Renesans\RateLimit\ClientIpKeyResolver;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitKeyResolverInterface;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitMiddlewareOptions;
use Renesans\RateLimit\RateLimitResult;
use Renesans\RateLimit\RateLimitRule;
use Renesans\Bindings\RateLimit\RateLimitServiceProvider;
use Renesans\RateLimit\RateLimiter;
use Renesans\RateLimit\RateLimitStoreInterface;
use Renesans\RateLimit\RedisRateLimitStore;
use Renesans\RateLimit\UserOrIpKeyResolver;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Throwable;

final class RateLimitServiceProviderTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @rmdir($path);
        }

        $this->paths = [];
        parent::tearDown();
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-rate-limit-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config): Application
    {
        return new Application($this->tempDirectory(), new Config($config), new Env(['APP_ENV' => 'testing']));
    }

    private function resolveService(Application $app, string $id): mixed
    {
        return \call_user_func([$app, 'get'], $id);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function bootedApp(array $config): Application
    {
        $app = $this->app($config);
        $app->register(new RateLimitServiceProvider());
        $app->boot();

        return $app;
    }

    /**
     * @param array<string, mixed> $serverParams
     * @param array<string, string> $headers
     */
    private static function request(
        string $method = 'POST',
        string $path = '/login',
        array $serverParams = ['REMOTE_ADDR' => '203.0.113.5'],
        array $headers = [],
    ): ServerRequest {
        return new ServerRequest($method, $path, $headers, null, '1.1', $serverParams);
    }

    /**
     * @param ?\Closure(ServerRequestInterface): void $onHandle
     */
    private static function handler(ResponseInterface $response, ?\Closure $onHandle = null): RequestHandlerInterface
    {
        return new class ($response, $onHandle) implements RequestHandlerInterface {
            public function __construct(
                private readonly ResponseInterface $response,
                private readonly ?\Closure $onHandle,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if ($this->onHandle !== null) {
                    ($this->onHandle)($request);
                }

                return $this->response;
            }
        };
    }

    private static function redisClient(Application $app): RedisClient
    {
        return new RedisClient(
            new RedisOptions(host: '127.0.0.1', port: 1, connectTimeout: 0.1),
            null,
            $app->getLoop(),
        );
    }

    #[Test]
    public function itRegistersDefaultServicesFromEmptyConfig(): void
    {
        $app = $this->bootedApp([]);
        $store = $app->get(RateLimitStoreInterface::class);
        $limiter = $app->get(RateLimiter::class);
        $resolver = $app->get(RateLimitKeyResolverInterface::class);
        $options = $app->get(RateLimitMiddlewareOptions::class);
        $middleware = $app->get(RateLimitMiddleware::class);

        self::assertInstanceOf(InMemoryRateLimitStore::class, $store);
        self::assertSame($store, $app->get(InMemoryRateLimitStore::class));
        self::assertSame($store, $limiter->getStore());
        self::assertSame($limiter, $app->get(RateLimiter::class));
        self::assertInstanceOf(ClientIpKeyResolver::class, $resolver);
        self::assertSame($resolver, $app->get(ClientIpKeyResolver::class));
        self::assertInstanceOf(RateLimitMiddlewareOptions::class, $options);
        self::assertSame($options, $app->get(RateLimitMiddlewareOptions::class));
        self::assertFalse($options->includeLegacyHeaders);
        self::assertFalse($options->skipOptions);
        self::assertSame('rate_limit:', $options->keyPrefix);
        self::assertNull($options->onExceeded());
        self::assertInstanceOf(RateLimitMiddleware::class, $middleware);
        self::assertSame($middleware, $app->get(RateLimitMiddleware::class));

        $calls = 0;
        $response = $middleware->process(
            self::request(),
            self::handler(new Response(200, [], 'ok'), static function () use (&$calls): void {
                $calls++;
            }),
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $calls);
        self::assertFalse($response->hasHeader('RateLimit-Limit'));

        $app->shutdown();
    }

    #[Test]
    public function itRateLimitsRequestsWithConfiguredRulesOptionsAndKeyResolver(): void
    {
        $captured = null;
        $calls = 0;
        $onExceeded = static function (ServerRequestInterface $request, RateLimitResult $result) use (&$captured): ResponseInterface {
            $captured = $result;

            return new Response(429, ['Content-Type' => 'application/json'], '{"error":"too_many"}');
        };
        $app = $this->bootedApp([
            'rate_limit' => [
                'key_prefix' => 'custom:',
                'include_legacy_headers' => true,
                'skip_options' => true,
                'trusted_proxies' => ['10.0.0.0/8'],
                'clock' => static fn (): int => 1000,
                'on_exceeded' => $onExceeded,
                'rules' => [
                    [
                        'key' => 'login',
                        'max_attempts' => 1,
                        'decay_seconds' => 60,
                        'algorithm' => 'token_bucket',
                        'cost' => 1,
                    ],
                ],
            ],
        ]);

        $middleware = $app->get(RateLimitMiddleware::class);
        $handler = self::handler(new Response(200, ['X-Existing' => 'yes'], 'ok'), static function () use (&$calls): void {
            $calls++;
        });
        $request = self::request(
            'POST',
            '/login',
            ['REMOTE_ADDR' => '10.0.0.1'],
            ['X-Forwarded-For' => '203.0.113.5'],
        );

        $allowed = $middleware->process($request, $handler);
        self::assertSame(200, $allowed->getStatusCode());
        self::assertSame('yes', $allowed->getHeaderLine('X-Existing'));
        self::assertSame('1', $allowed->getHeaderLine('RateLimit-Limit'));
        self::assertSame('0', $allowed->getHeaderLine('RateLimit-Remaining'));
        self::assertSame('1', $allowed->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame(1, $calls);

        $exceeded = $middleware->process($request, $handler);
        self::assertSame(429, $exceeded->getStatusCode());
        self::assertSame('{"error":"too_many"}', (string) $exceeded->getBody());
        self::assertSame('application/json', $exceeded->getHeaderLine('Content-Type'));
        self::assertSame('1', $exceeded->getHeaderLine('RateLimit-Limit'));
        self::assertTrue((int) $exceeded->getHeaderLine('Retry-After') >= 1);
        self::assertSame('1', $exceeded->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame(1, $calls);
        self::assertInstanceOf(RateLimitResult::class, $captured);
        self::assertSame('custom:login:203.0.113.5', $captured->key);

        $optionsResponse = $middleware->process(
            self::request('OPTIONS', '/login', ['REMOTE_ADDR' => '10.0.0.1']),
            $handler,
        );
        self::assertSame(200, $optionsResponse->getStatusCode());
        self::assertFalse($optionsResponse->hasHeader('RateLimit-Limit'));
        self::assertSame(2, $calls);

        $app->shutdown();
    }

    #[Test]
    public function itMatchesRouteRulesFromListAndMap(): void
    {
        $app = $this->bootedApp([
            'rate_limit' => [
                'clock' => static fn (): int => 1000,
                'rules' => [
                    ['method' => 'POST', 'path' => '/login', 'key' => 'login-route', 'max_attempts' => 1, 'decay_seconds' => 60],
                    ['method' => '*', 'path' => '/any', 'key' => 'any-route', 'max_attempts' => 1, 'decay_seconds' => 60],
                ],
            ],
        ]);
        $middleware = $app->get(RateLimitMiddleware::class);
        $handler = self::handler(new Response(200, [], 'ok'));

        self::assertSame(200, $middleware->process(self::request('POST', '/login'), $handler)->getStatusCode());
        self::assertSame(429, $middleware->process(self::request('POST', '/login'), $handler)->getStatusCode());
        self::assertSame(200, $middleware->process(self::request('GET', '/login'), $handler)->getStatusCode());
        self::assertSame(200, $middleware->process(self::request('POST', '/other'), $handler)->getStatusCode());
        self::assertSame(200, $middleware->process(self::request('DELETE', '/any'), $handler)->getStatusCode());
        self::assertSame(429, $middleware->process(self::request('DELETE', '/any'), $handler)->getStatusCode());
        $app->shutdown();

        $captured = null;
        $mappedApp = $this->bootedApp([
            'rate_limit' => [
                'clock' => static fn (): int => 1000,
                'on_exceeded' => static function (ServerRequestInterface $request, RateLimitResult $result) use (&$captured): ResponseInterface {
                    $captured = $result;

                    return new Response(429, [], 'limited');
                },
                'rules' => [
                    'POST /mapped' => [
                        'max_attempts' => 1,
                        'decay_seconds' => 60,
                    ],
                ],
            ],
        ]);
        $mappedMiddleware = $mappedApp->get(RateLimitMiddleware::class);
        self::assertSame(200, $mappedMiddleware->process(self::request('POST', '/mapped'), $handler)->getStatusCode());
        self::assertSame(429, $mappedMiddleware->process(self::request('POST', '/mapped'), $handler)->getStatusCode());
        self::assertInstanceOf(RateLimitResult::class, $captured);
        self::assertSame('rate_limit:post-mapped:203.0.113.5', $captured->key);
        $mappedApp->shutdown();
    }

    #[Test]
    public function itFallsBackToLegacyRateLimitsAndAuthRateLimitsConfigSections(): void
    {
        $rateLimitsApp = $this->bootedApp([
            'rate_limits' => [
                'clock' => static fn (): int => 1000,
                'rules' => [
                    ['method' => 'POST', 'path' => '/auth/login', 'key' => 'auth-login', 'max_attempts' => 1, 'decay_seconds' => 60],
                ],
            ],
        ]);
        $middleware = $rateLimitsApp->get(RateLimitMiddleware::class);
        $handler = self::handler(new Response(200, [], 'ok'));
        self::assertSame(200, $middleware->process(self::request('POST', '/auth/login'), $handler)->getStatusCode());
        $limited = $middleware->process(self::request('POST', '/auth/login'), $handler);
        self::assertSame(429, $limited->getStatusCode());
        self::assertSame('1', $limited->getHeaderLine('RateLimit-Limit'));
        $rateLimitsApp->shutdown();

        $authApp = $this->bootedApp([
            'auth' => [
                'rate_limits' => [
                    'clock' => static fn (): int => 1000,
                    'trusted_proxies' => ['10.0.0.0/8'],
                    'rules' => [
                        ['method' => 'POST', 'path' => '/auth/login', 'key' => 'auth-login', 'max_attempts' => 1, 'decay_seconds' => 60],
                    ],
                ],
            ],
        ]);
        $authMiddleware = $authApp->get(RateLimitMiddleware::class);
        $request = self::request(
            'POST',
            '/auth/login',
            ['REMOTE_ADDR' => '10.0.0.1'],
            ['X-Forwarded-For' => '198.51.100.7'],
        );
        self::assertSame(200, $authMiddleware->process($request, $handler)->getStatusCode());
        self::assertSame(429, $authMiddleware->process($request, $handler)->getStatusCode());
        $authApp->shutdown();
    }

    #[Test]
    public function itSupportsExplicitRuleObjectsCallablesAndResolvers(): void
    {
        $singleRuleApp = $this->bootedApp([
            'rate_limit' => [
                'rule' => new RateLimitRule('single', 1, 60),
                'clock' => static fn (): int => 1000,
            ],
        ]);
        $middleware = $singleRuleApp->get(RateLimitMiddleware::class);
        $handler = self::handler(new Response(200, [], 'ok'));
        self::assertSame(200, $middleware->process(self::request(), $handler)->getStatusCode());
        self::assertSame(429, $middleware->process(self::request(), $handler)->getStatusCode());
        $singleRuleApp->shutdown();

        $resolvedApp = $this->bootedApp([
            'rate_limit' => [
                'clock' => static fn (): int => 1000,
                'rule_resolver' => static function (ServerRequestInterface $request): ?RateLimitRule {
                    return $request->getUri()->getPath() === '/limited'
                        ? new RateLimitRule('dynamic', 1, 60, \Renesans\RateLimit\RateLimitAlgorithm::SlidingWindow)
                        : null;
                },
            ],
        ]);
        $resolvedMiddleware = $resolvedApp->get(RateLimitMiddleware::class);
        self::assertSame(200, $resolvedMiddleware->process(self::request('POST', '/limited'), $handler)->getStatusCode());
        self::assertSame(429, $resolvedMiddleware->process(self::request('POST', '/limited'), $handler)->getStatusCode());
        $free = $resolvedMiddleware->process(self::request('POST', '/free'), $handler);
        self::assertSame(200, $free->getStatusCode());
        self::assertFalse($free->hasHeader('RateLimit-Limit'));
        $resolvedApp->shutdown();

        $callableRulesApp = $this->bootedApp([
            'rate_limit' => [
                'clock' => static fn (): int => 1000,
                'rules' => static fn (): RateLimitRule => new RateLimitRule('callable-rules', 1, 60),
            ],
        ]);
        $callableMiddleware = $callableRulesApp->get(RateLimitMiddleware::class);
        self::assertSame(200, $callableMiddleware->process(self::request(), $handler)->getStatusCode());
        self::assertSame(429, $callableMiddleware->process(self::request(), $handler)->getStatusCode());
        $callableRulesApp->shutdown();
    }

    #[Test]
    public function itSupportsExplicitConfigObjectsAndContainerOverrides(): void
    {
        $store = new InMemoryRateLimitStore();
        $keyResolver = new CallableKeyResolver(static fn (): string => 'account:1');
        $options = new RateLimitMiddlewareOptions(keyPrefix: 'obj:', includeLegacyHeaders: true);
        $limiter = new RateLimiter($store);
        $middleware = new RateLimitMiddleware($limiter, new RateLimitRule('obj', 1, 60), $keyResolver, null, $options);

        $app = $this->bootedApp([
            'rate_limit' => [
                'store' => $store,
                'key_resolver' => $keyResolver,
                'options' => $options,
                'limiter' => $limiter,
                'middleware' => $middleware,
            ],
        ]);

        self::assertSame($store, $app->get(RateLimitStoreInterface::class));
        self::assertSame($keyResolver, $app->get(RateLimitKeyResolverInterface::class));
        self::assertSame($options, $app->get(RateLimitMiddlewareOptions::class));
        self::assertSame($limiter, $app->get(RateLimiter::class));
        self::assertSame($middleware, $app->get(RateLimitMiddleware::class));
        $app->shutdown();

        $overrideApp = $this->app([
            'rate_limit' => [
                'store' => 'invalid-but-ignored',
                'key_resolver' => 123,
                'options' => 'invalid-but-ignored',
                'limiter' => 'invalid-but-ignored',
                'middleware' => 'invalid-but-ignored',
            ],
        ]);
        $overrideStore = new InMemoryRateLimitStore();
        $overrideResolver = new CallableKeyResolver(static fn (): string => 'di');
        $overrideOptions = new RateLimitMiddlewareOptions(keyPrefix: 'di:');
        $overrideLimiter = new RateLimiter($overrideStore);
        $overrideMiddleware = new RateLimitMiddleware($overrideLimiter, new RateLimitRule('di', 1, 60), $overrideResolver, null, $overrideOptions);
        $container = $overrideApp->getContainer();
        $container->value(RateLimitStoreInterface::class, $overrideStore);
        $container->value(RateLimitKeyResolverInterface::class, $overrideResolver);
        $container->value(RateLimitMiddlewareOptions::class, $overrideOptions);
        $container->value(RateLimiter::class, $overrideLimiter);
        $container->value(RateLimitMiddleware::class, $overrideMiddleware);
        $overrideApp->register(new RateLimitServiceProvider());
        $overrideApp->boot();

        self::assertSame($overrideStore, $overrideApp->get(RateLimitStoreInterface::class));
        self::assertSame($overrideResolver, $overrideApp->get(RateLimitKeyResolverInterface::class));
        self::assertSame($overrideOptions, $overrideApp->get(RateLimitMiddlewareOptions::class));
        self::assertSame($overrideLimiter, $overrideApp->get(RateLimiter::class));
        self::assertSame($overrideMiddleware, $overrideApp->get(RateLimitMiddleware::class));
        $overrideApp->shutdown();
    }

    #[Test]
    public function itReusesPreRegisteredConcreteStoreAndKeyResolver(): void
    {
        $store = new InMemoryRateLimitStore();
        $resolver = new ClientIpKeyResolver();
        $app = $this->app([
            'rate_limit' => [
                'store' => ['driver' => 'memory'],
                'key_resolver' => ['driver' => 'client_ip'],
            ],
        ]);
        $app->getContainer()->value(InMemoryRateLimitStore::class, $store);
        $app->getContainer()->value(ClientIpKeyResolver::class, $resolver);
        $app->register(new RateLimitServiceProvider());
        $app->boot();

        self::assertSame($store, $app->get(RateLimitStoreInterface::class));
        self::assertSame($store, $app->get(InMemoryRateLimitStore::class));
        self::assertSame($resolver, $app->get(RateLimitKeyResolverInterface::class));
        self::assertSame($resolver, $app->get(ClientIpKeyResolver::class));
        $app->shutdown();
    }

    #[Test]
    public function itResolvesStoresFromServiceRedisDatabaseConfigAndClock(): void
    {
        $customStore = new InMemoryRateLimitStore();
        $serviceApp = $this->app([
            'rate_limit' => [
                'store' => 'custom.store',
                'rule' => new RateLimitRule('r', 1, 60),
            ],
        ]);
        $serviceApp->getContainer()->value('custom.store', $customStore);
        $serviceApp->register(new RateLimitServiceProvider());
        $serviceApp->boot();
        self::assertSame($customStore, $serviceApp->get(RateLimitStoreInterface::class));
        $serviceApp->shutdown();

        $databaseApp = $this->app([
            'rate_limit' => [
                'store' => ['driver' => 'database', 'id' => 'db.store'],
            ],
        ]);
        $databaseApp->getContainer()->value('db.store', $customStore);
        $databaseApp->register(new RateLimitServiceProvider());
        $databaseApp->boot();
        self::assertSame($customStore, $databaseApp->get(RateLimitStoreInterface::class));
        $databaseApp->shutdown();

        $serviceDriverApp = $this->app([
            'rate_limit' => [
                'store' => ['driver' => 'service', 'id' => 'service.store'],
            ],
        ]);
        $serviceDriverApp->getContainer()->value('service.store', $customStore);
        $serviceDriverApp->register(new RateLimitServiceProvider());
        $serviceDriverApp->boot();
        self::assertSame($customStore, $serviceDriverApp->get(RateLimitStoreInterface::class));
        $serviceDriverApp->shutdown();

        $clockApp = $this->bootedApp([
            'rate_limit' => [
                'clock' => static fn (): int => 1000,
                'store' => ['driver' => 'memory', 'max_keys' => 5],
            ],
        ]);
        $store = $clockApp->get(RateLimitStoreInterface::class);
        self::assertInstanceOf(InMemoryRateLimitStore::class, $store);
        $result = $clockApp->get(RateLimiter::class)->attempt('bucket', 2, 60);
        self::assertTrue($result->isAllowed());
        self::assertSame(1020, $result->resetAt);
        $clockApp->shutdown();

        $redisApp = $this->app([
            'rate_limit' => [
                'store' => [
                    'driver' => 'redis',
                    'prefix' => 'rl:test:',
                    'client' => RedisClient::class,
                ],
            ],
        ]);
        $client = self::redisClient($redisApp);
        $redisApp->getContainer()->value(RedisClient::class, $client);
        $redisApp->register(new RateLimitServiceProvider());
        $redisApp->boot();
        try {
            $store = $redisApp->get(RateLimitStoreInterface::class);
            self::assertInstanceOf(RedisRateLimitStore::class, $store);
            self::assertSame($store, $redisApp->get(RedisRateLimitStore::class));
            self::assertSame('rl:test:', $store->keyPrefix());
            $redisApp->shutdown();
            self::assertFalse($client->getPool()->isClosed());
        } finally {
            if (!$client->getPool()->isClosed()) {
                $client->close();
            }
        }

        $redisConnectionApp = $this->bootedApp([
            'rate_limit' => [
                'store' => [
                    'driver' => 'redis',
                    'prefix' => 'rl:conn:',
                    'client' => [
                        'host' => '127.0.0.1',
                        'port' => 1,
                        'connect_timeout' => 0.1,
                    ],
                ],
            ],
        ]);
        $store = $redisConnectionApp->get(RateLimitStoreInterface::class);
        self::assertInstanceOf(RedisRateLimitStore::class, $store);
        $property = new ReflectionProperty(RedisRateLimitStore::class, 'client');
        $redisClient = $property->getValue($store);
        self::assertInstanceOf(RedisClient::class, $redisClient);
        self::assertFalse($redisClient->getPool()->isClosed());
        $redisConnectionApp->shutdown();
        self::assertTrue($redisClient->getPool()->isClosed());

        $namedApp = $this->bootedApp([
            'redis' => [
                'connections' => [
                    'limits' => [
                        'host' => '127.0.0.1',
                        'port' => 1,
                        'connect_timeout' => 0.1,
                    ],
                ],
            ],
            'rate_limit' => [
                'store' => [
                    'driver' => 'redis',
                    'prefix' => 'rl:named:',
                    'connection' => 'limits',
                ],
            ],
        ]);
        $store = $namedApp->get(RateLimitStoreInterface::class);
        self::assertInstanceOf(RedisRateLimitStore::class, $store);
        self::assertSame('rl:named:', $store->keyPrefix());
        $property = new ReflectionProperty(RedisRateLimitStore::class, 'client');
        $redisClient = $property->getValue($store);
        self::assertInstanceOf(RedisClient::class, $redisClient);
        $namedApp->shutdown();
        self::assertTrue($redisClient->getPool()->isClosed());
    }

    #[Test]
    public function itBuildsConfiguredKeyResolvers(): void
    {
        $clientIpApp = $this->bootedApp([
            'rate_limit' => [
                'key_resolver' => [
                    'driver' => 'client_ip',
                    'trusted_proxies' => ['10.0.0.0/8'],
                ],
            ],
        ]);
        $resolver = $clientIpApp->get(RateLimitKeyResolverInterface::class);
        self::assertInstanceOf(ClientIpKeyResolver::class, $resolver);
        self::assertSame($resolver, $clientIpApp->get(ClientIpKeyResolver::class));
        self::assertSame('203.0.113.9', $resolver->resolve(self::request(
            'GET',
            '/',
            ['REMOTE_ADDR' => '10.0.0.1'],
            ['X-Forwarded-For' => '203.0.113.9'],
        )));
        $clientIpApp->shutdown();

        $userOrIpApp = $this->bootedApp([
            'rate_limit' => [
                'trusted_proxies' => ['10.0.0.0/8'],
                'key_resolver' => [
                    'driver' => 'user_or_ip',
                    'user_id_resolver' => static function (ServerRequestInterface $request): ?string {
                        $value = $request->getAttribute('uid');

                        return is_string($value) ? $value : null;
                    },
                    'fallback' => [
                        'driver' => 'client_ip',
                        'trusted_proxies' => ['10.0.0.0/8'],
                    ],
                ],
            ],
        ]);
        $resolver = $userOrIpApp->get(RateLimitKeyResolverInterface::class);
        self::assertInstanceOf(UserOrIpKeyResolver::class, $resolver);
        self::assertSame($resolver, $userOrIpApp->get(UserOrIpKeyResolver::class));
        self::assertSame('user:42', $resolver->resolve(self::request('GET', '/')->withAttribute('uid', '42')));
        self::assertSame('203.0.113.9', $resolver->resolve(self::request(
            'GET',
            '/',
            ['REMOTE_ADDR' => '10.0.0.1'],
            ['X-Forwarded-For' => '203.0.113.9'],
        )));
        $userOrIpApp->shutdown();

        $defaultUserOrIpApp = $this->bootedApp([
            'rate_limit' => [
                'key_resolver' => 'user_or_ip',
            ],
        ]);
        $resolver = $defaultUserOrIpApp->get(RateLimitKeyResolverInterface::class);
        self::assertInstanceOf(UserOrIpKeyResolver::class, $resolver);
        self::assertSame('user:7', $resolver->resolve(self::request('GET', '/')->withAttribute('user_id', '7')));
        self::assertSame('203.0.113.5', $resolver->resolve(self::request('GET', '/')));
        $defaultUserOrIpApp->shutdown();

        $callableApp = $this->bootedApp([
            'rate_limit' => [
                'key_resolver' => [
                    'driver' => 'callable',
                    'resolver' => static function (ServerRequestInterface $request): string {
                        return 'account:' . (string) $request->getAttribute('account', 'anonymous');
                    },
                ],
            ],
        ]);
        $resolver = $callableApp->get(RateLimitKeyResolverInterface::class);
        self::assertInstanceOf(CallableKeyResolver::class, $resolver);
        self::assertSame('account:a1', $resolver->resolve(self::request('GET', '/')->withAttribute('account', 'a1')));
        $callableApp->shutdown();

        $callableServiceApp = $this->app([
            'rate_limit' => [
                'key_resolver' => [
                    'driver' => 'callable',
                    'resolver' => 'resolver.callable',
                ],
            ],
        ]);
        $callableServiceApp->getContainer()->value(
            'resolver.callable',
            static fn (ServerRequestInterface $request): string => 'svc:' . $request->getMethod(),
        );
        $callableServiceApp->register(new RateLimitServiceProvider());
        $callableServiceApp->boot();
        self::assertSame(
            'svc:POST',
            $callableServiceApp->get(RateLimitKeyResolverInterface::class)->resolve(self::request('POST', '/')),
        );
        $callableServiceApp->shutdown();

        $serviceResolver = new CallableKeyResolver(static fn (): string => 'service:resolved');
        $serviceApp = $this->app([
            'rate_limit' => [
                'key_resolver' => 'resolver.service',
            ],
        ]);
        $serviceApp->getContainer()->value('resolver.service', $serviceResolver);
        $serviceApp->register(new RateLimitServiceProvider());
        $serviceApp->boot();
        self::assertSame($serviceResolver, $serviceApp->get(RateLimitKeyResolverInterface::class));
        $serviceApp->shutdown();

        $configuredServiceApp = $this->app([
            'rate_limit' => [
                'key_resolver' => ['driver' => 'service', 'id' => 'resolver.service'],
            ],
        ]);
        $configuredServiceApp->getContainer()->value('resolver.service', $serviceResolver);
        $configuredServiceApp->register(new RateLimitServiceProvider());
        $configuredServiceApp->boot();
        self::assertSame($serviceResolver, $configuredServiceApp->get(RateLimitKeyResolverInterface::class));
        $configuredServiceApp->shutdown();
    }

    #[Test]
    public function itIsLazyForHeavyAndMiddlewareDependenciesDuringBoot(): void
    {
        $redisApp = $this->app([
            'rate_limit' => [
                'store' => ['driver' => 'redis'],
            ],
        ]);
        $redisApp->register(new RateLimitServiceProvider());
        $redisApp->boot();

        try {
            $this->resolveService($redisApp, RateLimitStoreInterface::class);
            self::fail('Expected InvalidRateLimitException for missing Redis client');
        } catch (InvalidRateLimitException $exception) {
            self::assertStringContainsString('Redis', $exception->getMessage());
        } finally {
            $redisApp->shutdown();
        }

        $rulesApp = $this->app([
            'rate_limit' => [
                'rules' => [
                    ['key' => 'broken', 'max_attempts' => 0, 'decay_seconds' => 60],
                ],
            ],
        ]);
        $rulesApp->register(new RateLimitServiceProvider());
        $rulesApp->boot();

        try {
            $this->resolveService($rulesApp, RateLimitMiddleware::class);
            self::fail('Expected InvalidRateLimitException for invalid rule');
        } catch (InvalidRateLimitException) {
            self::addToAssertionCount(1);
        } finally {
            $rulesApp->shutdown();
        }
    }

    #[Test]
    public function itRejectsInvalidConfiguration(): void
    {
        $invalidConfigs = [
            ['rate_limit' => 'invalid'],
            ['rate_limits' => 'invalid'],
            ['auth' => ['rate_limits' => 'invalid']],
            ['rate_limit' => ['store' => '']],
            ['rate_limit' => ['store' => 123]],
            ['rate_limit' => ['store' => 'unknown.service']],
            ['rate_limit' => ['store' => ['driver' => 123]]],
            ['rate_limit' => ['store' => ['driver' => 'unknown']]],
            ['rate_limit' => ['store' => ['driver' => 'memory', 'max_keys' => 0]]],
            ['rate_limit' => ['store' => ['driver' => 'memory', 'max_keys' => 'bad']]],
            ['rate_limit' => ['store' => ['driver' => 'memory', 'clock' => 123]]],
            ['rate_limit' => ['store' => ['driver' => 'memory', 'clock' => 'missing.clock']]],
            ['rate_limit' => ['store' => ['driver' => 'service']]],
            ['rate_limit' => ['store' => ['driver' => 'service', 'id' => 'missing.store']]],
            ['rate_limit' => ['store' => ['driver' => 'database', 'id' => '']]],
            ['rate_limit' => ['store' => ['driver' => 'redis', 'prefix' => '']]],
            ['rate_limit' => ['store' => ['driver' => 'redis', 'prefix' => 123]]],
            ['rate_limit' => ['store' => ['driver' => 'redis', 'client' => 123]]],
            ['rate_limit' => ['store' => ['driver' => 'redis', 'client' => 'missing.client']]],
            ['rate_limit' => ['store' => ['driver' => 'redis', 'connection' => 123]]],
            ['rate_limit' => ['store' => ['driver' => 'redis', 'connection' => 'missing']]],
            ['rate_limit' => ['store' => ['driver' => 'redis', 'client' => ['host' => '127.0.0.1', 'port' => 0]]]],
            ['rate_limit' => ['store' => ['driver' => 'redis', 'client' => ['host' => '127.0.0.1', 'port' => 1, 'pool' => 'bad']]]],
            ['rate_limit' => ['store' => ['driver' => 'redis', 'redis' => 'bad']]],
            ['rate_limit' => ['key_resolver' => 123]],
            ['rate_limit' => ['key_resolver' => '']],
            ['rate_limit' => ['key_resolver' => 'missing.resolver']],
            ['rate_limit' => ['key_resolver' => ['driver' => 123]]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'unknown']]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'service']]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'service', 'id' => 'missing.resolver']]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'callable']]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'callable', 'resolver' => 123]]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'callable', 'resolver' => 'missing.resolver']]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'client_ip', 'trusted_proxies' => 'bad']]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'client_ip', 'trusted_proxies' => ['not-an-ip']]]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'user_or_ip', 'user_id_resolver' => 123]]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'user_or_ip', 'user_id_resolver' => 'missing.resolver']]],
            ['rate_limit' => ['key_resolver' => ['driver' => 'user_or_ip', 'fallback' => 'missing.resolver']]],
            ['rate_limit' => ['trusted_proxies' => 'bad']],
            ['rate_limit' => ['trusted_proxies' => ['not-an-ip']]],
            ['rate_limit' => ['options' => 'bad']],
            ['rate_limit' => ['include_legacy_headers' => 'yes']],
            ['rate_limit' => ['skip_options' => 'yes']],
            ['rate_limit' => ['key_prefix' => 123]],
            ['rate_limit' => ['on_exceeded' => 123]],
            ['rate_limit' => ['on_exceeded' => 'missing.service']],
            ['rate_limit' => ['limiter' => 'bad']],
            ['rate_limit' => ['clock' => 123]],
            ['rate_limit' => ['clock' => 'missing.clock']],
            ['rate_limit' => ['middleware' => 'bad']],
            ['rate_limit' => ['rule' => 123]],
            ['rate_limit' => ['rule' => 'missing.rule.service']],
            ['rate_limit' => ['rules' => 123]],
            ['rate_limit' => ['rules' => 'missing.rule.service']],
            ['rate_limit' => ['rule_resolver' => 123]],
            ['rate_limit' => ['rule_resolver' => 'missing.resolver']],
            ['rate_limit' => ['rules' => [123]]],
            ['rate_limit' => ['rules' => [['key' => '', 'max_attempts' => 1, 'decay_seconds' => 60]]]],
            ['rate_limit' => ['rules' => [['max_attempts' => 1, 'decay_seconds' => 60]]]],
            ['rate_limit' => ['rules' => [['key' => 'r', 'max_attempts' => 0, 'decay_seconds' => 60]]]],
            ['rate_limit' => ['rules' => [['key' => 'r', 'max_attempts' => 1, 'decay_seconds' => 0]]]],
            ['rate_limit' => ['rules' => [['key' => 'r', 'max_attempts' => 'abc', 'decay_seconds' => 60]]]],
            ['rate_limit' => ['rules' => [['key' => 'r', 'max_attempts' => 1, 'decay_seconds' => 60, 'algorithm' => 'bad']]]],
            ['rate_limit' => ['rules' => [['key' => 'r', 'max_attempts' => 1, 'decay_seconds' => 60, 'cost' => 0]]]],
            ['rate_limit' => ['rules' => [['method' => 'POST', 'path' => 'login', 'key' => 'r', 'max_attempts' => 1, 'decay_seconds' => 60]]]],
            ['rate_limit' => ['rules' => [['method' => 'P0ST', 'path' => '/x', 'key' => 'r', 'max_attempts' => 1, 'decay_seconds' => 60]]]],
            ['rate_limit' => ['rules' => [['method' => 'POST']]]],
            ['rate_limit' => ['rule' => ['key' => 'r', 'max_attempts' => 1, 'decay_seconds' => 60, 'method' => 'POST']]],
            ['rate_limit' => ['rules' => ['BADKEY' => ['key' => 'r', 'max_attempts' => 1, 'decay_seconds' => 60]]]],
            ['rate_limit' => ['rules' => ['POST /x' => 123]]],
        ];

        foreach ($invalidConfigs as $index => $config) {
            $app = $this->app($config);
            $app->register(new RateLimitServiceProvider());

            try {
                $app->boot();
                $app->get(RateLimitMiddleware::class);
                self::fail('Expected InvalidRateLimitException for invalid configuration #' . $index);
            } catch (InvalidRateLimitException) {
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
