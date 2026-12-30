<?php

declare(strict_types=1);

namespace Renesans\Bindings\Cache;

use Renesans\Cache\CacheItemPool;
use Renesans\Cache\SimpleCache;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Cache\Exception\CacheException;
use Renesans\Cache\Store\FileStore;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\Store\RedisStore;
use Renesans\Cache\Store\StoreInterface;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;

final class CacheServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $config = $app->getConfig();
        $container = $app->getContainer();

        $defaultName = $config->get('cache.default', 'default');

        if (!is_string($defaultName) || trim($defaultName) === '') {
            throw new CacheException("Configuration 'cache.default' must be a non-empty string");
        }

        $prefix = $config->get('cache.prefix', 'renesans:cache:');

        if (!is_string($prefix) || trim($prefix) === '') {
            throw new CacheException("Configuration 'cache.prefix' must be a non-empty string");
        }

        $storesConfig = $config->get('cache.stores', []);

        if ($storesConfig === null) {
            $storesConfig = [];
        }

        if (!is_array($storesConfig)) {
            throw new CacheException("Configuration 'cache.stores' must be an array");
        }

        $stores = [];
        $defaultStore = null;

        foreach ($storesConfig as $name => $storeConfig) {
            if (!is_string($name) || $name === '') {
                throw new CacheException('Cache store name must be a non-empty string');
            }

            if (!is_array($storeConfig)) {
                throw new CacheException(sprintf("Configuration 'cache.stores.%s' must be an array", $name));
            }

            $store = self::buildStore($app, $storeConfig, $prefix, $name);
            $container->value('cache.store.' . $name, $store);
            $stores[$name] = $store;

            if ($name === $defaultName) {
                $defaultStore = $store;
            }
        }

        if ($defaultStore === null) {
            throw new CacheException(sprintf("Cache default store '%s' is not configured", $defaultName));
        }

        $pool = new CacheItemPool($defaultStore);
        $cache = new SimpleCache($defaultStore);

        $container->value(StoreInterface::class, $defaultStore);
        $container->value(CacheItemPoolInterface::class, $pool);
        $container->value(CacheInterface::class, $cache);
        $container->value(CacheItemPool::class, $pool);
        $container->value(SimpleCache::class, $cache);
    }

    public function boot(Application $app): void
    {
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function buildStore(Application $app, array $config, string $prefix, string $name): StoreInterface
    {
        $driver = $config['driver'] ?? null;

        if (!is_string($driver) || trim($driver) === '') {
            throw new CacheException(sprintf("Cache store '%s' driver is required", $name));
        }

        return match ($driver) {
            'memory' => new MemoryStore(),
            'file' => self::buildFileStore($config, $prefix, $name),
            'redis' => self::buildRedisStore($app, $config, $prefix, $name),
            default => throw new CacheException(sprintf("Cache store '%s' has unknown driver '%s'", $name, $driver)),
        };
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function buildFileStore(array $config, string $prefix, string $name): FileStore
    {
        $path = $config['path'] ?? null;

        if (!is_string($path) || trim($path) === '') {
            throw new CacheException(sprintf("Cache store '%s' requires a non-empty file path", $name));
        }

        $namespace = $prefix;

        if (array_key_exists('namespace', $config)) {
            if (!is_string($config['namespace'])) {
                throw new CacheException(sprintf("Cache store '%s' namespace must be a string", $name));
            }

            $namespace = $config['namespace'];
        }

        $allowedClasses = self::allowedClasses($config, $name);

        return new FileStore($path, $namespace, allowedClasses: $allowedClasses);
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private static function allowedClasses(array $config, string $name): array
    {
        if (!array_key_exists('allowed_classes', $config)) {
            return [];
        }

        $allowedClasses = $config['allowed_classes'];

        if (!is_array($allowedClasses)) {
            throw new CacheException(sprintf("Cache store '%s' allowed_classes must be an array", $name));
        }

        return $allowedClasses;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function buildRedisStore(Application $app, array $config, string $prefix, string $name): RedisStore
    {
        $storePrefix = $prefix;
        $allowedClasses = self::allowedClasses($config, $name);

        if (array_key_exists('prefix', $config)) {
            if (!is_string($config['prefix']) || trim($config['prefix']) === '') {
                throw new CacheException(sprintf("Cache store '%s' prefix must be a non-empty string", $name));
            }

            $storePrefix = $config['prefix'];
        }

        if (array_key_exists('connection', $config)) {
            $connection = $config['connection'];

            if (is_array($connection)) {
                $connectionConfig = $connection;
            } elseif (is_string($connection) && trim($connection) !== '') {
                $connectionConfig = self::resolveRedisConnectionConfig($app, $connection);
            } else {
                throw new CacheException(sprintf("Cache store '%s' connection must be a non-empty string or array", $name));
            }

            $client = self::createRedisClient($app, $connectionConfig);
            $app->onShutdown(static function () use ($client): void {
                $client->close();
            });

            return new RedisStore($client, $storePrefix, $allowedClasses);
        }

        $client = self::resolveRegisteredRedisClient($app);

        if ($client !== null) {
            return new RedisStore($client, $storePrefix, $allowedClasses);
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
            $client = self::createRedisClient($app, $rootConfig);
            $app->onShutdown(static function () use ($client): void {
                $client->close();
            });

            return new RedisStore($client, $storePrefix, $allowedClasses);
        }

        throw new CacheException(
            sprintf("Cache store '%s' requires a registered RedisClient or a connection configuration", $name),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function resolveRedisConnectionConfig(Application $app, string $connection): array
    {
        $config = $app->getConfig();
        $candidates = [
            'redis.connections.' . $connection,
            'redis.' . $connection,
        ];

        foreach ($candidates as $key) {
            $value = $config->get($key);

            if (is_array($value)) {
                return $value;
            }
        }

        throw new CacheException(sprintf("Redis connection '%s' is not configured", $connection));
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function createRedisClient(Application $app, array $config): RedisClient
    {
        try {
            $options = RedisOptions::fromArray($config);
            $poolOptions = null;

            if (array_key_exists('pool', $config)) {
                if (!is_array($config['pool'])) {
                    throw new CacheException('Redis pool configuration must be an array');
                }

                $poolOptions = self::createRedisPoolOptions($config['pool']);
            }

            return new RedisClient($options, $poolOptions, $app->getLoop());
        } catch (CacheException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new CacheException('Invalid Redis configuration: ' . $error->getMessage(), 0, $error);
        }
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function createRedisPoolOptions(array $config): RedisPoolOptions
    {
        return new RedisPoolOptions(
            maxConnections: self::intOption($config, 'max_connections', 10),
            minConnections: self::intOption($config, 'min_connections', 0),
            maxIdle: self::intOption($config, 'max_idle', 10),
            idleTimeout: self::floatOption($config, 'idle_timeout', 60.0),
            acquireTimeout: self::floatOption($config, 'acquire_timeout', 5.0),
        );
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new CacheException(sprintf('Redis pool option "%s" must be an integer', $key));
        }

        return (int) $value;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function floatOption(array $config, string $key, float $default): float
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            throw new CacheException(sprintf('Redis pool option "%s" must be numeric', $key));
        }

        return (float) $value;
    }

    private static function resolveRegisteredRedisClient(Application $app): ?RedisClient
    {
        $container = $app->getContainer();

        if (!$container->isRegistered(RedisClient::class)) {
            return null;
        }

        try {
            $client = $container->get(RedisClient::class);
        } catch (\Throwable $error) {
            throw new CacheException('Unable to resolve RedisClient from container: ' . $error->getMessage(), 0, $error);
        }

        if (!$client instanceof RedisClient) {
            throw new CacheException('Container service ' . RedisClient::class . ' must be a RedisClient');
        }

        return $client;
    }
}
