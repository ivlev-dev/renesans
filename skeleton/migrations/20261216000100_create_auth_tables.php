<?php

declare(strict_types=1);

use Renesans\AuthStorage\AuthSchema;
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\AbstractMigration;

return new class extends AbstractMigration {
    private const string TABLE_PREFIX = 'app_';

    public function getDescription(): string
    {
        return 'Create auth storage tables';
    }

    public function up(ConnectionInterface $connection): void
    {
        (new AuthSchema(self::TABLE_PREFIX))->create($connection);
    }

    public function down(ConnectionInterface $connection): void
    {
        (new AuthSchema(self::TABLE_PREFIX))->drop($connection);
    }

    public function upSql(): array
    {
        return (new AuthSchema(self::TABLE_PREFIX))->statements('sqlite');
    }

    public function downSql(): array
    {
        return (new AuthSchema(self::TABLE_PREFIX))->dropSql('sqlite');
    }
};
