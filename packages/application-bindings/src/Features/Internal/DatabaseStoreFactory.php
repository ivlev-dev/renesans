<?php

declare(strict_types=1);

namespace Renesans\Bindings\Features\Internal;

use Renesans\Application\Application;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionPool;
use Renesans\Features\FeatureException;
use Renesans\Features\Store\DatabaseFeatureStore;

/**
 * @internal
 */
final class DatabaseStoreFactory
{
    /**
     * @param array<string, mixed> $storeConfig
     * @param array<string, mixed> $section
     */
    public static function buildDatabaseFeatureStore(
        Application $app,
        array $storeConfig,
        array $section,
    ): DatabaseFeatureStore {
        $connection = self::resolveDatabaseConnection($app, $storeConfig, $section);
        $table = ConfigReader::option($storeConfig, $section, ['table'], DatabaseFeatureStore::DEFAULT_TABLE);

        if (!is_string($table) || trim($table) === '') {
            throw new FeatureException("Configuration 'features.store.table' must be a non-empty string");
        }

        $cacheTtl = ConfigReader::option(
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

        $ensureSchema = ConfigReader::option($storeConfig, $section, ['ensure_schema', 'ensureSchema'], false);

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
        $connection = ConfigReader::option($storeConfig, $section, ['connection'], null);

        if ($connection !== null) {
            if ($connection instanceof ConnectionInterface) {
                return $connection;
            }

            if (is_string($connection) && trim($connection) !== '') {
                return ContainerHelper::resolve($app, trim($connection), ConnectionInterface::class);
            }

            throw new FeatureException(
                "Configuration 'features.store.connection' must be a ConnectionInterface instance or service id",
            );
        }

        $container = $app->getContainer();

        foreach ([ConnectionInterface::class, ConnectionPool::class] as $id) {
            if ($container->isRegistered($id)) {
                return ContainerHelper::resolve($app, $id, ConnectionInterface::class);
            }
        }

        throw new FeatureException(
            "Configuration 'features.store.connection' is required for the database feature store",
        );
    }
}
