<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

use InvalidArgumentException;

final class RbacSchema
{
    public const string ROLES = 'rbac_roles';

    public const string PERMISSIONS = 'rbac_permissions';

    public const string ROLE_PERMISSIONS = 'rbac_role_permissions';

    public const string ROLE_PARENTS = 'rbac_role_parents';

    public const string PERMISSION_IMPLICATIONS = 'rbac_permission_implications';

    public const string USER_ROLES = 'rbac_user_roles';

    public const string META = 'rbac_meta';

    /**
     * @var list<string>
     */
    public const array ALL = [
        self::ROLES,
        self::PERMISSIONS,
        self::ROLE_PERMISSIONS,
        self::ROLE_PARENTS,
        self::PERMISSION_IMPLICATIONS,
        self::USER_ROLES,
        self::META,
    ];

    private const int MAX_PREFIX_LENGTH = 16;

    private const int MAX_NAME_LENGTH = 191;

    public function __construct(private readonly string $tablePrefix = '')
    {
        self::validatePrefix($tablePrefix);
    }

    public function tablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /**
     * @return array<string, string>
     */
    public function tables(): array
    {
        $tables = [];

        foreach (self::ALL as $logicalName) {
            $tables[$logicalName] = $this->table($logicalName);
        }

        return $tables;
    }

    public function table(string $logicalName): string
    {
        if (!in_array($logicalName, self::ALL, true)) {
            throw new InvalidArgumentException(sprintf('Unknown RBAC table "%s".', $logicalName));
        }

        return $this->tablePrefix . $logicalName;
    }

    public static function normalizeDriver(string $driver): string
    {
        $lower = strtolower(trim($driver));

        return match ($lower) {
            'sqlite', 'sqlite3' => 'sqlite',
            'postgres', 'postgresql', 'pgsql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            default => throw new InvalidArgumentException(sprintf(
                'Unsupported RBAC database driver "%s".',
                $driver,
            )),
        };
    }

    public static function validateName(string $name): void
    {
        if (trim($name) === '' || str_contains($name, "\0")) {
            throw new InvalidArgumentException('RBAC name must be a non-empty string without null bytes.');
        }

        if (strlen($name) > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'RBAC name must not exceed %d bytes.',
                self::MAX_NAME_LENGTH,
            ));
        }
    }

    /**
     * @return list<string>
     */
    public function upSql(string $driver): array
    {
        $driver = self::normalizeDriver($driver);

        return [
            ...$this->rolesSql($driver),
            ...$this->permissionsSql($driver),
            ...$this->rolePermissionsSql($driver),
            ...$this->roleParentsSql($driver),
            ...$this->permissionImplicationsSql($driver),
            ...$this->userRolesSql($driver),
            ...$this->metaSql($driver),
        ];
    }

    /**
     * @return list<string>
     */
    public function statements(string $driver): array
    {
        return $this->upSql($driver);
    }

    /**
     * @return list<string>
     */
    public function downSql(string $driver): array
    {
        $driver = self::normalizeDriver($driver);
        $statements = [];

        foreach (array_reverse(self::ALL) as $logicalName) {
            $statements[] = 'DROP TABLE IF EXISTS ' . self::quoteIdentifier(
                $this->table($logicalName),
                $driver,
            );
        }

        return $statements;
    }

    /**
     * @return list<string>
     */
    private function rolesSql(string $driver): array
    {
        $table = $this->table(self::ROLES);
        $lines = [
            $this->column('name', 'VARCHAR(191) NOT NULL', $driver),
            $this->descriptionColumn($driver),
            $this->timestampColumn('created_at', $driver),
            $this->timestampColumn('updated_at', $driver),
            'PRIMARY KEY (' . $this->quote('name', $driver) . ')',
        ];

        return [
            $this->createTable($table, $lines, $driver),
        ];
    }

    /**
     * @return list<string>
     */
    private function permissionsSql(string $driver): array
    {
        $table = $this->table(self::PERMISSIONS);
        $lines = [
            $this->column('name', 'VARCHAR(191) NOT NULL', $driver),
            $this->descriptionColumn($driver),
            $this->timestampColumn('created_at', $driver),
            $this->timestampColumn('updated_at', $driver),
            'PRIMARY KEY (' . $this->quote('name', $driver) . ')',
        ];

        return [
            $this->createTable($table, $lines, $driver),
        ];
    }

    /**
     * @return list<string>
     */
    private function rolePermissionsSql(string $driver): array
    {
        $table = $this->table(self::ROLE_PERMISSIONS);
        $rolesTable = $this->table(self::ROLES);
        $permissionsTable = $this->table(self::PERMISSIONS);
        $indexName = $this->tablePrefix . self::ROLE_PERMISSIONS . '_permission_idx';
        $lines = [
            $this->column('role_name', 'VARCHAR(191) NOT NULL', $driver),
            $this->column('permission_name', 'VARCHAR(191) NOT NULL', $driver),
            'PRIMARY KEY (' . $this->quote('role_name', $driver) . ', '
                . $this->quote('permission_name', $driver) . ')',
            $this->foreignKey(
                $this->tablePrefix . self::ROLE_PERMISSIONS . '_role_fk',
                'role_name',
                $rolesTable,
                'name',
                $driver,
            ),
            $this->foreignKey(
                $this->tablePrefix . self::ROLE_PERMISSIONS . '_permission_fk',
                'permission_name',
                $permissionsTable,
                'name',
                $driver,
            ),
        ];

        return [
            $this->createTable($table, $lines, $driver, [
                [$indexName, ['permission_name']],
            ]),
            ...$this->standaloneIndexes($table, $driver, [[$indexName, ['permission_name']]]),
        ];
    }

    /**
     * @return list<string>
     */
    private function roleParentsSql(string $driver): array
    {
        $table = $this->table(self::ROLE_PARENTS);
        $rolesTable = $this->table(self::ROLES);
        $indexName = $this->tablePrefix . self::ROLE_PARENTS . '_parent_idx';
        $lines = [
            $this->column('role_name', 'VARCHAR(191) NOT NULL', $driver),
            $this->column('parent_role_name', 'VARCHAR(191) NOT NULL', $driver),
            'PRIMARY KEY (' . $this->quote('role_name', $driver) . ', '
                . $this->quote('parent_role_name', $driver) . ')',
            $this->foreignKey(
                $this->tablePrefix . self::ROLE_PARENTS . '_role_fk',
                'role_name',
                $rolesTable,
                'name',
                $driver,
            ),
            $this->foreignKey(
                $this->tablePrefix . self::ROLE_PARENTS . '_parent_fk',
                'parent_role_name',
                $rolesTable,
                'name',
                $driver,
            ),
        ];

        return [
            $this->createTable($table, $lines, $driver, [
                [$indexName, ['parent_role_name']],
            ]),
            ...$this->standaloneIndexes($table, $driver, [[$indexName, ['parent_role_name']]]),
        ];
    }

    /**
     * @return list<string>
     */
    private function permissionImplicationsSql(string $driver): array
    {
        $table = $this->table(self::PERMISSION_IMPLICATIONS);
        $permissionsTable = $this->table(self::PERMISSIONS);
        $indexName = $this->tablePrefix . self::PERMISSION_IMPLICATIONS . '_implies_idx';
        $lines = [
            $this->column('permission_name', 'VARCHAR(191) NOT NULL', $driver),
            $this->column('implies_permission_name', 'VARCHAR(191) NOT NULL', $driver),
            'PRIMARY KEY (' . $this->quote('permission_name', $driver) . ', '
                . $this->quote('implies_permission_name', $driver) . ')',
            $this->foreignKey(
                $this->tablePrefix . self::PERMISSION_IMPLICATIONS . '_permission_fk',
                'permission_name',
                $permissionsTable,
                'name',
                $driver,
            ),
            $this->foreignKey(
                $this->tablePrefix . self::PERMISSION_IMPLICATIONS . '_implies_fk',
                'implies_permission_name',
                $permissionsTable,
                'name',
                $driver,
            ),
        ];

        return [
            $this->createTable($table, $lines, $driver, [
                [$indexName, ['implies_permission_name']],
            ]),
            ...$this->standaloneIndexes($table, $driver, [[$indexName, ['implies_permission_name']]]),
        ];
    }

    /**
     * @return list<string>
     */
    private function userRolesSql(string $driver): array
    {
        $table = $this->table(self::USER_ROLES);
        $rolesTable = $this->table(self::ROLES);
        $indexName = $this->tablePrefix . self::USER_ROLES . '_role_idx';
        $lines = [
            $this->column('user_id', 'VARCHAR(191) NOT NULL', $driver),
            $this->column('role_name', 'VARCHAR(191) NOT NULL', $driver),
            'PRIMARY KEY (' . $this->quote('user_id', $driver) . ', '
                . $this->quote('role_name', $driver) . ')',
            $this->foreignKey(
                $this->tablePrefix . self::USER_ROLES . '_role_fk',
                'role_name',
                $rolesTable,
                'name',
                $driver,
            ),
        ];

        return [
            $this->createTable($table, $lines, $driver, [
                [$indexName, ['role_name']],
            ]),
            ...$this->standaloneIndexes($table, $driver, [[$indexName, ['role_name']]]),
        ];
    }

    /**
     * @return list<string>
     */
    private function metaSql(string $driver): array
    {
        $table = $this->table(self::META);
        $lines = [
            $this->column('meta_key', 'VARCHAR(64) NOT NULL', $driver),
            $this->column('meta_value', $driver === 'sqlite' ? 'INTEGER NOT NULL' : 'BIGINT NOT NULL', $driver),
            'PRIMARY KEY (' . $this->quote('meta_key', $driver) . ')',
        ];

        return [
            $this->createTable($table, $lines, $driver),
        ];
    }

    /**
     * @param list<string> $lines
     * @param list<array{0: string, 1: list<string>}> $inlineIndexes
     */
    private function createTable(string $table, array $lines, string $driver, array $inlineIndexes = []): string
    {
        if ($driver === 'mysql') {
            foreach ($inlineIndexes as [$indexName, $columns]) {
                $quotedColumns = [];

                foreach ($columns as $column) {
                    $quotedColumns[] = $this->quote($column, $driver);
                }

                $lines[] = 'KEY ' . self::quoteIdentifier($indexName, $driver)
                    . ' (' . implode(', ', $quotedColumns) . ')';
            }
        }

        $sql = 'CREATE TABLE IF NOT EXISTS ' . self::quoteIdentifier($table, $driver) . " (\n  "
            . implode(",\n  ", $lines) . "\n)";

        if ($driver === 'mysql') {
            $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        }

        return $sql;
    }

    /**
     * @param list<array{0: string, 1: list<string>}> $indexes
     * @return list<string>
     */
    private function standaloneIndexes(string $table, string $driver, array $indexes): array
    {
        if ($driver === 'mysql') {
            return [];
        }

        $statements = [];

        foreach ($indexes as [$indexName, $columns]) {
            $quotedColumns = [];

            foreach ($columns as $column) {
                $quotedColumns[] = $this->quote($column, $driver);
            }

            $statements[] = 'CREATE INDEX IF NOT EXISTS ' . self::quoteIdentifier($indexName, $driver)
                . ' ON ' . self::quoteIdentifier($table, $driver)
                . ' (' . implode(', ', $quotedColumns) . ')';
        }

        return $statements;
    }

    private function column(string $name, string $type, string $driver): string
    {
        return $this->quote($name, $driver) . ' ' . $type;
    }

    private function descriptionColumn(string $driver): string
    {
        return $this->quote('description', $driver)
            . ($driver === 'mysql' ? ' TEXT NULL' : ' TEXT DEFAULT NULL');
    }

    private function timestampColumn(string $name, string $driver): string
    {
        return $this->quote($name, $driver)
            . ($driver === 'sqlite' ? ' INTEGER NOT NULL' : ' BIGINT NOT NULL');
    }

    private function foreignKey(
        string $name,
        string $column,
        string $referencesTable,
        string $referencesColumn,
        string $driver,
    ): string {
        return 'CONSTRAINT ' . self::quoteIdentifier($name, $driver)
            . ' FOREIGN KEY (' . $this->quote($column, $driver) . ')'
            . ' REFERENCES ' . self::quoteIdentifier($referencesTable, $driver)
            . ' (' . $this->quote($referencesColumn, $driver) . ')'
            . ' ON DELETE CASCADE ON UPDATE CASCADE';
    }

    private function quote(string $identifier, string $driver): string
    {
        return self::quoteIdentifier($identifier, $driver);
    }

    private static function validatePrefix(string $prefix): void
    {
        if ($prefix === '') {
            return;
        }

        if (strlen($prefix) > self::MAX_PREFIX_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'RBAC table prefix must not exceed %d characters.',
                self::MAX_PREFIX_LENGTH,
            ));
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $prefix) !== 1) {
            throw new InvalidArgumentException(
                'RBAC table prefix must contain only letters, digits and underscores and start with a letter or underscore.',
            );
        }
    }

    private static function quoteIdentifier(string $identifier, string $driver): string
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
