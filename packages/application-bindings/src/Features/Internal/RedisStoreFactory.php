<?php

declare(strict_types=1);

namespace Renesans\Bindings\Features\Internal;

use Renesans\Application\Application;
use Renesans\Features\FeatureException;
use Renesans\Features\Store\RedisFeatureStore;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;
use Throwable;

/**
 * @internal
 */
final class RedisStoreFactory
{
    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    public static function buildRedisFeatureStore(
        Application $app,
        array $storeConfig,
        array $section,
    ): RedisFeatureStore {
        $client = self::resolveRedisClient($app, $storeConfig, $section);
        $prefix = ConfigReader::option($storeConfig, $section, ['prefix'], 'renesans:features:');

        if (!is_string($prefix) || trim($prefix) === '') {
            throw new FeatureException("Configuration 'features.store.prefix' must be a non-empty string");
        }

        $ttl = ConfigReader::option($storeConfig, $section, ['ttl', 'ttl_seconds', 'ttlSeconds'], null);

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
        $client = ConfigReader::option($storeConfig, $section, ['client'], null);

        if ($client !== null) {
            if ($client instanceof RedisClient) {
                return $client;
            }

            if (is_string($client) && trim($client) !== '') {
                return ContainerHelper::resolve($app, trim($client), RedisClient::class);
            }

            throw new FeatureException(
                "Configuration 'features.store.client' must be a RedisClient instance or service id",
            );
        }

        if ($app->getContainer()->isRegistered(RedisClient::class)) {
            return ContainerHelper::resolve($app, RedisClient::class, RedisClient::class);
        }

        $connection = ConfigReader::option($storeConfig, $section, ['connection'], null);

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
            maxConnections: ConfigReader::intOption($config, 'max_connections', 10),
            minConnections: ConfigReader::intOption($config, 'min_connections', 0),
            maxIdle: ConfigReader::intOption($config, 'max_idle', 10),
            idleTimeout: ConfigReader::floatOption($config, 'idle_timeout', 60.0),
            acquireTimeout: ConfigReader::floatOption($config, 'acquire_timeout', 5.0),
        );
    }
}
