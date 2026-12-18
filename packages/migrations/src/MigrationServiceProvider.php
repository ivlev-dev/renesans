<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\Exception\MigrationException;
use Throwable;

final class MigrationServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $paths = $this->resolvePaths($app);
        $table = $app->config('migrations.table', 'migrations');

        if (!is_string($table) || trim($table) === '') {
            throw new MigrationException("Configuration 'migrations.table' must be a non-empty string");
        }

        $lockKey = $app->config('migrations.lock_key', 'renesans_migrations');

        if ($lockKey !== null && !is_string($lockKey)) {
            throw new MigrationException("Configuration 'migrations.lock_key' must be a string or null");
        }

        $container = $app->getContainer();

        $resolveConnection = static function () use ($app): ConnectionInterface {
            if (!$app->has(ConnectionInterface::class)) {
                throw new MigrationException(
                    'Database connection service is not registered in the container: ' . ConnectionInterface::class,
                );
            }

            try {
                $connection = $app->get(ConnectionInterface::class);
            } catch (Throwable $error) {
                throw new MigrationException(
                    'Failed to resolve database connection: ' . $error->getMessage(),
                    0,
                    $error,
                );
            }

            if (!$connection instanceof ConnectionInterface) {
                throw new MigrationException(
                    'Resolved database connection must implement ' . ConnectionInterface::class,
                );
            }

            return $connection;
        };

        $container->singleton(MigrationRepository::class, static function () use ($resolveConnection, $table): MigrationRepository {
            return new MigrationRepository($resolveConnection(), $table);
        });

        $container->singleton(MigrationLock::class, static fn(): MigrationLock => new MigrationLock());
        $container->singleton(MigrationLockInterface::class, static function () use ($container): MigrationLockInterface {
            $lock = $container->get(MigrationLock::class);

            if (!$lock instanceof MigrationLockInterface) {
                throw new MigrationException('Migration lock service is invalid');
            }

            return $lock;
        });

        $container->singleton(MigrationLoader::class, static fn(): MigrationLoader => new MigrationLoader($paths));

        $container->singleton(Migrator::class, static function () use (
            $resolveConnection,
            $container,
            $lockKey,
        ): Migrator {
            $connection = $resolveConnection();
            $loader = $container->get(MigrationLoader::class);
            $repository = $container->get(MigrationRepository::class);
            $lock = $container->get(MigrationLockInterface::class);

            if (!$loader instanceof MigrationLoader) {
                throw new MigrationException('Migration loader service is invalid');
            }

            if (!$repository instanceof MigrationRepository) {
                throw new MigrationException('Migration repository service is invalid');
            }

            if (!$lock instanceof MigrationLockInterface) {
                throw new MigrationException('Migration lock service is invalid');
            }

            return new Migrator($connection, $loader, $repository, $lock, $lockKey);
        });
    }

    public function boot(Application $app): void
    {
    }

    /**
     * @return list<string>
     */
    private function resolvePaths(Application $app): array
    {
        $configured = $app->config('migrations.paths');

        if ($configured === null) {
            $default = $app->basePath('migrations');

            return is_dir($default) ? [$default] : [];
        }

        if (is_string($configured)) {
            if (trim($configured) === '') {
                throw new MigrationException("Configuration 'migrations.paths' must not be an empty string");
            }

            return [$configured];
        }

        if (!is_array($configured)) {
            throw new MigrationException("Configuration 'migrations.paths' must be a string, array or null");
        }

        $paths = [];

        foreach ($configured as $path) {
            if (!is_string($path) || trim($path) === '') {
                throw new MigrationException("Configuration 'migrations.paths' must contain non-empty strings");
            }

            $paths[] = $path;
        }

        return $paths;
    }
}
