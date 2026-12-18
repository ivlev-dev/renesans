<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

final class SqlHelper
{
    public static function quoteIdentifier(string $name, string $driver): string
    {
        $parts = explode('.', $name);
        $quoted = [];

        foreach ($parts as $part) {
            if ($part === '*') {
                $quoted[] = '*';
                continue;
            }

            if ($driver === 'mysql') {
                $quoted[] = '`' . str_replace('`', '``', $part) . '`';
            } else {
                $quoted[] = '"' . str_replace('"', '""', $part) . '"';
            }
        }

        return implode('.', $quoted);
    }

    public static function quoteTable(string $table, string $driver): string
    {
        return self::quoteIdentifier($table, $driver);
    }

    public static function quoteColumn(string $column, string $driver): string
    {
        return self::quoteIdentifier($column, $driver);
    }

    public static function normalizeDriver(string $driver): string
    {
        $lower = strtolower($driver);

        return match ($lower) {
            'postgres', 'postgresql', 'pgsql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => $lower,
        };
    }
}
