<?php

declare(strict_types=1);

namespace Renesans\Bindings\RateLimit\Internal;

use Renesans\Application\Application;
use Renesans\DI\Container;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitStoreInterface;
use Renesans\RateLimit\RedisRateLimitStore;
use Renesans\Redis\RedisClient;

/**
 * @internal
 */
final class StoreRegistrar
{
    /**
     * @param array<array-key, mixed> $config
     */
    public static function register(Application $app, array $config, Container $container): void
    {
        if ($container->isRegistered(RateLimitStoreInterface::class)) {
            return;
        }

        $hasStore = array_key_exists('store', $config);

        if (!$hasStore) {
            self::assertImplicitMemoryAllowed($app, $config);
        }

        $store = $hasStore ? $config['store'] : 'memory';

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
            $hasDriver = array_key_exists('driver', $store) && $store['driver'] !== null;

            if (!$hasDriver) {
                self::assertImplicitMemoryAllowed($app, $config);
            }

            $driverRaw = $hasDriver ? $store['driver'] : 'memory';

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

    /**
     * @param array<array-key, mixed> $config
     */
    private static function assertImplicitMemoryAllowed(Application $app, array $config): void
    {
        if (array_key_exists('allow_implicit_memory', $config)) {
            $optIn = $config['allow_implicit_memory'];

            if (!is_bool($optIn)) {
                throw new InvalidRateLimitException("Configuration 'rate_limit.allow_implicit_memory' must be a boolean");
            }

            if ($optIn) {
                return;
            }
        } elseif (!$app->isProduction()) {
            return;
        }

        throw new InvalidRateLimitException(
            "Default rate limit store 'memory' is disabled in production because counters are process-local and do not limit brute force across workers; configure 'rate_limit.store' with a shared store (redis/database/service) or set 'rate_limit.allow_implicit_memory' => true to explicitly opt in",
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
        $maxKeys = ConfigReader::intValue($maxKeysRaw, 'rate_limit.max_keys', 10_000);

        if ($maxKeys < 1) {
            throw new InvalidRateLimitException('Rate limit in-memory store max keys must be at least 1');
        }

        $clockRaw = array_key_exists('clock', $storeConfig)
            ? $storeConfig['clock']
            : ($rootConfig['clock'] ?? null);
        ConfigReader::assertOptionalCallableShape($clockRaw, 'rate_limit.clock');

        $container->singleton(
            InMemoryRateLimitStore::class,
            static function (Application $app) use ($clockRaw, $maxKeys): InMemoryRateLimitStore {
                $clock = ConfigReader::resolveOptionalCallable($app, $clockRaw, 'rate_limit.clock');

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
                [$client, $managed] = RedisClientFactory::resolveRedisClient($app, $clientOption, $connection);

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
                $resolved = ConfigReader::resolveService($app, $serviceId, 'rate_limit.store');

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
}
