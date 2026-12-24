<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\AbstractMigration;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\MigrationInterface;
use Renesans\Migrations\MigrationLockInterface;

final class ClassStringMigration extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'class string migration';
    }

    public function upSql(): array
    {
        return ['SELECT 1'];
    }

    public function downSql(): array
    {
        return ['SELECT 1'];
    }
}

final class CustomMigration implements MigrationInterface
{
    public function up(ConnectionInterface $connection): void
    {
        $connection->execute('SELECT 1');
    }

    public function down(ConnectionInterface $connection): void
    {
        $connection->execute('SELECT 1');
    }
}

final class SpyLock implements \Renesans\Migrations\MigrationLockInterface
{
    /** @var list<string> */
    public array $events = [];

    public function acquire(ConnectionInterface $connection, string $key): void
    {
        $this->events[] = 'acquire:' . $key;
    }

    public function release(ConnectionInterface $connection, string $key): void
    {
        $this->events[] = 'release:' . $key;
    }
}

final class HookedLock implements MigrationLockInterface
{
    /** @var list<string> */
    public array $events = [];

    /** @var list<callable(string): void> */
    public array $onAcquire = [];

    public function acquire(ConnectionInterface $connection, string $key): void
    {
        $this->events[] = 'acquire:' . $key;

        foreach ($this->onAcquire as $hook) {
            $hook($key);
        }
    }

    public function release(ConnectionInterface $connection, string $key): void
    {
        $this->events[] = 'release:' . $key;
    }
}

final class UnavailableLock implements MigrationLockInterface
{
    public function acquire(ConnectionInterface $connection, string $key): void
    {
        throw new MigrationException(sprintf("Migration lock '%s' is busy", $key));
    }

    public function release(ConnectionInterface $connection, string $key): void
    {
    }
}

final class RacingFirstMigration implements MigrationInterface
{
    /** @var (\Closure(ConnectionInterface): void)|null */
    public static ?\Closure $raceHook = null;

    public function up(ConnectionInterface $connection): void
    {
        $hook = self::$raceHook;

        if ($hook !== null) {
            $hook($connection);
        }

        $connection->execute("INSERT INTO race_log (marker) VALUES ('001')");
    }

    public function down(ConnectionInterface $connection): void
    {
        $connection->execute("DELETE FROM race_log WHERE marker = '001'");
    }
}

final class UnsupportedConnection implements ConnectionInterface
{
    public function query(string $sql, array $params = []): \Renesans\Database\Result
    {
        throw new \RuntimeException('Not supported');
    }

    public function execute(string $sql, array $params = []): \Renesans\Database\Result
    {
        throw new \RuntimeException('Not supported');
    }

    public function transaction(callable $callback): mixed
    {
        throw new \RuntimeException('Not supported');
    }

    public function beginTransaction(): void
    {
        throw new \RuntimeException('Not supported');
    }

    public function commit(): void
    {
        throw new \RuntimeException('Not supported');
    }

    public function rollBack(): void
    {
        throw new \RuntimeException('Not supported');
    }

    public function inTransaction(): bool
    {
        return false;
    }

    public function lastInsertId(): ?string
    {
        return null;
    }

    public function isClosed(): bool
    {
        return false;
    }

    public function close(): void
    {
    }

    public function getDriverName(): string
    {
        return 'oracle';
    }
}
