<?php

declare(strict_types=1);

namespace Renesans\Bindings\Features;

use Renesans\Features\ArrayFeatureStore;
use Renesans\Features\FeatureContext;
use Renesans\Features\FeatureException;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;
use Renesans\Features\FeatureStoreInterface;
use Renesans\Features\InMemoryFeatureStore;
use Renesans\Features\JsonFileFeatureStore;
use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionPool;
use Renesans\Features\Audit\CallableFeatureAuditLog;
use Renesans\Features\Audit\FeatureAuditLogInterface;
use Renesans\Features\Store\DatabaseFeatureStore;
use Renesans\Features\Store\RedisFeatureStore;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;
use Throwable;

final class FeaturesServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        self::config($app);

        self::registerSingleton(
            $app,
            FeatureStoreInterface::class,
            static function () use ($app): FeatureStoreInterface {
                return self::buildStore($app);
            },
        );
        self::registerSingleton($app, FeatureManager::class, static function () use ($app): FeatureManager {
            $config = self::config($app);
            $store = self::resolve($app, FeatureStoreInterface::class, FeatureStoreInterface::class);
            $defaultEnabled = self::boolOption(
                $config,
                ['default_enabled', 'defaultEnabled'],
                false,
                'features.default_enabled',
            );

            return new FeatureManager($store, $defaultEnabled, self::resolveAudit($app, $config));
        });
        self::registerSingleton($app, FeatureContext::class, static function () use ($app): FeatureContext {
            $config = self::config($app);
            $context = $config['context'] ?? [];

            if (!is_array($context)) {
                throw new FeatureException("Configuration 'features.context' must be an array");
            }

            /** @var array<string, mixed> $context */
            return new FeatureContext($context);
        });
    }

    public function boot(Application $app): void
    {
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(Application $app): array
    {
        $value = $app->getConfig()->get('features');

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new FeatureException("Configuration 'features' must be an array");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function buildStore(Application $app): FeatureStoreInterface
    {
        $section = self::config($app);
        $store = $section['store'] ?? null;

        if ($store instanceof FeatureStoreInterface) {
            return $store;
        }

        if ($store === null) {
            return new ArrayFeatureStore(self::flagsConfig($section, $section));
        }

        if (is_string($store)) {
            $trimmed = trim($store);

            if ($trimmed === '') {
                throw new FeatureException("Configuration 'features.store' must be a non-empty string");
            }

            $built = self::buildDriverStore($app, $trimmed, $section, $section);

            if ($built !== null) {
                return $built;
            }

            return self::resolve($app, $trimmed, FeatureStoreInterface::class);
        }

        if (!is_array($store)) {
            throw new FeatureException(
                "Configuration 'features.store' must be a FeatureStoreInterface instance, string or array",
            );
        }

        $driver = $store['driver'] ?? $store['type'] ?? 'array';

        if (!is_string($driver) || trim($driver) === '') {
            throw new FeatureException("Configuration 'features.store.driver' must be a non-empty string");
        }

        $normalizedDriver = strtolower(trim($driver));

        if (in_array($normalizedDriver, ['service', 'custom', 'container'], true)) {
            $id = $store['id'] ?? $store['service'] ?? null;

            if (!is_string($id) || trim($id) === '') {
                throw new FeatureException(
                    "Configuration 'features.store.id' must be a non-empty service id for a custom feature store",
                );
            }

            return self::resolve($app, trim($id), FeatureStoreInterface::class);
        }

        $built = self::buildDriverStore($app, $normalizedDriver, $store, $section);

        if ($built !== null) {
            return $built;
        }

        throw new FeatureException(sprintf("Unsupported feature store driver '%s'", $driver));
    }

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    private static function buildDriverStore(
        Application $app,
        string $driver,
        array $storeConfig,
        array $section,
    ): ?FeatureStoreInterface {
        return match (strtolower(trim($driver))) {
            'array', 'config' => new ArrayFeatureStore(self::flagsConfig($storeConfig, $section)),
            'memory', 'in_memory', 'inmemory' => self::buildMemoryStore($storeConfig, $section),
            'json', 'json_file', 'jsonfile', 'file' => self::buildJsonFileStore($app, $storeConfig, $section),
            'redis' => self::buildRedisFeatureStore($app, $storeConfig, $section),
            'database', 'db' => self::buildDatabaseFeatureStore($app, $storeConfig, $section),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    private static function buildMemoryStore(array $storeConfig, array $section): InMemoryFeatureStore
    {
        $arrayStore = new ArrayFeatureStore(self::flagsConfig($storeConfig, $section));

        return new InMemoryFeatureStore($arrayStore->all());
    }

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    private static function buildJsonFileStore(
        Application $app,
        array $storeConfig,
        array $section,
    ): JsonFileFeatureStore {
        $path = $storeConfig['path'] ?? $storeConfig['file'] ?? $section['path'] ?? $section['file'] ?? null;

        if (!is_string($path) || trim($path) === '') {
            throw new FeatureException(
                "Configuration 'features.store.path' must be a non-empty string for the json_file store",
            );
        }

        $resolvedPath = self::resolvePath($app, trim($path));
        $logger = self::resolveLogger($app, $storeConfig, $section);

        return new JsonFileFeatureStore($resolvedPath, $logger);
    }

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    private static function buildRedisFeatureStore(
        Application $app,
        array $storeConfig,
        array $section,
    ): RedisFeatureStore {
        $client = self::resolveRedisClient($app, $storeConfig, $section);
        $prefix = self::option($storeConfig, $section, ['prefix'], 'renesans:features:');

        if (!is_string($prefix) || trim($prefix) === '') {
            throw new FeatureException("Configuration 'features.store.prefix' must be a non-empty string");
        }

        $ttl = self::option($storeConfig, $section, ['ttl', 'ttl_seconds', 'ttlSeconds'], null);

        if ($ttl !== null) {
            if (!is_int($ttl) || $ttl <= 0) {
                throw new FeatureException(
                    "Configuration 'features.store.ttl' must be a positive integer number of seconds",
                );
            }
        }

        return new RedisFeatureStore($client, $prefix, $ttl);
    }

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    private static function resolveRedisClient(
        Application $app,
        array $storeConfig,
        array $section,
    ): RedisClient {
        $client = self::option($storeConfig, $section, ['client'], null);

        if ($client !== null) {
            if ($client instanceof RedisClient) {
                return $client;
            }

            if (is_string($client) && trim($client) !== '') {
                return self::resolve($app, trim($client), RedisClient::class);
            }

            throw new FeatureException(
                "Configuration 'features.store.client' must be a RedisClient instance or service id",
            );
        }

        if ($app->getContainer()->isRegistered(RedisClient::class)) {
            return self::resolve($app, RedisClient::class, RedisClient::class);
        }

        $connection = self::option($storeConfig, $section, ['connection'], null);

        if ($connection === null) {
            $root = $app->getConfig()->get('redis');

            if (is_array($root) && self::looksLikeRedisConnection($root)) {
                $connection = $root;
            }
        }

        if ($connection === null) {
            throw new FeatureException(
                "Redis feature store requires a registered RedisClient, 'features.store.client' or 'features.store.connection'",
            );
        }

        if (is_string($connection)) {
            $name = trim($connection);

            if ($name === '') {
                throw new FeatureException(
                    "Configuration 'features.store.connection' must be a non-empty string or array",
                );
            }

            $config = self::redisConnectionConfig($app, $name);
        } elseif (is_array($connection)) {
            /** @var array<string, mixed> $connection */
            $config = $connection;
        } else {
            throw new FeatureException(
                "Configuration 'features.store.connection' must be a non-empty string or array",
            );
        }

        try {
            $options = RedisOptions::fromArray($config);
            $poolOptions = null;

            if (array_key_exists('pool', $config)) {
                if (!is_array($config['pool'])) {
                    throw new FeatureException('Redis pool configuration must be an array');
                }

                /** @var array<string, mixed> $poolConfig */
                $poolConfig = $config['pool'];
                $poolOptions = self::redisPoolOptions($poolConfig);
            }

            $client = new RedisClient($options, $poolOptions, $app->getLoop());
        } catch (FeatureException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new FeatureException('Invalid Redis configuration: ' . $error->getMessage(), 0, $error);
        }

        $app->onShutdown(static function () use ($client): void {
            try {
                $client->close();
            } catch (Throwable) {
                // Best-effort shutdown: closing the optional HTTP client must not break app shutdown.
            }
        });

        return $client;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function looksLikeRedisConnection(array $config): bool
    {
        foreach (['host', 'port', 'password', 'username', 'database', 'connections'] as $key) {
            if (array_key_exists($key, $config)) {
                if ($key === 'connections') {
                    continue;
                }

                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private static function redisConnectionConfig(Application $app, string $name): array
    {
        $config = $app->getConfig();

        foreach (['redis.connections.' . $name, 'redis.' . $name] as $key) {
            $value = $config->get($key);

            if (is_array($value)) {
                /** @var array<string, mixed> $value */
                return $value;
            }
        }

        throw new FeatureException(sprintf("Redis connection '%s' is not configured", $name));
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function redisPoolOptions(array $config): RedisPoolOptions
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
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    private static function buildDatabaseFeatureStore(
        Application $app,
        array $storeConfig,
        array $section,
    ): DatabaseFeatureStore {
        $connection = self::resolveDatabaseConnection($app, $storeConfig, $section);
        $table = self::option($storeConfig, $section, ['table'], DatabaseFeatureStore::DEFAULT_TABLE);

        if (!is_string($table) || trim($table) === '') {
            throw new FeatureException("Configuration 'features.store.table' must be a non-empty string");
        }

        $cacheTtl = self::option(
            $storeConfig,
            $section,
            ['cache_ttl', 'cacheTtl'],
            DatabaseFeatureStore::DEFAULT_CACHE_TTL,
        );

        if (is_string($cacheTtl) && is_numeric($cacheTtl)) {
            $cacheTtl = (float) $cacheTtl;
        }

        if (!is_int($cacheTtl) && !is_float($cacheTtl)) {
            throw new FeatureException(
                "Configuration 'features.store.cache_ttl' must be a non-negative number",
            );
        }

        $cacheTtl = (float) $cacheTtl;

        if (!is_finite($cacheTtl) || $cacheTtl < 0.0) {
            throw new FeatureException(
                "Configuration 'features.store.cache_ttl' must be a non-negative number",
            );
        }

        $ensureSchema = self::option($storeConfig, $section, ['ensure_schema', 'ensureSchema'], false);

        if (!is_bool($ensureSchema)) {
            throw new FeatureException("Configuration 'features.store.ensure_schema' must be a boolean");
        }

        $store = new DatabaseFeatureStore($connection, trim($table), $cacheTtl);

        if ($ensureSchema) {
            $store->ensureSchema();
        }

        return $store;
    }

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    private static function resolveDatabaseConnection(
        Application $app,
        array $storeConfig,
        array $section,
    ): ConnectionInterface {
        $connection = self::option($storeConfig, $section, ['connection'], null);

        if ($connection !== null) {
            if ($connection instanceof ConnectionInterface) {
                return $connection;
            }

            if (is_string($connection) && trim($connection) !== '') {
                return self::resolve($app, trim($connection), ConnectionInterface::class);
            }

            throw new FeatureException(
                "Configuration 'features.store.connection' must be a ConnectionInterface instance or service id",
            );
        }

        $container = $app->getContainer();

        foreach ([ConnectionInterface::class, ConnectionPool::class] as $id) {
            if ($container->isRegistered($id)) {
                return self::resolve($app, $id, ConnectionInterface::class);
            }
        }

        throw new FeatureException(
            "Configuration 'features.store.connection' is required for the database feature store",
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function resolveAudit(Application $app, array $config): ?FeatureAuditLogInterface
    {
        if (!array_key_exists('audit', $config) || $config['audit'] === null) {
            return null;
        }

        $audit = $config['audit'];

        if ($audit instanceof FeatureAuditLogInterface) {
            return $audit;
        }

        if (is_string($audit)) {
            if (trim($audit) === '') {
                throw new FeatureException(
                    "Configuration 'features.audit' must be a FeatureAuditLogInterface, callable or service id",
                );
            }

            return self::resolve($app, trim($audit), FeatureAuditLogInterface::class);
        }

        if (is_callable($audit)) {
            return new CallableFeatureAuditLog($audit);
        }

        throw new FeatureException(
            "Configuration 'features.audit' must be a FeatureAuditLogInterface, callable or service id",
        );
    }

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     * @param list<string> $keys
     */
    private static function option(array $storeConfig, array $section, array $keys, mixed $default): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $storeConfig)) {
                return $storeConfig[$key];
            }

            if (array_key_exists($key, $section)) {
                return $section[$key];
            }
        }

        return $default;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
            throw new FeatureException(sprintf('Redis pool option "%s" must be an integer', $key));
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function floatOption(array $config, string $key, float $default): float
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            throw new FeatureException(sprintf('Redis pool option "%s" must be numeric', $key));
        }

        return (float) $value;
    }

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     * @return array<string, FeatureFlag|array<string, mixed>|bool|int>
     */
    private static function flagsConfig(array $storeConfig, array $section): array
    {
        $flags = $storeConfig['flags'] ?? $section['flags'] ?? [];

        if (!is_array($flags)) {
            throw new FeatureException("Configuration 'features.flags' must be an array");
        }

        $normalized = [];

        foreach ($flags as $name => $definition) {
            if (!is_string($name) || trim($name) === '') {
                throw new FeatureException('Feature flag name must be a non-empty string');
            }

            if (
                !$definition instanceof FeatureFlag
                && !is_array($definition)
                && !is_bool($definition)
                && !is_int($definition)
            ) {
                throw new FeatureException(sprintf(
                    "Configuration 'features.flags.%s' must be a FeatureFlag, array, boolean or integer",
                    $name,
                ));
            }

            /** @var FeatureFlag|array<string, mixed>|bool|int $definition */
            $normalized[$name] = $definition;
        }

        return $normalized;
    }

    private static function resolvePath(Application $app, string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }

        return $app->basePath($path);
    }

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    private static function resolveLogger(
        Application $app,
        array $storeConfig,
        array $section,
    ): ?LoggerInterface {
        $logger = $storeConfig['logger'] ?? $section['logger'] ?? null;

        if ($logger instanceof LoggerInterface) {
            return $logger;
        }

        if (is_string($logger) && trim($logger) !== '') {
            return self::resolve($app, trim($logger), LoggerInterface::class);
        }

        if ($logger !== null) {
            throw new FeatureException(
                "Configuration 'features.store.logger' must be a LoggerInterface instance or service id",
            );
        }

        if ($app->getContainer()->isRegistered(LoggerInterface::class)) {
            return self::resolve($app, LoggerInterface::class, LoggerInterface::class);
        }

        return null;
    }

    private static function registerSingleton(Application $app, string $id, callable $factory): void
    {
        $container = $app->getContainer();

        if ($container->isRegistered($id)) {
            return;
        }

        $container->singleton($id, $factory);
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    private static function resolve(Application $app, string $id, string $type): object
    {
        try {
            $service = $app->getContainer()->get($id);
        } catch (Throwable $error) {
            throw new FeatureException(
                sprintf("Unable to resolve features service '%s': %s", $id, $error->getMessage()),
                0,
                $error,
            );
        }

        if (!$service instanceof $type) {
            throw new FeatureException(sprintf("Service '%s' must implement %s", $id, $type));
        }

        return $service;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $keys
     */
    private static function boolOption(array $config, array $keys, bool $default, string $path): bool
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $config)) {
                continue;
            }

            $value = $config[$key];

            if (!is_bool($value)) {
                throw new FeatureException(sprintf("Configuration '%s' must be a boolean", $path));
            }

            return $value;
        }

        return $default;
    }
}
