<?php

declare(strict_types=1);

namespace App\Provider;

use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Renesans\Application\Application;
use Renesans\Database\ConnectionInterface;

/**
 * Typed accessors for application configuration and the database connection.
 *
 * @internal
 */
final class ConfigHelper
{
    public static function connection(ContainerInterface $container): ConnectionInterface
    {
        $connection = $container->get(ConnectionInterface::class);

        if (!$connection instanceof ConnectionInterface) {
            throw new InvalidArgumentException('Database ConnectionInterface service is invalid.');
        }

        return $connection;
    }

    public static function stringConfig(Application $app, string $key, string $default): string
    {
        $value = $app->config($key, $default);

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must be a non-empty string.", $key));
        }

        return $value;
    }

    public static function intConfig(Application $app, string $key, int $default): int
    {
        $value = $app->config($key, $default);

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must be an integer.", $key));
        }

        return $value;
    }

    public static function nullableIntConfig(Application $app, string $key, ?int $default = null): ?int
    {
        $value = $app->config($key, $default);

        if ($value === null) {
            return null;
        }

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must be an integer or null.", $key));
        }

        return $value;
    }

    public static function boolConfig(Application $app, string $key, bool $default): bool
    {
        $value = $app->config($key, $default);

        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must be a boolean.", $key));
        }

        return $value;
    }
}
