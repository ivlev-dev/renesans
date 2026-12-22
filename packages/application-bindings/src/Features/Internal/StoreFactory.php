<?php

declare(strict_types=1);

namespace Renesans\Bindings\Features\Internal;

use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Features\ArrayFeatureStore;
use Renesans\Features\FeatureException;
use Renesans\Features\FeatureStoreInterface;
use Renesans\Features\InMemoryFeatureStore;
use Renesans\Features\JsonFileFeatureStore;

/**
 * @internal
 */
final class StoreFactory
{
    public static function buildStore(Application $app): FeatureStoreInterface
    {
        $section = ConfigReader::config($app);
        $store = $section['store'] ?? null;

        if ($store instanceof FeatureStoreInterface) {
            return $store;
        }

        if ($store === null) {
            return new ArrayFeatureStore(ConfigReader::flagsConfig($section, $section));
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

            return ContainerHelper::resolve($app, $trimmed, FeatureStoreInterface::class);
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

            return ContainerHelper::resolve($app, trim($id), FeatureStoreInterface::class);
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
            'array', 'config' => new ArrayFeatureStore(ConfigReader::flagsConfig($storeConfig, $section)),
            'memory', 'in_memory', 'inmemory' => self::buildMemoryStore($storeConfig, $section),
            'json', 'json_file', 'jsonfile', 'file' => self::buildJsonFileStore($app, $storeConfig, $section),
            'redis' => RedisStoreFactory::buildRedisFeatureStore($app, $storeConfig, $section),
            'database', 'db' => DatabaseStoreFactory::buildDatabaseFeatureStore($app, $storeConfig, $section),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    private static function buildMemoryStore(array $storeConfig, array $section): InMemoryFeatureStore
    {
        $arrayStore = new ArrayFeatureStore(ConfigReader::flagsConfig($storeConfig, $section));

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
            return ContainerHelper::resolve($app, trim($logger), LoggerInterface::class);
        }

        if ($logger !== null) {
            throw new FeatureException(
                "Configuration 'features.store.logger' must be a LoggerInterface instance or service id",
            );
        }

        if ($app->getContainer()->isRegistered(LoggerInterface::class)) {
            return ContainerHelper::resolve($app, LoggerInterface::class, LoggerInterface::class);
        }

        return null;
    }
}
