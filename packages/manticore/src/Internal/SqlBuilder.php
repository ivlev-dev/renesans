<?php

declare(strict_types=1);

namespace Renesans\Manticore\Internal;

use Renesans\Manticore\Exception\ManticoreException;

final class SqlBuilder
{
    private const COLUMN_DEFINITION_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\s+[A-Za-z_][A-Za-z0-9_]*)+$/';

    private const COLUMN_TYPE_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\s+[A-Za-z_][A-Za-z0-9_]*)*$/';

    private const OPTION_PATTERN = "/^[A-Za-z_][A-Za-z0-9_]*(?:=(?:'(?:[^'\\\\\r\n\x00-\x1F\x7F]|\\\\.)*'|[A-Za-z0-9_.+-]+))?$/D";

    public static function assertIdentifier(string $identifier, string $kind = 'identifier'): void
    {
        if ($identifier === '') {
            throw new ManticoreException('Invalid ' . $kind . ' identifier: ' . $identifier);
        }

        if (strspn($identifier[0], 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_') !== 1) {
            throw new ManticoreException('Invalid ' . $kind . ' identifier: ' . $identifier);
        }

        if (strspn($identifier, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_') !== strlen($identifier)) {
            throw new ManticoreException('Invalid ' . $kind . ' identifier: ' . $identifier);
        }
    }

    /**
     * @param array<int|string, string> $columns
     * @param array<int|string, string|int|float|bool> $options
     */
    public static function createTable(string $table, array $columns, array $options = []): string
    {
        self::assertIdentifier($table, 'table');

        if ($columns === []) {
            throw new ManticoreException('At least one column is required');
        }

        $definitions = [];

        foreach ($columns as $name => $definition) {
            if (is_int($name)) {
                $normalized = trim($definition);

                if ($normalized === '' || preg_match(self::COLUMN_DEFINITION_PATTERN, $normalized) !== 1) {
                    throw new ManticoreException('Invalid column definition: ' . $definition);
                }

                $definitions[] = $normalized;

                continue;
            }

            self::assertIdentifier($name, 'column');

            $type = trim($definition);

            if ($type === '' || preg_match(self::COLUMN_TYPE_PATTERN, $type) !== 1) {
                throw new ManticoreException('Invalid column type: ' . $definition);
            }

            $definitions[] = $name . ' ' . $type;
        }

        $renderedOptions = self::renderOptions($options);
        $sql = 'CREATE TABLE ' . $table . ' (' . implode(', ', $definitions) . ')';

        if ($renderedOptions !== []) {
            $sql .= ' ' . implode(' ', $renderedOptions);
        }

        return $sql;
    }

    public static function dropTable(string $table): string
    {
        self::assertIdentifier($table, 'table');

        return 'DROP TABLE IF EXISTS ' . $table;
    }

    public static function escapeString(string $value): string
    {
        return strtr($value, [
            '\\' => '\\\\',
            "'" => "\\'",
            "\0" => '\\0',
            "\n" => '\\n',
            "\r" => '\\r',
            "\t" => '\\t',
        ]);
    }

    /**
     * @param array<int|string, mixed> $options
     * @return list<string>
     */
    private static function renderOptions(array $options): array
    {
        $rendered = [];

        foreach ($options as $name => $value) {
            if (is_int($name)) {
                if (!is_string($value)) {
                    throw new ManticoreException('Option entry must be a string');
                }

                $option = trim($value);

                if (
                    $option === ''
                    || str_contains($option, ';')
                    || str_contains($option, '--')
                    || str_contains($option, '/*')
                    || preg_match(self::OPTION_PATTERN, $option) !== 1
                ) {
                    throw new ManticoreException('Invalid option: ' . $value);
                }

                $rendered[] = $option;

                continue;
            }

            self::assertIdentifier($name, 'option');

            if (is_bool($value)) {
                if ($value) {
                    $rendered[] = $name;
                }

                continue;
            }

            if (is_int($value) || is_float($value)) {
                $rendered[] = $name . "='" . $value . "'";

                continue;
            }

            if (is_string($value)) {
                $rendered[] = $name . "='" . self::escapeString($value) . "'";

                continue;
            }

            throw new ManticoreException('Invalid option value for ' . $name);
        }

        return $rendered;
    }
}
