<?php

declare(strict_types=1);

namespace Renesans\Bindings\Migrations;

use Renesans\Migrations\MigrationLoader;
use Renesans\Migrations\MigrationLock;
use Renesans\Migrations\MigrationLockInterface;
use Renesans\Migrations\MigrationRepository;
use Renesans\Migrations\Migrator;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Database\ConnectionInterface;
use Renesans\Bindings\Migrations\Command\MakeMigrationCommand;
use Renesans\Bindings\Migrations\Command\MakeSeederCommand;
use Renesans\Bindings\Migrations\Command\MigrateCommand;
use Renesans\Bindings\Migrations\Command\MigrateDiffCommand;
use Renesans\Bindings\Migrations\Command\MigrateFreshCommand;
use Renesans\Bindings\Migrations\Command\MigrateInstallCommand;
use Renesans\Bindings\Migrations\Command\MigrateRefreshCommand;
use Renesans\Bindings\Migrations\Command\MigrateResetCommand;
use Renesans\Bindings\Migrations\Command\MigrateRollbackCommand;
use Renesans\Bindings\Migrations\Command\MigrateSeedCommand;
use Renesans\Bindings\Migrations\Command\MigrateStatusCommand;
use Renesans\Bindings\Migrations\Command\SeedCommand;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\Seeder\DatabaseSeeder;
use Renesans\Migrations\Seeder\SeederInterface;
use Renesans\Migrations\Seeder\SeederRegistry;
use Renesans\Migrations\Seeder\SeederRunner;
use Throwable;

final class MigrationServiceProvider implements ServiceProviderInterface
{
    /** @var list<class-string> */
    private const COMMANDS = [
        MigrateCommand::class,
        MigrateRollbackCommand::class,
        MigrateStatusCommand::class,
        MigrateInstallCommand::class,
        MigrateFreshCommand::class,
        MigrateResetCommand::class,
        MigrateRefreshCommand::class,
        MigrateDiffCommand::class,
        MakeMigrationCommand::class,
        MakeSeederCommand::class,
        SeedCommand::class,
        MigrateSeedCommand::class,
    ];

    public function register(Application $app): void
    {
        $paths = $this->resolvePaths($app);
        $seederClasses = $this->resolveSeederClasses($app);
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

        $container->singleton(MigrationLock::class, static fn (): MigrationLock => new MigrationLock());
        $container->singleton(MigrationLockInterface::class, static function () use ($container): MigrationLockInterface {
            $lock = $container->get(MigrationLock::class);

            if (!$lock instanceof MigrationLockInterface) {
                throw new MigrationException('Migration lock service is invalid');
            }

            return $lock;
        });

        $container->singleton(MigrationLoader::class, static fn (): MigrationLoader => new MigrationLoader($paths));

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

        $container->singleton(SeederRegistry::class, static function () use ($container, $seederClasses): SeederRegistry {
            $registry = new SeederRegistry(static function (string $class) use ($container): SeederInterface {
                try {
                    $instance = $container->get($class);
                } catch (Throwable $error) {
                    throw new MigrationException(
                        sprintf("Failed to resolve seeder '%s': %s", $class, $error->getMessage()),
                        0,
                        $error,
                    );
                }

                if (!$instance instanceof SeederInterface) {
                    throw new MigrationException(
                        sprintf("Seeder '%s' must implement %s", $class, SeederInterface::class),
                    );
                }

                return $instance;
            });

            foreach ($seederClasses as $class) {
                $registry->add($class);
            }

            return $registry;
        });

        $container->singleton(SeederRunner::class, static function () use ($container): SeederRunner {
            $registry = $container->get(SeederRegistry::class);

            if (!$registry instanceof SeederRegistry) {
                throw new MigrationException('SeederRegistry service is invalid');
            }

            return new SeederRunner($registry);
        });

        self::registerConsoleCommands($app, self::COMMANDS);
    }

    public function boot(Application $app): void
    {
    }

    /**
     * @return list<class-string<SeederInterface>>
     */
    private function resolveSeederClasses(Application $app): array
    {
        $configured = $app->config('seeders.classes');

        if ($configured === null) {
            return [DatabaseSeeder::class];
        }

        if (is_string($configured)) {
            $configured = [$configured];
        }

        if (!is_array($configured)) {
            throw new MigrationException("Configuration 'seeders.classes' must be a string, array or null");
        }

        $classes = [];

        foreach ($configured as $class) {
            if (!is_string($class) || trim($class) === '') {
                throw new MigrationException("Configuration 'seeders.classes' must contain non-empty strings");
            }

            $normalized = ltrim(trim($class), '\\');

            if (!class_exists($normalized)) {
                throw new MigrationException(sprintf("Seeder class '%s' not found", $normalized));
            }

            if (!is_subclass_of($normalized, SeederInterface::class)) {
                throw new MigrationException(
                    sprintf("Seeder '%s' must implement %s", $normalized, SeederInterface::class),
                );
            }

            /** @var class-string<SeederInterface> $normalized */
            $classes[] = $normalized;
        }

        return $classes;
    }

    /**
     * @param list<class-string> $commands
     */
    private static function registerConsoleCommands(Application $app, array $commands): void
    {
        $config = $app->getConfig();
        $console = $config->get('console');

        if ($console === null) {
            $console = [];
        }

        if (!is_array($console)) {
            return;
        }

        $configured = $console['commands'] ?? [];

        if (!is_array($configured)) {
            return;
        }

        foreach ($commands as $commandClass) {
            $present = false;

            foreach ($configured as $entry) {
                if ($entry === $commandClass || (is_object($entry) && $entry instanceof $commandClass)) {
                    $present = true;
                    break;
                }
            }

            if (!$present) {
                $configured[] = $commandClass;
            }
        }

        $console['commands'] = $configured;
        $config->set('console', $console);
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
