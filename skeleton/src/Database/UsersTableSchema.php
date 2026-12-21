<?php

declare(strict_types=1);

namespace App\Database;

use InvalidArgumentException;
use Renesans\AuthStorage\Dialect;

final class UsersTableSchema
{
    private const string TABLE = 'users';

    /**
     * @return list<string>
     */
    public function upSql(string $driver): array
    {
        $driver = Dialect::normalizeDriver($driver);
        $table = Dialect::quoteIdentifier(self::TABLE, $driver);
        $column = static fn (string $name): string => Dialect::quoteIdentifier($name, $driver);
        $rolesDefault = "'[\"user\"]'";
        $permissionsDefault = "'[\"profile.view\",\"api-tokens.manage\"]'";

        [$idSql, $rolesSql, $permissionsSql, $verifiedAtSql, $createdAtSql, $extra] = match ($driver) {
            'sqlite' => [
                $column('id') . ' INTEGER PRIMARY KEY AUTOINCREMENT',
                $column('roles') . ' TEXT NOT NULL DEFAULT ' . $rolesDefault,
                $column('permissions') . ' TEXT NOT NULL DEFAULT ' . $permissionsDefault,
                $column('email_verified_at') . ' TEXT DEFAULT NULL',
                $column('created_at') . ' TEXT DEFAULT NULL',
                [],
            ],
            'pgsql' => [
                $column('id') . ' SERIAL PRIMARY KEY',
                $column('roles') . ' JSON NOT NULL DEFAULT ' . $rolesDefault . '::json',
                $column('permissions') . ' JSON NOT NULL DEFAULT ' . $permissionsDefault . '::json',
                $column('email_verified_at') . ' TIMESTAMP DEFAULT NULL',
                $column('created_at') . ' TIMESTAMP DEFAULT NULL',
                [],
            ],
            'mysql' => [
                $column('id') . ' INT AUTO_INCREMENT PRIMARY KEY',
                $column('roles') . " JSON NOT NULL DEFAULT (JSON_ARRAY('user'))",
                $column('permissions') . " JSON NOT NULL DEFAULT (JSON_ARRAY('profile.view','api-tokens.manage'))",
                $column('email_verified_at') . ' DATETIME DEFAULT NULL',
                $column('created_at') . ' DATETIME DEFAULT NULL',
                [
                    'UNIQUE KEY ' . Dialect::quoteIdentifier('users_email_unique', $driver)
                        . ' (' . $column('email') . ')',
                ],
            ],
            default => throw new InvalidArgumentException(sprintf('Unsupported database driver "%s".', $driver)),
        };

        $lines = [
            $idSql,
            $column('name') . ' VARCHAR(100) NOT NULL',
            $column('email') . ' VARCHAR(150) DEFAULT NULL',
            $column('password_hash') . ' VARCHAR(255) DEFAULT NULL',
            $rolesSql,
            $permissionsSql,
            $verifiedAtSql,
            $createdAtSql,
            ...$extra,
        ];

        $statements = [
            'CREATE TABLE IF NOT EXISTS ' . $table . " (\n  " . implode(",\n  ", $lines) . "\n)",
        ];

        if ($driver === 'mysql') {
            return $statements;
        }

        $statements[] = 'CREATE UNIQUE INDEX IF NOT EXISTS '
            . Dialect::quoteIdentifier('users_email_unique', $driver)
            . ' ON ' . $table . ' (' . $column('email') . ')';

        return $statements;
    }

    /**
     * @return list<string>
     */
    public function downSql(string $driver): array
    {
        $driver = Dialect::normalizeDriver($driver);

        return [
            'DROP TABLE IF EXISTS ' . Dialect::quoteIdentifier(self::TABLE, $driver),
        ];
    }
}
