<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Orm\Internal\SqlHelper;
use Throwable;

final class MigrationLock implements MigrationLockInterface
{
    /** @var array<string, true> */
    private array $held = [];

    /** @var array<string, resource> */
    private array $handles = [];

    public function __construct(
        private readonly ?string $lockDirectory = null,
    ) {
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

            try {
                $connection->query('SELECT pg_advisory_lock(?)', [$intKey]);
            } catch (Throwable $error) {
                throw new MigrationException(
                    sprintf("Failed to acquire PostgreSQL migration lock '%s': %s", $key, $error->getMessage()),
                    0,
                    $error,
                );
            }

            $this->held[$key] = true;

            return;
        }

        if ($driver === 'mysql') {
            try {
                $result = $connection->query('SELECT GET_LOCK(?, 30) AS lock_result', [$key])->scalar();
            } catch (Throwable $error) {
                throw new MigrationException(
                    sprintf("Failed to acquire MySQL migration lock '%s': %s", $key, $error->getMessage()),
                    0,
                    $error,
                );
            }

            if (!($result === 1 || $result === '1' || $result === true)) {
                throw new MigrationException(sprintf("Failed to acquire MySQL migration lock '%s'", $key));
            }

            $this->held[$key] = true;

            return;
        }

        $directory = rtrim($this->lockDirectory ?? sys_get_temp_dir(), '/\\');

        if (!is_dir($directory)) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new MigrationException(sprintf("Unable to create migration lock directory '%s'", $directory));
            }
        }

        $file = $directory . '/renesans-migrations-' . sha1($key) . '.lock';
        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @fopen($file, 'c');

        if ($handle === false) {
            throw new MigrationException(sprintf("Unable to open migration lock file '%s'", $file));
        }

        // Lock file race is possible; failure is handled via return value.
        if (!@flock($handle, \LOCK_EX)) {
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

        if ($driver === 'pgsql') {
            $intKey = $this->postgresKey($key);

            try {
                $connection->query('SELECT pg_advisory_unlock(?)', [$intKey]);
            } catch (Throwable $error) {
                throw new MigrationException(
                    sprintf("Failed to release PostgreSQL migration lock '%s': %s", $key, $error->getMessage()),
                    0,
                    $error,
                );
            }

            unset($this->held[$key]);

            return;
        }

        if ($driver === 'mysql') {
            try {
                $connection->query('SELECT RELEASE_LOCK(?)', [$key]);
            } catch (Throwable $error) {
                throw new MigrationException(
                    sprintf("Failed to release MySQL migration lock '%s': %s", $key, $error->getMessage()),
                    0,
                    $error,
                );
            }

            unset($this->held[$key]);

            return;
        }

        $handle = $this->handles[$key] ?? null;

        // Lock file race is possible; failure is handled via return value.
        if (is_resource($handle)) {
            @flock($handle, \LOCK_UN);
            fclose($handle);
        }

        unset($this->handles[$key], $this->held[$key]);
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
