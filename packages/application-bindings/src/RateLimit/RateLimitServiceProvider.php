<?php

declare(strict_types=1);

namespace Renesans\Bindings\RateLimit;

use Renesans\RateLimit\CallableKeyResolver;
use Renesans\RateLimit\ClientIpKeyResolver;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitKeyResolverInterface;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitMiddlewareOptions;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimitStoreInterface;
use Renesans\RateLimit\RateLimiter;
use Renesans\RateLimit\RedisRateLimitStore;
use Renesans\RateLimit\UserOrIpKeyResolver;
use Closure;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\DI\Container;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;
use Throwable;

final class RateLimitServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $config = self::readConfig($app);
        $container = $app->getContainer();

        self::registerStore($app, $config, $container);
        self::registerKeyResolver($app, $config, $container);
        self::registerMiddlewareOptions($app, $config, $container);
        self::registerLimiter($app, $config, $container);
        self::registerMiddleware($app, $config, $container);
    }

    public function boot(Application $app): void
    {
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function readConfig(Application $app): array
    {
        $repository = $app->getConfig();

        foreach (['rate_limit', 'rate_limits', 'auth.rate_limits'] as $key) {
            $value = $repository->get($key);

            if ($value === null) {
                continue;
            }

            if (!is_array($value)) {
                throw new InvalidRateLimitException(sprintf("Configuration '%s' must be an array", $key));
            }

            return $value;
        }

        return [];
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function registerStore(Application $app, array $config, Container $container): void
    {
        if ($container->isRegistered(RateLimitStoreInterface::class)) {
            return;
        }

        $store = array_key_exists('store', $config) ? $config['store'] : 'memory';

        if ($store instanceof RateLimitStoreInterface) {
            $container->value(RateLimitStoreInterface::class, $store);

            return;
        }

        if (is_string($store)) {
            if (trim($store) === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.store' must not be empty");
            }

            $driver = self::normalizeStoreDriver($store);

            match ($driver) {
                'memory' => self::registerMemoryStore($app, $config, $config, $container),
                'redis' => self::registerRedisStore($app, $config, $config, $container),
                'database', 'sql' => self::registerDatabaseStore($config, $config, $container),
                'service', 'container' => self::registerConfiguredServiceStore($config, $config, $container),
                default => self::registerServiceStore($container, trim($store)),
            };

            return;
        }

        if (is_array($store)) {
            $driverRaw = $store['driver'] ?? 'memory';

            if (!is_string($driverRaw) || trim($driverRaw) === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.store.driver' must be a non-empty string");
            }

            $driver = self::normalizeStoreDriver($driverRaw);

            match ($driver) {
                'memory' => self::registerMemoryStore($app, $store, $config, $container),
                'redis' => self::registerRedisStore($app, $store, $config, $container),
                'database', 'sql' => self::registerDatabaseStore($store, $config, $container),
                'service', 'container' => self::registerConfiguredServiceStore($store, $config, $container),
                default => throw new InvalidRateLimitException(sprintf("Unsupported rate limit store driver '%s'", $driver)),
            };

            return;
        }

        throw new InvalidRateLimitException(
            "Configuration 'rate_limit.store' must be a driver string, array, registered service id or " . RateLimitStoreInterface::class . ' instance',
        );
    }

    private static function normalizeStoreDriver(string $driver): string
    {
        $normalized = strtolower(trim($driver));

        return match ($normalized) {
            'in-memory', 'inmemory', 'in_memory' => 'memory',
            'db' => 'database',
            default => $normalized,
        };
    }

    /**
     * @param array<array-key, mixed> $storeConfig
     * @param array<array-key, mixed> $rootConfig
     */
    private static function registerMemoryStore(
        Application $app,
        array $storeConfig,
        array $rootConfig,
        Container $container,
    ): void {
        if ($container->isRegistered(InMemoryRateLimitStore::class)) {
            $container->alias(RateLimitStoreInterface::class, InMemoryRateLimitStore::class);

            return;
        }

        $maxKeysRaw = array_key_exists('max_keys', $storeConfig)
            ? $storeConfig['max_keys']
            : ($rootConfig['max_keys'] ?? 10_000);
        $maxKeys = self::intValue($maxKeysRaw, 'rate_limit.max_keys', 10_000);

        if ($maxKeys < 1) {
            throw new InvalidRateLimitException('Rate limit in-memory store max keys must be at least 1');
        }

        $clockRaw = array_key_exists('clock', $storeConfig)
            ? $storeConfig['clock']
            : ($rootConfig['clock'] ?? null);
        self::assertOptionalCallableShape($clockRaw, 'rate_limit.clock');

        $container->singleton(
            InMemoryRateLimitStore::class,
            static function (Application $app) use ($clockRaw, $maxKeys): InMemoryRateLimitStore {
                $clock = self::resolveOptionalCallable($app, $clockRaw, 'rate_limit.clock');

                return new InMemoryRateLimitStore($clock, $maxKeys);
            },
        );
        $container->alias(RateLimitStoreInterface::class, InMemoryRateLimitStore::class);
    }

    /**
     * @param array<array-key, mixed> $storeConfig
     * @param array<array-key, mixed> $rootConfig
     */
    private static function registerRedisStore(
        Application $app,
        array $storeConfig,
        array $rootConfig,
        Container $container,
    ): void {
        if ($container->isRegistered(RedisRateLimitStore::class)) {
            $container->alias(RateLimitStoreInterface::class, RedisRateLimitStore::class);

            return;
        }

        $nestedRaw = $storeConfig['redis'] ?? $rootConfig['redis'] ?? null;

        if ($nestedRaw !== null && !is_array($nestedRaw)) {
            throw new InvalidRateLimitException("Configuration 'rate_limit.redis' must be an array or null");
        }

        /** @var array<array-key, mixed> $nested */
        $nested = is_array($nestedRaw) ? $nestedRaw : [];

        $prefix = $storeConfig['prefix'] ?? $nested['prefix'] ?? $rootConfig['prefix'] ?? 'renesans:rate_limit:';

        if (!is_string($prefix) || $prefix === '') {
            throw new InvalidRateLimitException("Configuration 'rate_limit.store.prefix' must be a non-empty string");
        }

        $clientOption = $storeConfig['client'] ?? $nested['client'] ?? $rootConfig['client'] ?? null;
        $connection = $storeConfig['connection'] ?? $nested['connection'] ?? $rootConfig['connection'] ?? null;

        if (
            $connection !== null
            && !is_array($connection)
            && (!is_string($connection) || trim($connection) === '')
        ) {
            throw new InvalidRateLimitException("Configuration 'rate_limit.store.connection' must be a connection array, non-empty connection name or null");
        }

        if (
            $clientOption !== null
            && !$clientOption instanceof RedisClient
            && !is_string($clientOption)
            && !is_array($clientOption)
        ) {
            throw new InvalidRateLimitException("Configuration 'rate_limit.store.client' must be a service id, connection array or RedisClient instance");
        }

        $container->singleton(
            RedisRateLimitStore::class,
            static function (Application $app) use ($prefix, $clientOption, $connection): RedisRateLimitStore {
                [$client, $managed] = self::resolveRedisClient($app, $clientOption, $connection);

                if ($managed) {
                    $app->onShutdown(static function () use ($client): void {
                        $client->close();
                    });
                }

                return new RedisRateLimitStore($client, $prefix);
            },
        );
        $container->alias(RateLimitStoreInterface::class, RedisRateLimitStore::class);
    }

    /**
     * @param array<array-key, mixed> $storeConfig
     * @param array<array-key, mixed> $rootConfig
     */
    private static function registerDatabaseStore(array $storeConfig, array $rootConfig, Container $container): void
    {
        $idRaw = $storeConfig['id']
            ?? $storeConfig['service']
            ?? $storeConfig['class']
            ?? $rootConfig['store_service']
            ?? $rootConfig['store_id']
            ?? null;

        if ($idRaw === null) {
            $default = 'Renesans\\AuthStorage\\RateLimit\\DatabaseRateLimitStore';

            if ($container->isRegistered($default) || class_exists($default)) {
                $idRaw = $default;
            }
        }

        if (!is_string($idRaw) || trim($idRaw) === '') {
            throw new InvalidRateLimitException(
                "Rate limit database store requires a registered 'rate_limit.store.id' service implementing " . RateLimitStoreInterface::class,
            );
        }

        self::registerServiceStore($container, trim($idRaw));
    }

    /**
     * @param array<array-key, mixed> $storeConfig
     * @param array<array-key, mixed> $rootConfig
     */
    private static function registerConfiguredServiceStore(array $storeConfig, array $rootConfig, Container $container): void
    {
        $idRaw = $storeConfig['id']
            ?? $storeConfig['service']
            ?? $storeConfig['class']
            ?? $rootConfig['store_service']
            ?? $rootConfig['store_id']
            ?? null;

        if (!is_string($idRaw) || trim($idRaw) === '') {
            throw new InvalidRateLimitException(
                "Rate limit service store requires a registered 'rate_limit.store.id' service implementing " . RateLimitStoreInterface::class,
            );
        }

        self::registerServiceStore($container, trim($idRaw));
    }

    private static function registerServiceStore(Container $container, string $serviceId): void
    {
        if ($serviceId === RateLimitStoreInterface::class) {
            throw new InvalidRateLimitException("Configuration 'rate_limit.store' must reference a concrete rate limit store service");
        }

        if (!$container->isRegistered($serviceId) && !class_exists($serviceId)) {
            throw new InvalidRateLimitException(sprintf("Rate limit store service '%s' is not registered", $serviceId));
        }

        $container->singleton(
            RateLimitStoreInterface::class,
            static function (Application $app) use ($serviceId): RateLimitStoreInterface {
                $resolved = self::resolveService($app, $serviceId, 'rate_limit.store');

                if (!$resolved instanceof RateLimitStoreInterface) {
                    throw new InvalidRateLimitException(sprintf(
                        "Rate limit store service '%s' must implement %s",
                        $serviceId,
                        RateLimitStoreInterface::class,
                    ));
                }

                return $resolved;
            },
        );
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function registerKeyResolver(Application $app, array $config, Container $container): void
    {
        if ($container->isRegistered(RateLimitKeyResolverInterface::class)) {
            return;
        }

        $resolver = array_key_exists('key_resolver', $config) ? $config['key_resolver'] : null;

        if ($resolver instanceof RateLimitKeyResolverInterface) {
            $container->value(RateLimitKeyResolverInterface::class, $resolver);

            return;
        }

        if ($resolver === null) {
            self::registerClientIpKeyResolver($config, [], $container);

            return;
        }

        if (is_string($resolver)) {
            $trimmed = trim($resolver);

            if ($trimmed === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver' must not be empty");
            }

            $driver = strtolower($trimmed);

            if (in_array($driver, ['client_ip', 'client-ip', 'clientip'], true)) {
                self::registerClientIpKeyResolver($config, [], $container);

                return;
            }

            if (in_array($driver, ['user_or_ip', 'user-or-ip'], true)) {
                self::registerUserOrIpKeyResolver($config, [], $container);

                return;
            }

            self::registerServiceKeyResolver($container, $trimmed);

            return;
        }

        if ($resolver instanceof Closure || is_callable($resolver)) {
            self::registerCallableKeyResolver($resolver, $container);

            return;
        }

        if (is_array($resolver)) {
            $driverRaw = $resolver['driver'] ?? null;

            if (!is_string($driverRaw) || trim($driverRaw) === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.driver' must be a non-empty string");
            }

            $driver = strtolower(trim($driverRaw));

            match ($driver) {
                'client_ip', 'client-ip', 'clientip' => self::registerClientIpKeyResolver($config, $resolver, $container),
                'user_or_ip', 'user-or-ip' => self::registerUserOrIpKeyResolver($config, $resolver, $container),
                'callable' => self::registerConfiguredCallableKeyResolver($resolver, $container),
                'service', 'container' => self::registerConfiguredServiceKeyResolver($resolver, $container),
                default => throw new InvalidRateLimitException(sprintf("Unsupported rate limit key resolver driver '%s'", $driver)),
            };

            return;
        }

        throw new InvalidRateLimitException(
            "Configuration 'rate_limit.key_resolver' must be a driver string, configuration array, registered service id, callable or " . RateLimitKeyResolverInterface::class . ' instance',
        );
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     * @param array<array-key, mixed> $resolverConfig
     */
    private static function registerClientIpKeyResolver(array $rootConfig, array $resolverConfig, Container $container): void
    {
        $trustedProxies = self::trustedProxiesConfig($rootConfig, $resolverConfig);

        if ($container->isRegistered(ClientIpKeyResolver::class)) {
            $container->alias(RateLimitKeyResolverInterface::class, ClientIpKeyResolver::class);

            return;
        }

        $container->singleton(
            ClientIpKeyResolver::class,
            static function () use ($trustedProxies): ClientIpKeyResolver {
                try {
                    return new ClientIpKeyResolver($trustedProxies);
                } catch (InvalidRateLimitException $error) {
                    throw $error;
                } catch (Throwable $error) {
                    throw new InvalidRateLimitException('Invalid rate limit trusted proxy configuration: ' . $error->getMessage(), 0, $error);
                }
            },
        );
        $container->alias(RateLimitKeyResolverInterface::class, ClientIpKeyResolver::class);
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     * @param array<array-key, mixed> $resolverConfig
     */
    private static function registerUserOrIpKeyResolver(array $rootConfig, array $resolverConfig, Container $container): void
    {
        $userIdResolverRaw = $resolverConfig['user_id_resolver'] ?? null;
        $fallbackRaw = $resolverConfig['fallback'] ?? null;

        self::assertOptionalCallableShape($userIdResolverRaw, 'rate_limit.key_resolver.user_id_resolver');

        if ($container->isRegistered(UserOrIpKeyResolver::class)) {
            $container->alias(RateLimitKeyResolverInterface::class, UserOrIpKeyResolver::class);

            return;
        }

        $container->singleton(
            UserOrIpKeyResolver::class,
            static function (Application $app) use ($rootConfig, $userIdResolverRaw, $fallbackRaw): UserOrIpKeyResolver {
                return self::buildUserOrIpResolver($app, $rootConfig, $userIdResolverRaw, $fallbackRaw);
            },
        );
        $container->alias(RateLimitKeyResolverInterface::class, UserOrIpKeyResolver::class);
    }

    /**
     * @param array<array-key, mixed> $resolverConfig
     */
    private static function registerConfiguredCallableKeyResolver(array $resolverConfig, Container $container): void
    {
        if (!array_key_exists('resolver', $resolverConfig) || $resolverConfig['resolver'] === null) {
            throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.resolver' is required for the callable driver");
        }

        $callableRaw = $resolverConfig['resolver'];
        self::assertOptionalCallableShape($callableRaw, 'rate_limit.key_resolver.resolver');

        if ($container->isRegistered(CallableKeyResolver::class)) {
            $container->alias(RateLimitKeyResolverInterface::class, CallableKeyResolver::class);

            return;
        }

        $container->singleton(
            CallableKeyResolver::class,
            static function (Application $app) use ($callableRaw): CallableKeyResolver {
                return new CallableKeyResolver(self::resolveCallable($app, $callableRaw, 'rate_limit.key_resolver.resolver'));
            },
        );
        $container->alias(RateLimitKeyResolverInterface::class, CallableKeyResolver::class);
    }

    /**
     * @param array<array-key, mixed> $resolverConfig
     */
    private static function registerConfiguredServiceKeyResolver(array $resolverConfig, Container $container): void
    {
        $idRaw = $resolverConfig['id'] ?? $resolverConfig['service'] ?? $resolverConfig['class'] ?? null;

        if (!is_string($idRaw) || trim($idRaw) === '') {
            throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.id' is required for the service driver");
        }

        self::registerServiceKeyResolver($container, trim($idRaw));
    }

    private static function registerCallableKeyResolver(callable $callable, Container $container): void
    {
        $closure = Closure::fromCallable($callable);

        if ($container->isRegistered(CallableKeyResolver::class)) {
            $container->alias(RateLimitKeyResolverInterface::class, CallableKeyResolver::class);

            return;
        }

        $container->singleton(
            CallableKeyResolver::class,
            static fn (): CallableKeyResolver => new CallableKeyResolver($closure),
        );
        $container->alias(RateLimitKeyResolverInterface::class, CallableKeyResolver::class);
    }

    private static function registerServiceKeyResolver(Container $container, string $serviceId): void
    {
        if ($serviceId === RateLimitKeyResolverInterface::class) {
            throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver' must reference a concrete resolver service");
        }

        if (!$container->isRegistered($serviceId) && !class_exists($serviceId)) {
            throw new InvalidRateLimitException(sprintf("Rate limit key resolver service '%s' is not registered", $serviceId));
        }

        $container->singleton(
            RateLimitKeyResolverInterface::class,
            static function (Application $app) use ($serviceId): RateLimitKeyResolverInterface {
                $resolved = self::resolveService($app, $serviceId, 'rate_limit.key_resolver');

                if (!$resolved instanceof RateLimitKeyResolverInterface) {
                    throw new InvalidRateLimitException(sprintf(
                        "Rate limit key resolver service '%s' must implement %s",
                        $serviceId,
                        RateLimitKeyResolverInterface::class,
                    ));
                }

                return $resolved;
            },
        );
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     * @param array<array-key, mixed> $resolverConfig
     * @return array<array-key, mixed>
     */
    private static function trustedProxiesConfig(array $rootConfig, array $resolverConfig): array
    {
        $proxies = array_key_exists('trusted_proxies', $resolverConfig)
            ? $resolverConfig['trusted_proxies']
            : ($rootConfig['trusted_proxies'] ?? []);

        if ($proxies === null) {
            return [];
        }

        if (!is_array($proxies)) {
            throw new InvalidRateLimitException("Configuration 'rate_limit.trusted_proxies' must be an array of IP addresses or CIDR ranges");
        }

        return $proxies;
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     */
    private static function buildUserOrIpResolver(
        Application $app,
        array $rootConfig,
        mixed $userIdResolverRaw,
        mixed $fallbackRaw,
    ): UserOrIpKeyResolver {
        $userIdResolver = $userIdResolverRaw !== null
            ? self::resolveCallable($app, $userIdResolverRaw, 'rate_limit.key_resolver.user_id_resolver')
            : null;

        if ($fallbackRaw === null) {
            $fallback = new ClientIpKeyResolver(self::trustedProxiesConfig($rootConfig, []));
        } else {
            $fallback = self::buildKeyResolver($app, $fallbackRaw, $rootConfig);
        }

        return new UserOrIpKeyResolver($userIdResolver, $fallback);
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     */
    private static function buildKeyResolver(Application $app, mixed $raw, array $rootConfig): RateLimitKeyResolverInterface
    {
        if ($raw instanceof RateLimitKeyResolverInterface) {
            return $raw;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);

            if ($trimmed === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver' must not be empty");
            }

            $driver = strtolower($trimmed);

            if (in_array($driver, ['client_ip', 'client-ip', 'clientip'], true)) {
                return new ClientIpKeyResolver(self::trustedProxiesConfig($rootConfig, []));
            }

            if (in_array($driver, ['user_or_ip', 'user-or-ip'], true)) {
                return self::buildUserOrIpResolver($app, $rootConfig, null, null);
            }

            $resolved = self::resolveService($app, $trimmed, 'rate_limit.key_resolver');

            if (!$resolved instanceof RateLimitKeyResolverInterface) {
                throw new InvalidRateLimitException(sprintf(
                    "Rate limit key resolver service '%s' must implement %s",
                    $trimmed,
                    RateLimitKeyResolverInterface::class,
                ));
            }

            return $resolved;
        }

        if ($raw instanceof Closure || is_callable($raw)) {
            return new CallableKeyResolver(self::resolveCallable($app, $raw, 'rate_limit.key_resolver'));
        }

        if (is_array($raw)) {
            if (is_callable($raw)) {
                return new CallableKeyResolver(self::resolveCallable($app, $raw, 'rate_limit.key_resolver'));
            }

            $driverRaw = $raw['driver'] ?? null;

            if (!is_string($driverRaw) || trim($driverRaw) === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.driver' must be a non-empty string");
            }

            $driver = strtolower(trim($driverRaw));

            return match ($driver) {
                'client_ip', 'client-ip', 'clientip' => new ClientIpKeyResolver(self::trustedProxiesConfig($rootConfig, $raw)),
                'user_or_ip', 'user-or-ip' => self::buildUserOrIpResolver(
                    $app,
                    $rootConfig,
                    $raw['user_id_resolver'] ?? null,
                    $raw['fallback'] ?? null,
                ),
                'callable' => new CallableKeyResolver(self::resolveCallable(
                    $app,
                    $raw['resolver'] ?? throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.resolver' is required for the callable driver"),
                    'rate_limit.key_resolver.resolver',
                )),
                'service', 'container' => self::resolveKeyResolverService(
                    $app,
                    $raw['id'] ?? $raw['service'] ?? $raw['class'] ?? null,
                ),
                default => throw new InvalidRateLimitException(sprintf("Unsupported rate limit key resolver driver '%s'", $driver)),
            };
        }

        throw new InvalidRateLimitException(
            "Configuration 'rate_limit.key_resolver' must be a driver string, configuration array, callable or " . RateLimitKeyResolverInterface::class . ' instance',
        );
    }

    private static function resolveKeyResolverService(Application $app, mixed $idRaw): RateLimitKeyResolverInterface
    {
        if (!is_string($idRaw) || trim($idRaw) === '') {
            throw new InvalidRateLimitException("Configuration 'rate_limit.key_resolver.id' is required for the service driver");
        }

        $resolved = self::resolveService($app, trim($idRaw), 'rate_limit.key_resolver');

        if (!$resolved instanceof RateLimitKeyResolverInterface) {
            throw new InvalidRateLimitException(sprintf(
                "Rate limit key resolver service '%s' must implement %s",
                $idRaw,
                RateLimitKeyResolverInterface::class,
            ));
        }

        return $resolved;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function registerMiddlewareOptions(Application $app, array $config, Container $container): void
    {
        if ($container->isRegistered(RateLimitMiddlewareOptions::class)) {
            return;
        }

        $options = $config['options'] ?? null;

        if ($options !== null) {
            if (!$options instanceof RateLimitMiddlewareOptions) {
                throw new InvalidRateLimitException("Configuration 'rate_limit.options' must be a " . RateLimitMiddlewareOptions::class . ' instance');
            }

            $container->value(RateLimitMiddlewareOptions::class, $options);

            return;
        }

        $container->singleton(
            RateLimitMiddlewareOptions::class,
            static function (Application $app) use ($config): RateLimitMiddlewareOptions {
                $includeLegacyHeaders = self::boolOption($config, 'include_legacy_headers', false);
                $skipOptions = self::boolOption($config, 'skip_options', false);
                $keyPrefix = self::stringOption($config, 'key_prefix', 'rate_limit:');
                $onExceeded = self::resolveOptionalCallable($app, $config['on_exceeded'] ?? null, 'rate_limit.on_exceeded');

                return new RateLimitMiddlewareOptions(
                    includeLegacyHeaders: $includeLegacyHeaders,
                    skipOptions: $skipOptions,
                    keyPrefix: $keyPrefix,
                    onExceeded: $onExceeded,
                );
            },
        );
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function registerLimiter(Application $app, array $config, Container $container): void
    {
        if ($container->isRegistered(RateLimiter::class)) {
            return;
        }

        $limiter = $config['limiter'] ?? null;

        if ($limiter !== null) {
            if (!$limiter instanceof RateLimiter) {
                throw new InvalidRateLimitException("Configuration 'rate_limit.limiter' must be a " . RateLimiter::class . ' instance');
            }

            $container->value(RateLimiter::class, $limiter);

            return;
        }

        self::assertOptionalCallableShape($config['clock'] ?? null, 'rate_limit.clock');

        $container->singleton(RateLimiter::class, static function (Application $app) use ($config): RateLimiter {
            $store = $app->getContainer()->get(RateLimitStoreInterface::class);

            if (!$store instanceof RateLimitStoreInterface) {
                throw new InvalidRateLimitException('Container service ' . RateLimitStoreInterface::class . ' is invalid');
            }

            $clock = self::resolveOptionalCallable($app, $config['clock'] ?? null, 'rate_limit.clock');

            return new RateLimiter($store, $clock);
        });
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function registerMiddleware(Application $app, array $config, Container $container): void
    {
        if ($container->isRegistered(RateLimitMiddleware::class)) {
            return;
        }

        $middleware = $config['middleware'] ?? null;

        if ($middleware !== null) {
            if (!$middleware instanceof RateLimitMiddleware) {
                throw new InvalidRateLimitException("Configuration 'rate_limit.middleware' must be a " . RateLimitMiddleware::class . ' instance');
            }

            $container->value(RateLimitMiddleware::class, $middleware);

            return;
        }

        $container->singleton(
            RateLimitMiddleware::class,
            static function (Application $app) use ($config): RateLimitMiddleware {
                $container = $app->getContainer();
                $limiter = $container->get(RateLimiter::class);

                if (!$limiter instanceof RateLimiter) {
                    throw new InvalidRateLimitException('Container service ' . RateLimiter::class . ' is invalid');
                }

                $keyResolver = $container->get(RateLimitKeyResolverInterface::class);

                if (!$keyResolver instanceof RateLimitKeyResolverInterface) {
                    throw new InvalidRateLimitException('Container service ' . RateLimitKeyResolverInterface::class . ' is invalid');
                }

                $options = $container->get(RateLimitMiddlewareOptions::class);

                if (!$options instanceof RateLimitMiddlewareOptions) {
                    throw new InvalidRateLimitException('Container service ' . RateLimitMiddlewareOptions::class . ' is invalid');
                }

                $rules = self::buildRuleSpec($app, $config);
                $onExceeded = array_key_exists('on_exceeded', $config) && $config['on_exceeded'] !== null
                    ? self::resolveCallable($app, $config['on_exceeded'], 'rate_limit.on_exceeded')
                    : null;

                return new RateLimitMiddleware($limiter, $rules, $keyResolver, $onExceeded, $options);
            },
        );
    }

    /**
     * @param array<array-key, mixed> $config
     * @return RateLimitRule|list<RateLimitRule>|Closure
     */
    private static function buildRuleSpec(Application $app, array $config): RateLimitRule|array|Closure
    {
        if (array_key_exists('rule_resolver', $config) && $config['rule_resolver'] !== null) {
            return self::resolveCallable($app, $config['rule_resolver'], 'rate_limit.rule_resolver');
        }

        if (array_key_exists('rule', $config) && $config['rule'] !== null) {
            return self::buildRuleValue($app, $config['rule'], $config, 'rate_limit.rule');
        }

        if (array_key_exists('rules', $config) && $config['rules'] !== null) {
            return self::buildRuleValue($app, $config['rules'], $config, 'rate_limit.rules');
        }

        return [];
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     * @return RateLimitRule|list<RateLimitRule>|Closure
     */
    private static function buildRuleValue(Application $app, mixed $value, array $rootConfig, string $label): RateLimitRule|array|Closure
    {
        if ($value instanceof RateLimitRule) {
            return $value;
        }

        if ($value instanceof Closure) {
            return $value;
        }

        if (is_array($value)) {
            if (is_callable($value)) {
                return Closure::fromCallable($value);
            }

            return self::compileRulesArray($app, $value, $label);
        }

        if (is_callable($value)) {
            return Closure::fromCallable($value);
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '') {
                throw new InvalidRateLimitException(sprintf("Configuration '%s' must not be empty", $label));
            }

            $container = $app->getContainer();

            if ($container->isRegistered($trimmed) || class_exists($trimmed)) {
                $resolved = self::resolveService($app, $trimmed, $label);

                if ($resolved instanceof RateLimitRule) {
                    return $resolved;
                }

                if (is_array($resolved)) {
                    if (is_callable($resolved)) {
                        return Closure::fromCallable($resolved);
                    }

                    return self::compileRulesArray($app, $resolved, $label);
                }

                if (is_callable($resolved)) {
                    return Closure::fromCallable($resolved);
                }

                throw new InvalidRateLimitException(sprintf(
                    "Rate limit rule service '%s' must return RateLimitRule, rule array or callable",
                    $trimmed,
                ));
            }

            throw new InvalidRateLimitException(sprintf("Configuration '%s' references unknown rule service '%s'", $label, $trimmed));
        }

        throw new InvalidRateLimitException(sprintf("Configuration '%s' must be a RateLimitRule, rule array, callable or service id", $label));
    }

    /**
     * @param array<array-key, mixed> $rulesConfig
     * @return list<RateLimitRule>|Closure
     */
    private static function compileRulesArray(Application $app, array $rulesConfig, string $label): array|Closure
    {
        if ($rulesConfig === []) {
            return [];
        }

        if (!array_is_list($rulesConfig)) {
            if (self::isSingleRuleDefinition($rulesConfig)) {
                $entries = [$rulesConfig];
            } else {
                $entries = [];

                foreach ($rulesConfig as $pattern => $entry) {
                    if (!is_string($pattern) || preg_match('/^([A-Za-z*]+)\s+(\*|\/\S*)$/', trim($pattern), $matches) !== 1) {
                        throw new InvalidRateLimitException(sprintf(
                            "Configuration '%s' rule keys must be rule fields or 'METHOD /path' patterns",
                            $label,
                        ));
                    }

                    if ($entry instanceof RateLimitRule) {
                        $entries[] = [
                            'method' => $matches[1],
                            'path' => $matches[2],
                            '__rule' => $entry,
                        ];
                        continue;
                    }

                    if (!is_array($entry)) {
                        throw new InvalidRateLimitException(sprintf("Configuration '%s.%s' must be a rule array or RateLimitRule", $label, $pattern));
                    }

                    $entry['method'] = $matches[1];
                    $entry['path'] = $matches[2];
                    $entries[] = $entry;
                }
            }
        } else {
            $entries = $rulesConfig;
        }

        $staticRules = [];

        /** @var array<string, array{method: string, path: string, rules: list<RateLimitRule>}> $routes */
        $routes = [];

        foreach ($entries as $index => $entry) {
            if ($entry instanceof RateLimitRule) {
                $staticRules[] = $entry;
                continue;
            }

            if (is_string($entry)) {
                $serviceId = trim($entry);

                if ($serviceId === '') {
                    throw new InvalidRateLimitException(sprintf("Configuration '%s.%s' must not be empty", $label, (string) $index));
                }

                $resolved = self::resolveService($app, $serviceId, $label . '.' . (string) $index);

                if ($resolved instanceof RateLimitRule) {
                    $staticRules[] = $resolved;
                    continue;
                }

                throw new InvalidRateLimitException(sprintf(
                    "Rate limit rule service '%s' must return a %s instance",
                    $serviceId,
                    RateLimitRule::class,
                ));
            }

            if (!is_array($entry)) {
                throw new InvalidRateLimitException(sprintf("Configuration '%s.%s' must be a rule array or RateLimitRule", $label, (string) $index));
            }

            $embeddedRule = $entry['__rule'] ?? null;
            $hasRoute = array_key_exists('method', $entry)
                || array_key_exists('path', $entry)
                || $embeddedRule instanceof RateLimitRule;

            if ($hasRoute) {
                $method = self::routeMethod($entry, $label, (string) $index);
                $path = self::routePath($entry, $label, (string) $index);
                $defaultKey = self::defaultRouteKey($method, $path, (string) $index);
                $rule = $embeddedRule instanceof RateLimitRule
                    ? $embeddedRule
                    : self::buildRule($entry, $defaultKey, $label . '.' . (string) $index);
                $routeKey = $method . ' ' . $path;

                if (!isset($routes[$routeKey])) {
                    $routes[$routeKey] = ['method' => $method, 'path' => $path, 'rules' => []];
                }

                $routes[$routeKey]['rules'][] = $rule;
                continue;
            }

            $staticRules[] = self::buildRule($entry, null, $label . '.' . (string) $index);
        }

        if ($routes === []) {
            return $staticRules;
        }

        $routeList = array_values($routes);

        return static function (ServerRequestInterface $request) use ($staticRules, $routeList): array {
            $method = strtoupper(trim($request->getMethod()));
            $path = $request->getUri()->getPath();

            if ($path === '') {
                $path = '/';
            }

            $rules = $staticRules;

            foreach ($routeList as $route) {
                if ($route['method'] !== '*' && $route['method'] !== $method) {
                    continue;
                }

                if ($route['path'] !== '*' && $route['path'] !== $path) {
                    continue;
                }

                foreach ($route['rules'] as $rule) {
                    $rules[] = $rule;
                }
            }

            return $rules;
        };
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function isSingleRuleDefinition(array $config): bool
    {
        foreach (['key', 'max_attempts', 'decay_seconds', 'algorithm', 'cost', 'method', 'path'] as $key) {
            if (array_key_exists($key, $config)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function routeMethod(array $entry, string $label, string $index): string
    {
        if (!array_key_exists('method', $entry) || $entry['method'] === null) {
            return '*';
        }

        $value = $entry['method'];

        if (!is_string($value) || preg_match('/^[A-Za-z*]+$/', trim($value)) !== 1) {
            throw new InvalidRateLimitException(sprintf("Configuration '%s.%s.method' must be an HTTP method or '*'", $label, $index));
        }

        $normalized = strtoupper(trim($value));

        return $normalized === 'ANY' ? '*' : $normalized;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function routePath(array $entry, string $label, string $index): string
    {
        $value = $entry['path'] ?? null;

        if (!is_string($value) || $value === '') {
            throw new InvalidRateLimitException(sprintf("Configuration '%s.%s.path' must be a non-empty path or '*'", $label, $index));
        }

        if ($value !== '*' && !str_starts_with($value, '/')) {
            throw new InvalidRateLimitException(sprintf("Configuration '%s.%s.path' must start with '/' or be '*'", $label, $index));
        }

        return $value;
    }

    private static function defaultRouteKey(string $method, string $path, string $index): string
    {
        $methodPart = $method === '*' ? 'any' : strtolower($method);
        $pathPart = trim($path, '/');
        $key = strtolower($methodPart . ($pathPart === '' ? '' : '-' . $pathPart));

        return $key !== '' && $key !== '-' ? $key : 'rule-' . $index;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function buildRule(array $entry, ?string $defaultKey, string $label): RateLimitRule
    {
        $keyRaw = array_key_exists('key', $entry) ? $entry['key'] : $defaultKey;

        if (!is_string($keyRaw) || trim($keyRaw) === '') {
            throw new InvalidRateLimitException(sprintf("Configuration '%s.key' must be a non-empty string", $label));
        }

        $maxAttempts = self::intOption($entry, 'max_attempts', 5, $label);
        $decaySeconds = self::intOption($entry, 'decay_seconds', 60, $label);
        $cost = self::intOption($entry, 'cost', 1, $label);
        $algorithm = self::algorithmOption($entry['algorithm'] ?? RateLimitAlgorithm::FixedWindow, $label);

        return new RateLimitRule(
            key: trim($keyRaw),
            maxAttempts: $maxAttempts,
            decaySeconds: $decaySeconds,
            algorithm: $algorithm,
            cost: $cost,
        );
    }

    private static function algorithmOption(mixed $value, string $label): RateLimitAlgorithm
    {
        if ($value instanceof RateLimitAlgorithm) {
            return $value;
        }

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidRateLimitException(sprintf("Configuration '%s.algorithm' must be fixed_window, sliding_window or token_bucket", $label));
        }

        $normalized = strtolower(trim($value));
        $normalized = str_replace(['-', ' '], '_', $normalized);

        return match ($normalized) {
            'fixed_window', 'fixed', 'fixedwindow' => RateLimitAlgorithm::FixedWindow,
            'sliding_window', 'sliding', 'slidingwindow' => RateLimitAlgorithm::SlidingWindow,
            'token_bucket', 'token', 'bucket', 'tokenbucket' => RateLimitAlgorithm::TokenBucket,
            default => throw new InvalidRateLimitException(sprintf(
                "Configuration '%s.algorithm' has unsupported value '%s'",
                $label,
                $value,
            )),
        };
    }

    /**
     * @return array{0: RedisClient, 1: bool}
     */
    private static function resolveRedisClient(Application $app, mixed $clientOption, mixed $connection): array
    {
        if ($clientOption instanceof RedisClient) {
            return [$clientOption, false];
        }

        $container = $app->getContainer();

        if (is_string($clientOption)) {
            $serviceId = trim($clientOption);

            if ($serviceId === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.store.client' must not be empty");
            }

            if (!$container->isRegistered($serviceId)) {
                throw new InvalidRateLimitException(sprintf("Rate limit Redis client service '%s' is not registered", $serviceId));
            }

            $client = $container->get($serviceId);

            if (!$client instanceof RedisClient) {
                throw new InvalidRateLimitException(sprintf("Rate limit Redis client service '%s' must be a RedisClient", $serviceId));
            }

            return [$client, false];
        }

        if (is_array($clientOption)) {
            /** @var array<string, mixed> $clientConfig */
            $clientConfig = $clientOption;

            return [self::createRedisClient($app, $clientConfig), true];
        }

        if (is_array($connection)) {
            /** @var array<string, mixed> $connection */
            return [self::createRedisClient($app, $connection), true];
        }

        if ($connection !== null) {
            if (!is_string($connection) || trim($connection) === '') {
                throw new InvalidRateLimitException("Configuration 'rate_limit.store.connection' must be a connection array, non-empty connection name or null");
            }

            $connectionName = trim($connection);
            $connectionConfig = self::resolveRedisConnectionConfig($app, $connectionName);

            return [self::createRedisClient($app, $connectionConfig), true];
        }

        if ($container->isRegistered(RedisClient::class)) {
            $client = $container->get(RedisClient::class);

            if (!$client instanceof RedisClient) {
                throw new InvalidRateLimitException('Container service ' . RedisClient::class . ' must be a RedisClient');
            }

            return [$client, false];
        }

        $rootConfig = $app->getConfig()->get('redis');

        if (
            is_array($rootConfig)
            && (
                array_key_exists('host', $rootConfig)
                || array_key_exists('port', $rootConfig)
                || array_key_exists('password', $rootConfig)
                || array_key_exists('database', $rootConfig)
            )
        ) {
            /** @var array<string, mixed> $rootConfig */
            return [self::createRedisClient($app, $rootConfig), true];
        }

        throw new InvalidRateLimitException(
            "Rate limit Redis store requires a registered RedisClient service, 'rate_limit.store.client' or 'rate_limit.store.connection' configuration",
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function resolveRedisConnectionConfig(Application $app, string $connection): array
    {
        $repository = $app->getConfig();

        foreach (['redis.connections.' . $connection, 'redis.' . $connection] as $key) {
            $value = $repository->get($key);

            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                return $value;
            }
        }

        throw new InvalidRateLimitException(sprintf("Redis connection '%s' is not configured", $connection));
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function createRedisClient(Application $app, array $config): RedisClient
    {
        try {
            $options = RedisOptions::fromArray($config);
            $poolOptions = null;

            if (array_key_exists('pool', $config)) {
                if (!is_array($config['pool'])) {
                    throw new InvalidRateLimitException('Redis pool configuration must be an array');
                }

                /** @var array<string, mixed> $poolConfig */
                $poolConfig = $config['pool'];
                $poolOptions = self::createRedisPoolOptions($poolConfig);
            }

            return new RedisClient($options, $poolOptions, $app->getLoop());
        } catch (InvalidRateLimitException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new InvalidRateLimitException('Invalid Redis configuration: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function createRedisPoolOptions(array $config): RedisPoolOptions
    {
        return new RedisPoolOptions(
            maxConnections: self::intPoolOption($config, 'max_connections', 10),
            minConnections: self::intPoolOption($config, 'min_connections', 0),
            maxIdle: self::intPoolOption($config, 'max_idle', 10),
            idleTimeout: self::floatPoolOption($config, 'idle_timeout', 60.0),
            acquireTimeout: self::floatPoolOption($config, 'acquire_timeout', 5.0),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intPoolOption(array $config, string $key, int $default): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new InvalidRateLimitException(sprintf('Redis pool option "%s" must be an integer', $key));
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatPoolOption(array $config, string $key, float $default): float
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            throw new InvalidRateLimitException(sprintf('Redis pool option "%s" must be numeric', $key));
        }

        return (float) $value;
    }

    private static function resolveService(Application $app, string $id, string $label): mixed
    {
        if ($id === '' || trim($id) === '') {
            throw new InvalidRateLimitException(sprintf("Configuration '%s' service id must not be empty", $label));
        }

        $container = $app->getContainer();

        if (!$container->isRegistered($id) && !class_exists($id)) {
            throw new InvalidRateLimitException(sprintf("Configuration '%s' references unknown service '%s'", $label, $id));
        }

        try {
            return $container->get($id);
        } catch (Throwable $error) {
            throw new InvalidRateLimitException(sprintf("Unable to resolve '%s' service '%s': %s", $label, $id, $error->getMessage()), 0, $error);
        }
    }

    private static function resolveCallable(Application $app, mixed $value, string $label): Closure
    {
        if ($value instanceof Closure) {
            return $value;
        }

        if (is_callable($value)) {
            return Closure::fromCallable($value);
        }

        if (is_string($value) && trim($value) !== '') {
            $serviceId = trim($value);
            $container = $app->getContainer();

            if ($container->isRegistered($serviceId) || class_exists($serviceId)) {
                $resolved = self::resolveService($app, $serviceId, $label);

                if (is_callable($resolved)) {
                    return Closure::fromCallable($resolved);
                }

                throw new InvalidRateLimitException(sprintf("Configuration '%s' service '%s' must be callable", $label, $serviceId));
            }
        }

        throw new InvalidRateLimitException(sprintf("Configuration '%s' must be callable or a registered callable service id", $label));
    }

    private static function resolveOptionalCallable(Application $app, mixed $value, string $label): ?Closure
    {
        if ($value === null) {
            return null;
        }

        return self::resolveCallable($app, $value, $label);
    }

    private static function assertOptionalCallableShape(mixed $value, string $label): void
    {
        if ($value === null || $value instanceof Closure || is_callable($value)) {
            return;
        }

        if (is_string($value) && trim($value) !== '') {
            return;
        }

        throw new InvalidRateLimitException(sprintf("Configuration '%s' must be callable or a service id string", $label));
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default, string $label): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        return self::intValue($config[$key], $label . '.' . $key, $default);
    }

    private static function intValue(mixed $value, string $label, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidRateLimitException(sprintf("Configuration '%s' must be an integer", $label));
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function boolOption(array $config, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        if (!is_bool($config[$key])) {
            throw new InvalidRateLimitException(sprintf("Configuration 'rate_limit.%s' must be a boolean", $key));
        }

        return $config[$key];
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function stringOption(array $config, string $key, string $default): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        if (!is_string($config[$key])) {
            throw new InvalidRateLimitException(sprintf("Configuration 'rate_limit.%s' must be a string", $key));
        }

        return $config[$key];
    }
}
