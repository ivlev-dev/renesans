<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use Renesans\Database\CoroutineRunner;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Internal\SqlHelper;
use Renesans\Orm\SchemaTool;

final class OrmSchemaDiffer
{
    private readonly SchemaTool $schemaTool;

    /**
     * @param array<array-key, mixed> $classes
     */
    public function __construct(
        private readonly EntityManager $entityManager,
        array $classes,
    ) {
        $normalized = [];

        foreach ($classes as $class) {
            if (!is_string($class) || trim($class) === '') {
                throw new MigrationException('Schema diff entity classes must be non-empty class names');
            }

            $normalized[] = $class;
        }

        $this->schemaTool = new SchemaTool($entityManager, $normalized);
    }

    /**
     * @return array{up: list<string>, down: list<string>, warnings: list<string>}
     */
    public function diff(bool $dropExtraColumns = false): array
    {
        return CoroutineRunner::run(fn (): array => $this->diffInternal($dropExtraColumns));
    }

    /**
     * @return array{up: list<string>, down: list<string>, warnings: list<string>}
     */
    private function diffInternal(bool $dropExtraColumns): array
    {
        $driver = SqlHelper::normalizeDriver($this->entityManager->getConnection()->getDriverName());

        if (!in_array($driver, ['sqlite', 'pgsql', 'mysql'], true)) {
            throw new MigrationException(sprintf("Unsupported database driver '%s'", $driver));
        }

        $actualTables = $this->actualTables($driver);
        $expectedTables = array_values(array_unique(array_merge(
            $this->schemaTool->getEntityTableNames(),
            $this->schemaTool->getJoinTableNames(),
        )));

        $warnings = [];
        $createUp = [];
        $createDown = [];
        $columnUp = [];
        $columnDown = [];
        $extraUp = [];
        $extraDown = [];

        foreach ($expectedTables as $table) {
            if (!in_array($table, $actualTables, true)) {
                $createSql = $this->schemaTool->getCreateTableSql($table);

                if ($createSql === null) {
                    continue;
                }

                $createUp[] = $createSql;
                $createDown[] = 'DROP TABLE IF EXISTS ' . SqlHelper::quoteTable($table, $driver);
                continue;
            }

            $expectedColumns = $this->schemaTool->getColumnDefinitions($table);
            $actualColumns = $this->actualColumns($driver, $table);
            $actualByName = [];

            foreach ($actualColumns as $column) {
                $actualByName[$column['name']] = $column;
            }

            foreach ($expectedColumns as $columnName => $definition) {
                if (!isset($actualByName[$columnName])) {
                    if (
                        $driver === 'sqlite'
                        && preg_match('/\bNOT\s+NULL\b/i', $definition) === 1
                        && preg_match('/\bDEFAULT\b/i', $definition) !== 1
                    ) {
                        $warnings[] = sprintf(
                            "Column '%s.%s' is NOT NULL without a default value; SQLite cannot add it to a non-empty table",
                            $table,
                            $columnName,
                        );
                    }

                    $columnUp[] = 'ALTER TABLE ' . SqlHelper::quoteTable($table, $driver)
                        . ' ADD COLUMN ' . SqlHelper::quoteColumn($columnName, $driver) . ' ' . $definition;
                    $columnDown[] = 'ALTER TABLE ' . SqlHelper::quoteTable($table, $driver)
                        . ' DROP COLUMN ' . SqlHelper::quoteColumn($columnName, $driver);
                    continue;
                }

                $actual = $actualByName[$columnName];
                $expectedType = $this->expectedType($definition, $driver);
                $expectedNullable = $this->expectedNullable($definition);

                if ($expectedType !== $actual['canonicalType']) {
                    $warnings[] = sprintf(
                        "Column '%s.%s' type differs: expected %s, database has %s",
                        $table,
                        $columnName,
                        $expectedType,
                        $actual['canonicalType'],
                    );
                }

                if ($expectedNullable !== $actual['nullable']) {
                    $warnings[] = sprintf(
                        "Column '%s.%s' nullability differs: expected %s, database has %s",
                        $table,
                        $columnName,
                        $expectedNullable ? 'NULL' : 'NOT NULL',
                        $actual['nullable'] ? 'NULL' : 'NOT NULL',
                    );
                }
            }

            foreach ($actualByName as $columnName => $actual) {
                if (isset($expectedColumns[$columnName])) {
                    continue;
                }

                if (!$dropExtraColumns) {
                    $warnings[] = sprintf("Column '%s.%s' exists in database but not in metadata", $table, $columnName);
                    continue;
                }

                $extraUp[] = 'ALTER TABLE ' . SqlHelper::quoteTable($table, $driver)
                    . ' DROP COLUMN ' . SqlHelper::quoteColumn($columnName, $driver);

                if ($actual['rawType'] === '') {
                    $warnings[] = sprintf(
                        "Cannot generate down migration for dropped column '%s.%s': unknown database type",
                        $table,
                        $columnName,
                    );
                    continue;
                }

                $definition = $actual['rawType'];

                if (!$actual['nullable']) {
                    $definition .= ' NOT NULL';
                }

                if ($actual['default'] !== null) {
                    $definition .= ' DEFAULT ' . $this->restoreDefault($actual['default'], $driver);
                }

                if ($actual['unique']) {
                    $definition .= ' UNIQUE';
                }

                $extraDown[] = 'ALTER TABLE ' . SqlHelper::quoteTable($table, $driver)
                    . ' ADD COLUMN ' . SqlHelper::quoteColumn($columnName, $driver) . ' ' . $definition;
            }
        }

        foreach ($actualTables as $table) {
            if ($table === 'migrations' || in_array($table, $expectedTables, true)) {
                continue;
            }

            $warnings[] = sprintf("Table '%s' exists in database but not in metadata", $table);
        }

        return [
            'up' => array_merge($createUp, $columnUp, $extraUp),
            'down' => array_merge($extraDown, $columnDown, array_reverse($createDown)),
            'warnings' => $warnings,
        ];
    }

    /**
     * @return list<string>
     */
    private function actualTables(string $driver): array
    {
        $connection = $this->entityManager->getConnection();

        if ($driver === 'sqlite') {
            $rows = $connection->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
            )->rows();
            $tables = [];

            foreach ($rows as $row) {
                $tables[] = (string) ($row['name'] ?? '');
            }

            return $tables;
        }

        if ($driver === 'pgsql') {
            $rows = $connection->query(
                "SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'",
            )->rows();
            $tables = [];

            foreach ($rows as $row) {
                $tables[] = (string) ($row['table_name'] ?? '');
            }

            return $tables;
        }

        $rows = $connection->query('SHOW TABLES')->rows();
        $tables = [];

        foreach ($rows as $row) {
            $values = array_values($row);
            $tables[] = (string) ($values[0] ?? '');
        }

        return $tables;
    }

    /**
     * @return list<array{name: string, rawType: string, canonicalType: string, nullable: bool, default: ?string, unique: bool}>
     */
    private function actualColumns(string $driver, string $table): array
    {
        $connection = $this->entityManager->getConnection();

        if ($driver === 'sqlite') {
            $rows = $connection->query('PRAGMA table_info(' . SqlHelper::quoteTable($table, $driver) . ')')->rows();
            $uniqueColumns = $this->sqliteUniqueColumns($table, $driver);
            $columns = [];

            foreach ($rows as $row) {
                $rawType = trim((string) ($row['type'] ?? ''));
                $pk = (int) ($row['pk'] ?? 0);
                $notNull = (int) ($row['notnull'] ?? 0) !== 0;
                $name = (string) ($row['name'] ?? '');
                $columns[] = [
                    'name' => $name,
                    'rawType' => $rawType,
                    'canonicalType' => $this->normalizeType($rawType),
                    'nullable' => !$notNull && $pk === 0,
                    'default' => $row['dflt_value'] === null ? null : (string) $row['dflt_value'],
                    'unique' => isset($uniqueColumns[$name]),
                ];
            }

            return $columns;
        }

        if ($driver === 'pgsql') {
            $rows = $connection->query(
                'SELECT column_name, data_type, udt_name, is_nullable, column_default, character_maximum_length, numeric_precision, numeric_scale'
                . ' FROM information_schema.columns'
                . ' WHERE table_schema = current_schema() AND table_name = ?'
                . ' ORDER BY ordinal_position',
                [$table],
            )->rows();
            $uniqueColumns = $this->postgresUniqueColumns($table);
            $columns = [];

            foreach ($rows as $row) {
                $rawType = $this->postgresRawType($row);
                $name = (string) ($row['column_name'] ?? '');
                $columns[] = [
                    'name' => $name,
                    'rawType' => $rawType,
                    'canonicalType' => $this->normalizeType($rawType),
                    'nullable' => (string) ($row['is_nullable'] ?? 'YES') === 'YES',
                    'default' => $row['column_default'] === null ? null : (string) $row['column_default'],
                    'unique' => isset($uniqueColumns[$name]),
                ];
            }

            return $columns;
        }

        $rows = $connection->query('SHOW COLUMNS FROM ' . SqlHelper::quoteTable($table, $driver))->rows();
        $columns = [];

        foreach ($rows as $row) {
            $rawType = trim((string) ($row['Type'] ?? $row['type'] ?? ''));
            $default = $row['Default'] ?? $row['default'] ?? null;
            $key = strtoupper((string) ($row['Key'] ?? $row['key'] ?? ''));
            $columns[] = [
                'name' => (string) ($row['Field'] ?? $row['field'] ?? ''),
                'rawType' => $rawType,
                'canonicalType' => $this->normalizeMysqlType($rawType),
                'nullable' => strtoupper((string) ($row['Null'] ?? $row['null'] ?? 'YES')) === 'YES',
                'default' => $default === null ? null : (string) $default,
                'unique' => $key === 'UNI',
            ];
        }

        return $columns;
    }

    /**
     * @return array<string, true>
     */
    private function sqliteUniqueColumns(string $table, string $driver): array
    {
        $connection = $this->entityManager->getConnection();
        $indexes = $connection->query('PRAGMA index_list(' . SqlHelper::quoteTable($table, $driver) . ')')->rows();
        $unique = [];

        foreach ($indexes as $index) {
            if ((int) ($index['unique'] ?? 0) !== 1) {
                continue;
            }

            $name = (string) ($index['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $info = $connection->query(
                'PRAGMA index_info(' . SqlHelper::quoteTable($name, $driver) . ')',
            )->rows();

            if (count($info) === 1) {
                $column = (string) ($info[0]['name'] ?? '');

                if ($column !== '') {
                    $unique[$column] = true;
                }
            }
        }

        return $unique;
    }

    /**
     * @return array<string, true>
     */
    private function postgresUniqueColumns(string $table): array
    {
        $rows = $this->entityManager->getConnection()->query(
            'SELECT tc.constraint_name, kcu.column_name'
            . ' FROM information_schema.table_constraints tc'
            . ' JOIN information_schema.key_column_usage kcu'
            . ' ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema'
            . " WHERE tc.constraint_type = 'UNIQUE' AND tc.table_schema = current_schema() AND tc.table_name = ?",
            [$table],
        )->rows();
        $byConstraint = [];

        foreach ($rows as $row) {
            $constraint = (string) ($row['constraint_name'] ?? '');
            $column = (string) ($row['column_name'] ?? '');
            $byConstraint[$constraint][] = $column;
        }

        $unique = [];

        foreach ($byConstraint as $columns) {
            if (count($columns) === 1 && $columns[0] !== '') {
                $unique[$columns[0]] = true;
            }
        }

        return $unique;
    }

    private function restoreDefault(string $value, string $driver): string
    {
        if ($driver !== 'mysql') {
            return $value;
        }

        $trimmed = trim($value);

        if (
            preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/', $trimmed) === 1
            || in_array(strtoupper($trimmed), ['NULL', 'CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP()', 'CURRENT_DATE'], true)
        ) {
            return $trimmed;
        }

        return "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * @param array<string, mixed> $row
     */
    private function postgresRawType(array $row): string
    {
        $dataType = (string) ($row['data_type'] ?? '');
        $udtName = (string) ($row['udt_name'] ?? '');
        $length = $row['character_maximum_length'] ?? null;
        $precision = $row['numeric_precision'] ?? null;
        $scale = $row['numeric_scale'] ?? null;

        return match ($dataType) {
            'character varying' => 'VARCHAR' . ($length !== null ? '(' . (int) $length . ')' : ''),
            'character' => 'CHAR' . ($length !== null ? '(' . (int) $length . ')' : ''),
            'numeric' => 'DECIMAL' . ($precision !== null ? '(' . (int) $precision . ', ' . (int) ($scale ?? 0) . ')' : ''),
            'double precision' => 'DOUBLE PRECISION',
            'timestamp without time zone' => 'TIMESTAMP',
            'timestamp with time zone' => 'TIMESTAMP WITH TIME ZONE',
            'time without time zone' => 'TIME',
            'integer' => 'INTEGER',
            'bigint' => 'BIGINT',
            'smallint' => 'SMALLINT',
            'boolean' => 'BOOLEAN',
            'text' => 'TEXT',
            'json' => 'JSON',
            'jsonb' => 'JSONB',
            'bytea' => 'BYTEA',
            'uuid' => 'UUID',
            'date' => 'DATE',
            'real' => 'REAL',
            default => $udtName !== '' ? strtoupper($udtName) : strtoupper($dataType),
        };
    }

    private function normalizeMysqlType(string $type): string
    {
        $normalized = $this->normalizeType($type);

        if ($normalized === 'tinyint(1)') {
            return 'boolean';
        }

        if (preg_match('/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)$/', $normalized) === 1) {
            return (string) preg_replace('/\(\d+\)$/', '', $normalized);
        }

        return $normalized;
    }

    private function normalizeType(string $type): string
    {
        $normalized = strtolower(trim($type));
        $normalized = (string) preg_replace('/\s+/', ' ', $normalized);
        $normalized = (string) preg_replace('/\s*\(\s*/', '(', $normalized);
        $normalized = (string) preg_replace('/\s*\)/', ')', $normalized);
        $normalized = (string) preg_replace('/\s*,\s*/', ',', $normalized);

        return $normalized;
    }

    private function expectedType(string $definition, string $driver): string
    {
        $type = trim((string) preg_replace(
            '/\s+(?:NOT\s+NULL|NULL|PRIMARY\s+KEY|UNIQUE|DEFAULT|AUTO_INCREMENT|AUTOINCREMENT)\b.*$/i',
            '',
            $definition,
        ));

        $normalized = $this->normalizeType($type);

        if ($driver === 'pgsql') {
            return match ($normalized) {
                'serial' => 'integer',
                'bigserial' => 'bigint',
                'smallserial' => 'smallint',
                default => $normalized,
            };
        }

        return $normalized;
    }

    private function expectedNullable(string $definition): bool
    {
        if (preg_match('/\bNOT\s+NULL\b/i', $definition) === 1) {
            return false;
        }

        if (preg_match('/\bPRIMARY\s+KEY\b/i', $definition) === 1) {
            return false;
        }

        if (preg_match('/\bAUTOINCREMENT\b/i', $definition) === 1) {
            return false;
        }

        return true;
    }
}
