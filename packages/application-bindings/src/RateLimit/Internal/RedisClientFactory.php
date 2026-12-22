<?php

declare(strict_types=1);

namespace Renesans\Bindings\RateLimit\Internal;

use Renesans\Application\Application;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;
use Throwable;

/**
 * @internal
 */
final class RedisClientFactory
{
    /**
     * @return array{0: RedisClient, 1: bool}
     */
    public static function resolveRedisClient(Application $app, mixed $clientOption, mixed $connection): array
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
}
