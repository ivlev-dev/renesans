<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\Exception\MigrationException;

abstract class AbstractMigration implements MigrationInterface
{
    /**
     * @return list<string>
     */
    public function upSql(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    public function downSql(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return '';
    }

    public function up(ConnectionInterface $connection): void
    {
        $this->executeSql($connection, $this->upSql());
    }

    public function down(ConnectionInterface $connection): void
    {
        $this->executeSql($connection, $this->downSql());
    }

    /**
     * @param array<mixed> $statements
     */
    private function executeSql(ConnectionInterface $connection, array $statements): void
    {
        foreach ($statements as $statement) {
            if (!is_string($statement) || trim($statement) === '') {
                throw new MigrationException('Migration SQL statements must be non-empty strings');
            }

            $connection->execute($statement);
        }
    }
}
