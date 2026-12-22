<?php

declare(strict_types=1);

namespace Renesans\Bindings\Orm;

use Renesans\Orm\EntityManager;
use Renesans\Orm\EventManager;
use Renesans\Orm\SchemaTool;
use ReflectionClass;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Config\Config;
use Renesans\Coroutine\Coroutine;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\DriverInterface;
use Renesans\Database\PoolOptions;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Metadata\MetadataFactory;
use Renesans\Orm\Metadata\Xml\XmlMappingLoader;
use Throwable;

final class OrmServiceProvider implements ServiceProviderInterface
{
    /** @var array<string, string> */
    private const DRIVER_CLASSES = [
        'pgsql' => 'Renesans\\Database\\Postgres\\PostgresDriver',
        'postgres' => 'Renesans\\Database\\Postgres\\PostgresDriver',
        'postgresql' => 'Renesans\\Database\\Postgres\\PostgresDriver',
        'mysql' => 'Renesans\\Database\\Mysql\\MysqlDriver',
        'mariadb' => 'Renesans\\Database\\Mysql\\MysqlDriver',
        'sqlite' => 'Renesans\\Database\\Sqlite\\SqliteDriver',
        'sqlite3' => 'Renesans\\Database\\Sqlite\\SqliteDriver',
    ];

    public function register(Application $app): void
    {
        $config = $app->getConfig();
        $connections = $config->get('database.connections');

        if (!is_array($connections) || $connections === []) {
            throw new OrmException("Configuration 'database.connections' must be a non-empty array");
        }

        $default = $config->get('database.default');

        if (!is_string($default) || trim($default) === '') {
            if (count($connections) === 1) {
                $default = (string) array_key_first($connections);
            } else {
                throw new OrmException("Configuration 'database.default' must be a non-empty string");
            }
        }

        if (!isset($connections[$default])) {
            throw new OrmException("Default database connection '$default' is not configured");
        }

        foreach ($connections as $name => $connectionConfig) {
            if (!is_string($name) || trim($name) === '') {
                throw new OrmException('Database connection name must be a non-empty string');
            }

            if (!is_array($connectionConfig)) {
                throw new OrmException("Database connection '$name' configuration must be an array");
            }

            self::validateConnectionConfig($name, $connectionConfig);
        }

        $container = $app->getContainer();
        $resolved = [];

        $resolvePool = static function (string $name) use (&$resolved, $connections, $app): ConnectionPool {
            if (isset($resolved[$name])) {
                return $resolved[$name];
            }

            $pool = self::buildPool($connections[$name], $app);
            $resolved[$name] = $pool;

            return $pool;
        };

        foreach (array_keys($connections) as $name) {
            $name = (string) $name;
            $singleton = static function () use ($resolvePool, $name): ConnectionPool {
                return $resolvePool($name);
            };

            $container->singleton($name, $singleton);
            $container->singleton('database.connection.' . $name, $singleton);
            $container->singleton('db.' . $name, $singleton);
        }

        $container->singleton('database.default', static function () use ($resolvePool, $default): ConnectionPool {
            return $resolvePool($default);
        });
        $container->singleton(ConnectionInterface::class, static function () use ($container): ConnectionInterface {
            return $container->get('database.default');
        });
        $container->singleton(ConnectionPool::class, static function () use ($container): ConnectionPool {
            return $container->get('database.default');
        });

        $xmlPaths = self::resolveXmlMappingPaths($config, $app);
        $xmlLoader = $xmlPaths === [] ? null : new XmlMappingLoader($xmlPaths);

        if ($xmlLoader !== null) {
            $container->singleton(XmlMappingLoader::class, static fn (): XmlMappingLoader => $xmlLoader);
        }

        $container->singleton(MetadataFactory::class, static fn (): MetadataFactory => new MetadataFactory(xmlLoader: $xmlLoader));
        $container->singleton(EventManager::class, static fn (): EventManager => new EventManager());
        $container->singleton(EntityManager::class, static function () use ($container): EntityManager {
            $connection = $container->get('database.default');
            $metadataFactory = $container->get(MetadataFactory::class);
            $events = $container->get(EventManager::class);

            if (!$connection instanceof ConnectionInterface) {
                throw new OrmException('Default database connection does not implement ' . ConnectionInterface::class);
            }

            if (!$metadataFactory instanceof MetadataFactory) {
                throw new OrmException('MetadataFactory service is invalid');
            }

            if (!$events instanceof EventManager) {
                throw new OrmException('EventManager service is invalid');
            }

            return new EntityManager($connection, $metadataFactory, $events);
        });
        $container->singleton(SchemaTool::class, static function () use ($container, $config): SchemaTool {
            $entityManager = $container->get(EntityManager::class);
            $classes = $config->get('orm.classes', []);

            if (!is_array($classes)) {
                throw new OrmException("Configuration 'orm.classes' must be an array of entity class names");
            }

            /** @var list<string> $classes */
            $classes = array_values($classes);

            if (!$entityManager instanceof EntityManager) {
                throw new OrmException('EntityManager service is invalid');
            }

            return new SchemaTool($entityManager, $classes);
        });

        $app->onShutdown(static function () use (&$resolved): void {
            foreach ($resolved as $pool) {
                try {
                    CoroutineRunner::run(static function () use ($pool): void {
                        if (!$pool->isClosed()) {
                            $pool->close();
                        }
                    });
                } catch (Throwable) {
                    // Best-effort shutdown: pool close failure must not break app shutdown.
                }
            }

            $resolved = [];
        });
    }

    public function boot(Application $app): void
    {
    }

    /**
     * @param array<int|string, mixed> $config
     */
    /**
     * @return list<string>
     */
    private static function resolveXmlMappingPaths(Config $config, Application $app): array
    {
        if ($config->has('orm.xml_mappings')) {
            $configured = $config->get('orm.xml_mappings');

            if ($configured !== null) {
                if (is_string($configured)) {
                    if (trim($configured) === '') {
                        throw new OrmException("Configuration 'orm.xml_mappings' must not contain empty paths");
                    }

                    return [$configured];
                }

                if (!is_array($configured)) {
                    throw new OrmException("Configuration 'orm.xml_mappings' must be a string or an array of paths");
                }

                $paths = [];

                foreach ($configured as $path) {
                    if (!is_string($path) || trim($path) === '') {
                        throw new OrmException("Configuration 'orm.xml_mappings' must contain only non-empty string paths");
                    }

                    $paths[] = $path;
                }

                return $paths;
            }
        }

        $directory = $app->basePath('config/orm');

        return is_dir($directory) ? [$directory] : [];
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function validateConnectionConfig(string $name, array $config): void
    {
        $driver = $config['driver'] ?? null;

        if (!is_string($driver) || trim($driver) === '') {
            throw new OrmException("Database connection '$name' is missing a driver");
        }

        $driverClass = self::driverClass($driver);

        if ($driverClass === null) {
            throw new OrmException("Unsupported database driver '$driver' for connection '$name'");
        }

        if (!class_exists($driverClass)) {
            throw new OrmException(
                "Database driver class '$driverClass' for driver '$driver' is not installed",
            );
        }
    }

    /**
     * @param array<int|string, mixed> $config
     */
    private static function buildPool(array $config, Application $app): ConnectionPool
    {
        $driverName = (string) $config['driver'];
        $driverClass = self::driverClass($driverName);

        if ($driverClass === null) {
            throw new OrmException("Unsupported database driver '$driverName'");
        }

        if (!class_exists($driverClass)) {
            throw new OrmException(
                "Database driver class '$driverClass' for driver '$driverName' is not installed",
            );
        }

        try {
            $reflection = new ReflectionClass($driverClass);
            $constructor = $reflection->getConstructor();

            if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
                throw new OrmException("Database driver '$driverClass' requires constructor arguments");
            }

            $driver = $reflection->newInstance();
        } catch (OrmException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new OrmException("Failed to instantiate database driver '$driverClass': {$error->getMessage()}", 0, $error);
        }

        if (!$driver instanceof DriverInterface) {
            throw new OrmException("Database driver '$driverClass' must implement " . DriverInterface::class);
        }

        try {
            /** @var array<string, mixed> $optionsConfig */
            $optionsConfig = $config;
            $options = ConnectionOptions::fromArray($optionsConfig);
        } catch (Throwable $error) {
            throw new OrmException("Invalid database connection options: {$error->getMessage()}", 0, $error);
        }

        $poolConfig = $config['pool'] ?? [];

        if (!is_array($poolConfig)) {
            throw new OrmException("Database connection pool configuration must be an array");
        }

        try {
            $poolOptions = self::buildPoolOptions($poolConfig);
        } catch (OrmException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new OrmException("Invalid database pool options: {$error->getMessage()}", 0, $error);
        }

        return new ConnectionPool($driver, $options, $poolOptions, $app->getLoop());
    }

    /**
     * @param array<int|string, mixed> $config
     */
    private static function buildPoolOptions(array $config): PoolOptions
    {
        $defaults = new PoolOptions();

        $maxConnections = self::intOption($config, ['max_connections', 'maxConnections'], $defaults->maxConnections);
        $minConnections = self::intOption($config, ['min_connections', 'minConnections'], $defaults->minConnections);
        $maxIdle = self::intOption($config, ['max_idle', 'maxIdle'], $defaults->maxIdle);
        $idleTimeout = self::floatOption($config, ['idle_timeout', 'idleTimeout'], $defaults->idleTimeout);
        $maxLifetime = self::floatOption($config, ['max_lifetime', 'maxLifetime'], $defaults->maxLifetime);
        $acquireTimeout = self::floatOption($config, ['acquire_timeout', 'acquireTimeout'], $defaults->acquireTimeout);

        return new PoolOptions(
            maxConnections: $maxConnections,
            minConnections: $minConnections,
            maxIdle: $maxIdle,
            idleTimeout: $idleTimeout,
            maxLifetime: $maxLifetime,
            acquireTimeout: $acquireTimeout,
        );
    }

    /**
     * @param array<int|string, mixed> $config
     * @param list<string> $keys
     */
    private static function intOption(array $config, array $keys, int $default): int
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $config)) {
                continue;
            }

            $value = $config[$key];

            if (!is_int($value) && !is_numeric($value)) {
                throw new OrmException("Pool option '$key' must be an integer");
            }

            return (int) $value;
        }

        return $default;
    }

    /**
     * @param array<int|string, mixed> $config
     * @param list<string> $keys
     */
    private static function floatOption(array $config, array $keys, float $default): float
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $config)) {
                continue;
            }

            $value = $config[$key];

            if (!is_int($value) && !is_float($value) && !is_numeric($value)) {
                throw new OrmException("Pool option '$key' must be numeric");
            }

            return (float) $value;
        }

        return $default;
    }

    private static function driverClass(string $driver): ?string
    {
        return self::DRIVER_CLASSES[strtolower($driver)] ?? self::DRIVER_CLASSES[$driver] ?? null;
    }
}
