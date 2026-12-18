<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\AbstractMigration;
use Renesans\Migrations\MigrationInterface;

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
