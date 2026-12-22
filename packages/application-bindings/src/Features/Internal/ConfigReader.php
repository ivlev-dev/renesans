<?php

declare(strict_types=1);

namespace Renesans\Bindings\Features\Internal;

use Renesans\Application\Application;
use Renesans\Features\FeatureException;
use Renesans\Features\FeatureFlag;

/**
 * @internal
 */
final class ConfigReader
{
    /**
     * @return array<string, mixed>
     */
    public static function config(Application $app): array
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

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     * @param list<string> $keys
     */
    public static function option(array $storeConfig, array $section, array $keys, mixed $default): mixed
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
    public static function intOption(array $config, string $key, int $default): int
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
    public static function floatOption(array $config, string $key, float $default): float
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
     * @param array<string, mixed> $config
     * @param list<string> $keys
     */
    public static function boolOption(array $config, array $keys, bool $default, string $path): bool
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

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     * @return array<string, FeatureFlag|array<string, mixed>|bool|int>
     */
    public static function flagsConfig(array $storeConfig, array $section): array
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
}
