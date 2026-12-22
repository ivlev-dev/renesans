<?php

declare(strict_types=1);

namespace Renesans\Bindings\Observability\Internal;

use Renesans\Application\Application;
use Renesans\Observability\Exception\ObservabilityException;

/**
 * @internal
 */
final class ConfigReader
{
    /**
     * @var list<string>
     */
    public const DEFAULT_EXCLUDE_PATHS = ['/health', '/health/live', '/health/ready', '/metrics'];

    /**
     * @return array<string, mixed>
     */
    public static function config(Application $app): array
    {
        $value = $app->getConfig()->get('observability');

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new ObservabilityException("Configuration 'observability' must be an array");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function section(array $config, string $key): array
    {
        $value = $config[$key] ?? null;

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new ObservabilityException(sprintf("Configuration 'observability.%s' must be an array", $key));
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $tracing
     * @return array<string, mixed>
     */
    public static function otlpConfig(array $tracing): array
    {
        $value = $tracing['otlp'] ?? null;

        if ($value === null || is_bool($value)) {
            return [];
        }

        if (!is_array($value)) {
            throw new ObservabilityException(
                "Configuration 'observability.tracing.otlp' must be an array or boolean",
            );
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function boolOption(array $config, string $key, bool $default, string $path): bool
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_bool($value)) {
            throw new ObservabilityException(sprintf("Configuration '%s' must be a boolean", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function stringOption(array $config, string $key, string $default, string $path): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new ObservabilityException(sprintf("Configuration '%s' must be a non-empty string", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function optionalStringOption(array $config, string $key, string $path): ?string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new ObservabilityException(sprintf("Configuration '%s' must be a non-empty string or null", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function intOption(array $config, string $key, int $default, string $path): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value)) {
            throw new ObservabilityException(sprintf("Configuration '%s' must be an integer", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function floatOption(array $config, string $key, float $default, string $path): float
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value) && !is_float($value)) {
            throw new ObservabilityException(sprintf("Configuration '%s' must be a number", $path));
        }

        return (float) $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $default
     * @return list<string>
     */
    public static function stringListOption(
        array $config,
        string $key,
        array $default,
        string $path,
    ): array {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if ($value === null && $key !== 'exclude_paths') {
            return $default;
        }

        if (!is_array($value)) {
            throw new ObservabilityException(sprintf("Configuration '%s' must be an array of strings", $path));
        }

        $result = [];

        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new ObservabilityException(sprintf("Configuration '%s' must contain only non-empty strings", $path));
            }

            $result[] = $item;
        }

        return $result;
    }
}
