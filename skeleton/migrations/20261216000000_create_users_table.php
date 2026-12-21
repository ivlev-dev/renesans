<?php

declare(strict_types=1);

use App\Database\UsersTableSchema;
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\AbstractMigration;

return new class extends AbstractMigration {
    public function getDescription(): string
    {
        return 'Create users table';
    }

    public function up(ConnectionInterface $connection): void
    {
        foreach ((new UsersTableSchema())->upSql($connection->getDriverName()) as $statement) {
            $connection->execute($statement);
        }
    }

    public function down(ConnectionInterface $connection): void
    {
        foreach ((new UsersTableSchema())->downSql($connection->getDriverName()) as $statement) {
            $connection->execute($statement);
        }
    }

    public function upSql(): array
    {
        return (new UsersTableSchema())->upSql('sqlite');
    }

    public function downSql(): array
    {
        return (new UsersTableSchema())->downSql('sqlite');
    }
};
