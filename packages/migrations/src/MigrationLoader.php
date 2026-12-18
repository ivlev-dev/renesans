<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Migrations\Exception\MigrationException;
use Throwable;

final class MigrationLoader
{
    private const VERSION_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]*$/';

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
                $files = glob(rtrim($path, '/\\') . '/*.php');

                if ($files === false) {
                    throw new MigrationException(sprintf("Unable to read migration directory '%s'", $path));
                }

                sort($files, \SORT_STRING);

                foreach ($files as $file) {
                    if (!is_file($file)) {
                        continue;
                    }

                    $this->loadFile($file, $migrations);
                }

                continue;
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
}
