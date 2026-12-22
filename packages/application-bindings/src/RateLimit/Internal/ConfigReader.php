<?php

declare(strict_types=1);

namespace Renesans\Bindings\RateLimit\Internal;

use Closure;
use Renesans\Application\Application;
use Renesans\RateLimit\InvalidRateLimitException;
use Throwable;

/**
 * @internal
 */
final class ConfigReader
{
    /**
     * @return array<array-key, mixed>
     */
    public static function readConfig(Application $app): array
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

    public static function resolveService(Application $app, string $id, string $label): mixed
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

    public static function resolveCallable(Application $app, mixed $value, string $label): Closure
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

    public static function resolveOptionalCallable(Application $app, mixed $value, string $label): ?Closure
    {
        if ($value === null) {
            return null;
        }

        return self::resolveCallable($app, $value, $label);
    }

    public static function assertOptionalCallableShape(mixed $value, string $label): void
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
    public static function intOption(array $config, string $key, int $default, string $label): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        return self::intValue($config[$key], $label . '.' . $key, $default);
    }

    public static function intValue(mixed $value, string $label, int $default): int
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
    public static function boolOption(array $config, string $key, bool $default): bool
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
    public static function stringOption(array $config, string $key, string $default): string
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
