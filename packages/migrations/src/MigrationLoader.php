<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Migrations\Exception\MigrationException;
use Throwable;

final class MigrationLoader
{
    private const VERSION_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]*$/';

    private const MAX_FILE_SIZE = 1_048_576;

    /** @var list<string> */
    private readonly array $paths;

    /**
     * @param array<array-key, mixed> $paths
     */
    public function __construct(array $paths = [])
    {
        $normalized = [];

        foreach ($paths as $path) {
            if (!is_string($path) || trim($path) === '') {
                throw new MigrationException('Migration paths must be non-empty strings');
            }

            if (!file_exists($path)) {
                throw new MigrationException(sprintf("Migration path '%s' does not exist", $path));
            }

            $normalized[] = $path;
        }

        $this->paths = $normalized;
    }

    /**
     * @return array<string, MigrationInterface>
     */
    public function load(): array
    {
        $migrations = [];

        foreach ($this->paths as $path) {
            if (is_dir($path)) {
                $directory = realpath($path);

                if ($directory === false) {
                    throw new MigrationException(sprintf("Unable to resolve migration directory '%s'", $path));
                }

                $files = glob(rtrim($path, '/\\') . '/*.php');

                if ($files === false) {
                    throw new MigrationException(sprintf("Unable to read migration directory '%s'", $path));
                }

                sort($files, \SORT_STRING);

                foreach ($files as $file) {
                    if (is_link($file)) {
                        throw new MigrationException(sprintf("Migration file '%s' must not be a symbolic link", $file));
                    }

                    if (!is_file($file)) {
                        continue;
                    }

                    $real = realpath($file);

                    if ($real === false || !str_starts_with($real, rtrim($directory, '/\\') . DIRECTORY_SEPARATOR)) {
                        throw new MigrationException(sprintf("Migration file '%s' is outside the migration directory", $file));
                    }

                    $this->loadFile($real, $migrations);
                }

                continue;
            }

            if (is_link($path)) {
                throw new MigrationException(sprintf("Migration file '%s' must not be a symbolic link", $path));
            }

            if (is_file($path)) {
                $this->loadFile($path, $migrations);
                continue;
            }

            throw new MigrationException(sprintf("Migration path '%s' is not readable", $path));
        }

        ksort($migrations, \SORT_STRING);

        return $migrations;
    }

    /**
     * @param array<string, MigrationInterface> $migrations
     */
    private function loadFile(string $file, array &$migrations): void
    {
        $size = self::quietIntOrFalse(fn (): int|false => filesize($file));

        if ($size !== false && $size > self::MAX_FILE_SIZE) {
            throw new MigrationException(sprintf("Migration file '%s' exceeds maximum size", $file));
        }

        $version = pathinfo($file, \PATHINFO_FILENAME);

        if (preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new MigrationException(sprintf("Invalid migration version '%s' in file '%s'", $version, $file));
        }

        if (isset($migrations[$version])) {
            throw new MigrationException(sprintf("Duplicate migration version '%s'", $version));
        }

        $result = (static function (string $__file): mixed {
            return require $__file;
        })($file);

        if (is_string($result)) {
            if (!class_exists($result) || !is_subclass_of($result, MigrationInterface::class)) {
                throw new MigrationException(
                    sprintf("Migration file '%s' returned class '%s' that does not implement %s", $file, $result, MigrationInterface::class),
                );
            }

            try {
                $result = new $result();
            } catch (Throwable $error) {
                throw new MigrationException(
                    sprintf("Unable to instantiate migration class '%s' from file '%s': %s", $result, $file, $error->getMessage()),
                    0,
                    $error,
                );
            }
        }

        if (!$result instanceof MigrationInterface) {
            throw new MigrationException(
                sprintf("Migration file '%s' must return a %s instance or class name", $file, MigrationInterface::class),
            );
        }

        $migrations[$version] = $result;
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_int($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
