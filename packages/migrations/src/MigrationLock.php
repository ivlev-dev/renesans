<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionPool;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Orm\Internal\SqlHelper;
use Throwable;

final class MigrationLock implements MigrationLockInterface
{
    /** @var array<string, true> */
    private array $held = [];

    /** @var array<string, bool> */
    private array $pinned = [];

    /** @var array<string, resource> */
    private array $handles = [];

    public function __construct(
        private readonly ?string $lockDirectory = null,
        private readonly float $fileLockTimeout = 30.0,
    ) {
        if (!is_finite($this->fileLockTimeout) || $this->fileLockTimeout < 0.0) {
            throw new MigrationException('Migration file lock timeout must be a finite non-negative number');
        }
    }

    public function acquire(ConnectionInterface $connection, string $key): void
    {
        if ($key === '') {
            throw new MigrationException('Migration lock key must not be empty');
        }

        if (isset($this->held[$key])) {
            return;
        }

        $driver = SqlHelper::normalizeDriver($connection->getDriverName());

        if ($driver === 'pgsql') {
            $intKey = $this->postgresKey($key);
            $pinned = false;

            try {
                $pinned = $this->pinConnection($connection);
                $connection->query('SELECT pg_advisory_lock(?)', [$intKey]);
            } catch (Throwable $error) {
                $this->unpinConnection($connection, $pinned);

                throw new MigrationException(
                    sprintf("Failed to acquire PostgreSQL migration lock '%s': %s", $key, $error->getMessage()),
                    0,
                    $error,
                );
            }

            $this->pinned[$key] = $pinned;
            $this->held[$key] = true;

            return;
        }

        if ($driver === 'mysql') {
            $pinned = false;

            try {
                $pinned = $this->pinConnection($connection);
                $result = $connection->query('SELECT GET_LOCK(?, 30) AS lock_result', [$key])->scalar();
            } catch (Throwable $error) {
                $this->unpinConnection($connection, $pinned);

                throw new MigrationException(
                    sprintf("Failed to acquire MySQL migration lock '%s': %s", $key, $error->getMessage()),
                    0,
                    $error,
                );
            }

            if (!self::lockSucceeded($result)) {
                $this->unpinConnection($connection, $pinned);

                throw new MigrationException(sprintf("Failed to acquire MySQL migration lock '%s'", $key));
            }

            $this->pinned[$key] = $pinned;
            $this->held[$key] = true;

            return;
        }

        $defaultDirectory = rtrim(sys_get_temp_dir(), '/\\') . '/renesans-migrations-locks';
        $directory = rtrim($this->lockDirectory ?? $defaultDirectory, '/\\');

        if (is_link($directory)) {
            throw new MigrationException(sprintf("Migration lock directory '%s' must not be a symbolic link", $directory));
        }

        if (!is_dir($directory)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new MigrationException(sprintf("Unable to create migration lock directory '%s'", $directory));
            }
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        @chmod($directory, 0700);
        $file = $directory . '/renesans-migrations-' . sha1($key) . '.lock';

        if (is_link($file)) {
            throw new MigrationException(sprintf("Migration lock file '%s' must not be a symbolic link", $file));
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @fopen($file, 'c');

        if ($handle === false) {
            throw new MigrationException(sprintf("Unable to open migration lock file '%s'", $file));
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        @chmod($file, 0600);
        $deadline = hrtime(true) + (int) ($this->fileLockTimeout * 1_000_000_000);
        $acquired = false;

        while (true) {
            // Lock file race is possible; failure is handled via return value.
            if (@flock($handle, \LOCK_EX | \LOCK_NB)) {
                $acquired = true;
                break;
            }

            if (hrtime(true) >= $deadline) {
                break;
            }

            usleep(10_000);
        }

        if (!$acquired) {
            fclose($handle);

            throw new MigrationException(sprintf("Unable to acquire migration lock file '%s'", $file));
        }

        $this->handles[$key] = $handle;
        $this->held[$key] = true;
    }

    public function release(ConnectionInterface $connection, string $key): void
    {
        if (!isset($this->held[$key])) {
            return;
        }

        $driver = SqlHelper::normalizeDriver($connection->getDriverName());
        $pinned = $this->pinned[$key] ?? false;

        if ($driver === 'pgsql') {
            $intKey = $this->postgresKey($key);
            $result = null;
            $failure = null;

            try {
                $result = $connection->query('SELECT pg_advisory_unlock(?)', [$intKey])->scalar();
            } catch (Throwable $error) {
                $failure = $error;
            }

            $this->unpinConnection($connection, $pinned);
            unset($this->pinned[$key], $this->held[$key]);

            if ($failure !== null) {
                throw new MigrationException(
                    sprintf("Failed to release PostgreSQL migration lock '%s': %s", $key, $failure->getMessage()),
                    0,
                    $failure,
                );
            }

            if (!self::lockSucceeded($result)) {
                throw new MigrationException(sprintf("Failed to release PostgreSQL migration lock '%s'", $key));
            }

            return;
        }

        if ($driver === 'mysql') {
            $result = null;
            $failure = null;

            try {
                $result = $connection->query('SELECT RELEASE_LOCK(?)', [$key])->scalar();
            } catch (Throwable $error) {
                $failure = $error;
            }

            $this->unpinConnection($connection, $pinned);
            unset($this->pinned[$key], $this->held[$key]);

            if ($failure !== null) {
                throw new MigrationException(
                    sprintf("Failed to release MySQL migration lock '%s': %s", $key, $failure->getMessage()),
                    0,
                    $failure,
                );
            }

            if (!self::lockSucceeded($result)) {
                throw new MigrationException(sprintf("Failed to release MySQL migration lock '%s'", $key));
            }

            return;
        }

        $handle = $this->handles[$key] ?? null;

        // Lock file race is possible; failure is handled via return value.
        if (is_resource($handle)) {
            @flock($handle, \LOCK_UN);
            fclose($handle);
        }

        unset($this->handles[$key], $this->held[$key], $this->pinned[$key]);
    }

    private function pinConnection(ConnectionInterface $connection): bool
    {
        if (!$connection instanceof ConnectionPool) {
            return false;
        }

        $connection->pin();

        return true;
    }

    private function unpinConnection(ConnectionInterface $connection, bool $pinned): void
    {
        if ($pinned && $connection instanceof ConnectionPool) {
            $connection->unpin();
        }
    }

    private static function lockSucceeded(mixed $result): bool
    {
        return $result === true || $result === 1 || $result === '1' || $result === 't' || $result === 'true';
    }

    private function postgresKey(string $key): int
    {
        $hash = hash('sha256', $key, true);
        $unpacked = unpack('N', substr($hash, 0, 4));

        if (!is_array($unpacked) || !isset($unpacked[1])) {
            throw new MigrationException('Unable to derive PostgreSQL advisory lock key');
        }

        $value = (int) $unpacked[1];

        if ($value > 0x7fffffff) {
            $value -= 0x100000000;
        }

        return $value;
    }
}
