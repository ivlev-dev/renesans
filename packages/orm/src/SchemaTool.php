<?php

declare(strict_types=1);

namespace Renesans\Orm;

use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Internal\SqlHelper;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use Renesans\Orm\Metadata\PropertyMetadata;

final class SchemaTool
{
    /** @var list<ClassMetadata> */
    private readonly array $metadataList;

    /**
     * @var list<array{
     *     table: string,
     *     columns: list<array{name: string, type: string, nullable: bool, length: ?int, precision: ?int, scale: ?int}>
     * }>
     */
    private readonly array $joinTables;

    /**
     * @param array<array-key, mixed> $classes
     */
    public function __construct(
        private readonly EntityManager $entityManager,
        array $classes,
    ) {
        $metadataList = [];

        foreach ($classes as $class) {
            if (!is_string($class) || trim($class) === '') {
                throw new OrmException('SchemaTool classes must be non-empty entity class names');
            }

            $metadataList[] = $this->entityManager->getClassMetadata($class);
        }

        $this->metadataList = $metadataList;
        $joinTables = [];

        foreach ($metadataList as $metadata) {
            foreach ($metadata->associations as $association) {
                if (
                    $association->type !== AssociationMetadata::MANY_TO_MANY
                    || !$association->owning
                    || $association->joinTable === null
                ) {
                    continue;
                }

                if (isset($joinTables[$association->joinTable])) {
                    continue;
                }

                $ownerId = $this->singleIdentifierProperty($metadata);
                $targetMetadata = $this->entityManager->getClassMetadata($association->targetEntity);
                $targetId = $this->singleIdentifierProperty($targetMetadata);
                $joinTable = $association->joinTable;
                $ownerColumn = $association->joinColumns[0] ?? ($metadata->tableName . '_id');
                $targetColumn = $association->inverseJoinColumns[0] ?? ($targetMetadata->tableName . '_id');

                $joinTables[$joinTable] = [
                    'table' => $joinTable,
                    'columns' => [
                        [
                            'name' => $ownerColumn,
                            'type' => $ownerId->type,
                            'nullable' => false,
                            'length' => $ownerId->length,
                            'precision' => $ownerId->precision,
                            'scale' => $ownerId->scale,
                        ],
                        [
                            'name' => $targetColumn,
                            'type' => $targetId->type,
                            'nullable' => false,
                            'length' => $targetId->length,
                            'precision' => $targetId->precision,
                            'scale' => $targetId->scale,
                        ],
                    ],
                ];
            }
        }

        $this->joinTables = array_values($joinTables);
    }

    public function createSchema(): void
    {
        $connection = $this->entityManager->getConnection();

        foreach ($this->getCreateSql() as $sql) {
            $connection->execute($sql);
        }
    }

    public function dropSchema(): void
    {
        $connection = $this->entityManager->getConnection();

        foreach ($this->getDropSql() as $sql) {
            $connection->execute($sql);
        }
    }

    /**
     * @return list<string>
     */
    public function getCreateSql(): array
    {
        $driver = $this->driverName();
        $statements = [];

        foreach ($this->metadataList as $metadata) {
            $statements[] = $this->buildCreateTableSql($metadata, $driver);
        }

        foreach ($this->joinTables as $joinTable) {
            $statements[] = $this->buildCreateJoinTableSql($joinTable, $driver);
        }

        return $statements;
    }

    /**
     * @return list<string>
     */
    public function getEntityTableNames(): array
    {
        $names = [];

        foreach ($this->metadataList as $metadata) {
            $names[] = $metadata->tableName;
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    public function getJoinTableNames(): array
    {
        $names = [];

        foreach ($this->joinTables as $joinTable) {
            $names[] = $joinTable['table'];
        }

        return $names;
    }

    public function isJoinTable(string $table): bool
    {
        foreach ($this->joinTables as $joinTable) {
            if ($joinTable['table'] === $table) {
                return true;
            }
        }

        return false;
    }

    public function getCreateTableSql(string $table): ?string
    {
        $driver = $this->driverName();

        foreach ($this->metadataList as $metadata) {
            if ($metadata->tableName === $table) {
                return $this->buildCreateTableSql($metadata, $driver);
            }
        }

        foreach ($this->joinTables as $joinTable) {
            if ($joinTable['table'] === $table) {
                return $this->buildCreateJoinTableSql($joinTable, $driver);
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public function getColumnDefinitions(string $table): array
    {
        $driver = $this->driverName();

        foreach ($this->metadataList as $metadata) {
            if ($metadata->tableName !== $table) {
                continue;
            }

            $definitions = [];
            $primaryColumns = [];
            $singlePrimary = null;

            foreach ($metadata->properties as $property) {
                if ($property->primary) {
                    $primaryColumns[] = $property->columnName;
                }
            }

            if (count($primaryColumns) === 1) {
                $singlePrimary = $primaryColumns[0];
            }

            foreach ($metadata->properties as $property) {
                if ($property->generated && $property->primary) {
                    $definitions[$property->columnName] = $this->generatedPrimaryType($property->type, $driver);
                    continue;
                }

                $definitions[$property->columnName] = $this->columnDefinitionSql(
                    $property->type,
                    $property->nullable,
                    $property->primary,
                    false,
                    $property->unique,
                    $property->default,
                    $driver,
                    $property->length,
                    $property->precision,
                    $property->scale,
                    $singlePrimary !== null && $property->columnName === $singlePrimary && $property->primary,
                );
            }

            foreach ($metadata->associations as $association) {
                if ($association->columnName === null) {
                    continue;
                }

                $targetMetadata = $this->entityManager->getClassMetadata($association->targetEntity);
                $targetId = $this->singleIdentifierProperty($targetMetadata);
                $definitions[$association->columnName] = $this->columnDefinitionSql(
                    $targetId->type,
                    $association->nullable,
                    false,
                    false,
                    false,
                    null,
                    $driver,
                    $targetId->length,
                    $targetId->precision,
                    $targetId->scale,
                );
            }

            return $definitions;
        }

        foreach ($this->joinTables as $joinTable) {
            if ($joinTable['table'] !== $table) {
                continue;
            }

            $definitions = [];

            foreach ($joinTable['columns'] as $column) {
                $definitions[$column['name']] = $this->columnDefinitionSql(
                    $column['type'],
                    false,
                    false,
                    false,
                    false,
                    null,
                    $driver,
                    $column['length'],
                    $column['precision'],
                    $column['scale'],
                );
            }

            return $definitions;
        }

        return [];
    }

    /**
     * @return list<string>
     */
    public function getDropSql(): array
    {
        $driver = $this->driverName();
        $statements = [];

        foreach (array_reverse($this->joinTables) as $joinTable) {
            $statements[] = 'DROP TABLE IF EXISTS ' . SqlHelper::quoteTable($joinTable['table'], $driver);
        }

        foreach (array_reverse($this->metadataList) as $metadata) {
            $statements[] = 'DROP TABLE IF EXISTS ' . SqlHelper::quoteTable($metadata->tableName, $driver);
        }

        return $statements;
    }

    private function buildCreateTableSql(ClassMetadata $metadata, string $driver): string
    {
        $columns = [];
        $primaryColumns = [];

        foreach ($metadata->properties as $property) {
            if ($property->primary) {
                $primaryColumns[] = $property->columnName;
            }
        }

        $singlePrimary = count($primaryColumns) === 1 ? $primaryColumns[0] : null;

        foreach ($metadata->properties as $property) {
            $isSinglePrimary = $singlePrimary !== null && $property->columnName === $singlePrimary;
            $columns[] = $this->buildPropertyColumnSql($property, $driver, $isSinglePrimary);
        }

        foreach ($metadata->associations as $association) {
            if ($association->columnName === null) {
                continue;
            }

            $targetMetadata = $this->entityManager->getClassMetadata($association->targetEntity);
            $targetId = $this->singleIdentifierProperty($targetMetadata);
            $columns[] = $this->buildColumnSql(
                $association->columnName,
                $targetId->type,
                $association->nullable,
                false,
                false,
                false,
                null,
                $driver,
                $targetId->length,
                $targetId->precision,
                $targetId->scale,
            );
        }

        if (count($primaryColumns) > 1) {
            $quoted = [];

            foreach ($primaryColumns as $column) {
                $quoted[] = SqlHelper::quoteColumn($column, $driver);
            }

            $columns[] = 'PRIMARY KEY (' . implode(', ', $quoted) . ')';
        }

        return 'CREATE TABLE IF NOT EXISTS ' . SqlHelper::quoteTable($metadata->tableName, $driver)
            . " (\n  " . implode(",\n  ", $columns) . "\n)";
    }

    /**
     * @param array{
     *     table: string,
     *     columns: list<array{name: string, type: string, nullable: bool, length: ?int, precision: ?int, scale: ?int}>
     * } $joinTable
     */
    private function buildCreateJoinTableSql(array $joinTable, string $driver): string
    {
        $columns = [];
        $primaryColumns = [];

        foreach ($joinTable['columns'] as $column) {
            $primaryColumns[] = SqlHelper::quoteColumn($column['name'], $driver);
            $columns[] = $this->buildColumnSql(
                $column['name'],
                $column['type'],
                false,
                false,
                false,
                false,
                null,
                $driver,
                $column['length'],
                $column['precision'],
                $column['scale'],
            );
        }

        if ($primaryColumns !== []) {
            $columns[] = 'PRIMARY KEY (' . implode(', ', $primaryColumns) . ')';
        }

        return 'CREATE TABLE IF NOT EXISTS ' . SqlHelper::quoteTable($joinTable['table'], $driver)
            . " (\n  " . implode(",\n  ", $columns) . "\n)";
    }

    private function buildPropertyColumnSql(PropertyMetadata $property, string $driver, bool $inlinePrimary): string
    {
        if ($property->generated && $property->primary) {
            $quotedName = SqlHelper::quoteColumn($property->columnName, $driver);

            return $quotedName . ' ' . $this->generatedPrimaryType($property->type, $driver);
        }

        return $this->buildColumnSql(
            $property->columnName,
            $property->type,
            $property->nullable,
            $property->primary,
            false,
            $property->unique,
            $property->default,
            $driver,
            $property->length,
            $property->precision,
            $property->scale,
            $inlinePrimary && $property->primary,
        );
    }

    private function buildColumnSql(
        string $name,
        string $type,
        bool $nullable,
        bool $primary,
        bool $generated,
        bool $unique,
        mixed $default,
        string $driver,
        ?int $length,
        ?int $precision,
        ?int $scale,
        bool $inlinePrimary = false,
    ): string {
        return SqlHelper::quoteColumn($name, $driver) . ' ' . $this->columnDefinitionSql(
            $type,
            $nullable,
            $primary,
            $generated,
            $unique,
            $default,
            $driver,
            $length,
            $precision,
            $scale,
            $inlinePrimary,
        );
    }

    private function columnDefinitionSql(
        string $type,
        bool $nullable,
        bool $primary,
        bool $generated,
        bool $unique,
        mixed $default,
        string $driver,
        ?int $length,
        ?int $precision,
        ?int $scale,
        bool $inlinePrimary = false,
    ): string {
        $sql = $this->mapType($type, $driver, $length, $precision, $scale);

        if ($primary && $inlinePrimary) {
            $sql .= ' NOT NULL PRIMARY KEY';
        } elseif ($primary) {
            $sql .= ' NOT NULL';
        } elseif (!$nullable) {
            $sql .= ' NOT NULL';
        }

        if ($unique && !$primary) {
            $sql .= ' UNIQUE';
        }

        if ($default !== null && !$primary) {
            $sql .= ' DEFAULT ' . $this->literal($default, $type, $driver);
        }

        return $sql;
    }

    private function generatedPrimaryType(string $type, string $driver): string
    {
        if ($driver === 'pgsql') {
            return match ($type) {
                'bigint' => 'BIGSERIAL PRIMARY KEY',
                'smallint' => 'SMALLSERIAL PRIMARY KEY',
                default => 'SERIAL PRIMARY KEY',
            };
        }

        if ($driver === 'mysql') {
            return match ($type) {
                'bigint' => 'BIGINT AUTO_INCREMENT PRIMARY KEY',
                'smallint' => 'SMALLINT AUTO_INCREMENT PRIMARY KEY',
                default => 'INT AUTO_INCREMENT PRIMARY KEY',
            };
        }

        return 'INTEGER PRIMARY KEY AUTOINCREMENT';
    }

    private function mapType(string $type, string $driver, ?int $length, ?int $precision, ?int $scale): string
    {
        if ($driver === 'mysql') {
            return match ($type) {
                'int' => 'INT',
                'bigint' => 'BIGINT',
                'smallint' => 'SMALLINT',
                'string' => 'VARCHAR(' . ($length ?? 255) . ')',
                'text' => 'TEXT',
                'bool' => 'BOOLEAN',
                'float' => 'DOUBLE',
                'decimal' => 'DECIMAL(' . ($precision ?? 10) . ', ' . ($scale ?? 0) . ')',
                'datetime' => 'DATETIME',
                'date' => 'DATE',
                'json' => 'JSON',
                'binary' => 'BLOB',
                'uuid' => 'CHAR(36)',
                default => 'TEXT',
            };
        }

        if ($driver === 'sqlite') {
            return match ($type) {
                'int', 'bigint', 'smallint' => 'INTEGER',
                'string' => 'VARCHAR(' . ($length ?? 255) . ')',
                'text' => 'TEXT',
                'bool' => 'BOOLEAN',
                'float' => 'REAL',
                'decimal' => 'DECIMAL(' . ($precision ?? 10) . ', ' . ($scale ?? 0) . ')',
                'datetime', 'date' => 'TEXT',
                'json' => 'TEXT',
                'binary' => 'BLOB',
                'uuid' => 'TEXT',
                default => 'TEXT',
            };
        }

        return match ($type) {
            'int' => 'INTEGER',
            'bigint' => 'BIGINT',
            'smallint' => 'SMALLINT',
            'string' => 'VARCHAR(' . ($length ?? 255) . ')',
            'text' => 'TEXT',
            'bool' => 'BOOLEAN',
            'float' => 'DOUBLE PRECISION',
            'decimal' => 'DECIMAL(' . ($precision ?? 10) . ', ' . ($scale ?? 0) . ')',
            'datetime' => 'TIMESTAMP',
            'date' => 'DATE',
            'json' => 'JSON',
            'binary' => 'BYTEA',
            'uuid' => 'UUID',
            default => 'TEXT',
        };
    }

    private function literal(mixed $value, string $type, string $driver): string
    {
        if (is_bool($value)) {
            if ($driver === 'pgsql') {
                return $value ? 'TRUE' : 'FALSE';
            }

            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value === null) {
            return 'NULL';
        }

        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'null';
        }

        return "'" . str_replace("'", "''", (string) $value) . "'";
    }

    private function singleIdentifierProperty(ClassMetadata $metadata): PropertyMetadata
    {
        if (count($metadata->idProperties) !== 1) {
            throw new OrmException(
                "Entity '{$metadata->className}' must have a single identifier for join table mapping",
            );
        }

        return $metadata->properties[$metadata->idProperties[0]];
    }

    private function driverName(): string
    {
        return SqlHelper::normalizeDriver($this->entityManager->getConnection()->getDriverName());
    }
}
