<?php

declare(strict_types=1);

use Renesans\Auth\Rbac\RbacSchema;
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\AbstractMigration;

return new class extends AbstractMigration {
    private const string TABLE_PREFIX = 'app_';

    public function getDescription(): string
    {
        return 'Create RBAC tables';
    }

    public function up(ConnectionInterface $connection): void
    {
        foreach ((new RbacSchema(self::TABLE_PREFIX))->upSql($connection->getDriverName()) as $statement) {
            $connection->execute($statement);
        }
    }

    public function down(ConnectionInterface $connection): void
    {
        foreach ((new RbacSchema(self::TABLE_PREFIX))->downSql($connection->getDriverName()) as $statement) {
            $connection->execute($statement);
        }
    }

    public function upSql(): array
    {
        return (new RbacSchema(self::TABLE_PREFIX))->upSql('sqlite');
    }

    public function downSql(): array
    {
        return (new RbacSchema(self::TABLE_PREFIX))->downSql('sqlite');
    }
};
