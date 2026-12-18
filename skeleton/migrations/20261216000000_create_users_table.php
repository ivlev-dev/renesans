<?php

declare(strict_types=1);

use Renesans\Migrations\AbstractMigration;

return new class extends AbstractMigration {
    public function getDescription(): string
    {
        return 'Create users table';
    }

    public function upSql(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS "users" ('
            . '"id" INTEGER PRIMARY KEY AUTOINCREMENT, '
            . '"name" VARCHAR(100) NOT NULL, '
            . '"email" VARCHAR(150) DEFAULT NULL, '
            . '"password_hash" VARCHAR(255) DEFAULT NULL, '
            . '"roles" TEXT NOT NULL DEFAULT \'["user"]\', '
            . '"permissions" TEXT NOT NULL DEFAULT \'["profile.view","api-tokens.manage"]\', '
            . '"email_verified_at" TEXT DEFAULT NULL, '
            . '"created_at" TEXT DEFAULT NULL)',
            'CREATE UNIQUE INDEX IF NOT EXISTS "users_email_unique" ON "users" ("email")',
        ];
    }

    public function downSql(): array
    {
        return [
            'DROP TABLE IF EXISTS "users"',
        ];
    }
};
