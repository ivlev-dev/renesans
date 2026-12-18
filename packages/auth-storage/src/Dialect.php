<?php

declare(strict_types=1);

namespace Renesans\AuthStorage;

use InvalidArgumentException;

final class Dialect
{
    private function __construct()
    {
    }

    public static function normalizeDriver(string $driver): string
    {
        $lower = strtolower(trim($driver));

        return match ($lower) {
            'postgres', 'postgresql', 'pgsql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => throw new InvalidArgumentException(sprintf('Unsupported auth storage database driver "%s".', $driver)),
        };
    }

    public static function quoteIdentifier(string $identifier, string $driver): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL identifier "%s".', $identifier));
        }

        if ($driver === 'mysql') {
            return '`' . $identifier . '`';
        }

        return '"' . $identifier . '"';
    }
}
