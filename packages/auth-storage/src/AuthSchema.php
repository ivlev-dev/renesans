<?php

declare(strict_types=1);

namespace Renesans\AuthStorage;

use Closure;
use InvalidArgumentException;
use Renesans\Database\ConnectionInterface;

final class AuthSchema
{
    /**
     * @var array<string, array{
     *     primary: list<string>,
     *     columns: array<string, array{type: string, nullable?: bool}>,
     *     indexes: list<string>,
     *     unique?: list<string>
     * }>
     */
    private const array TABLES = [
        TableNames::CLIENTS => [
            'primary' => ['client_id'],
            'columns' => [
                'client_id' => ['type' => 'string:255'],
                'name' => ['type' => 'text'],
                'secret_hash' => ['type' => 'string:255', 'nullable' => true],
                'redirect_uris' => ['type' => 'text'],
                'allowed_grant_types' => ['type' => 'text'],
                'scopes' => ['type' => 'text'],
                'confidential' => ['type' => 'bool'],
                'token_endpoint_auth_method' => ['type' => 'string:64'],
                'require_pushed_authorization_requests' => ['type' => 'bool', 'nullable' => true],
                'jwks' => ['type' => 'text', 'nullable' => true],
            ],
            'indexes' => [],
        ],
        TableNames::AUTHORIZATION_CODES => [
            'primary' => ['code_hash'],
            'columns' => [
                'code_hash' => ['type' => 'string:255'],
                'client_id' => ['type' => 'string:255'],
                'user_id' => ['type' => 'string:255'],
                'redirect_uri' => ['type' => 'text'],
                'scopes' => ['type' => 'text'],
                'expires_at' => ['type' => 'bigint'],
                'code_challenge' => ['type' => 'string:255', 'nullable' => true],
                'code_challenge_method' => ['type' => 'string:32', 'nullable' => true],
                'nonce' => ['type' => 'string:255', 'nullable' => true],
                'auth_time' => ['type' => 'bigint', 'nullable' => true],
                'created_at' => ['type' => 'bigint'],
                'used' => ['type' => 'bool'],
                'dpop_jkt' => ['type' => 'string:255', 'nullable' => true],
            ],
            'indexes' => ['client_id', 'expires_at'],
        ],
        TableNames::ACCESS_TOKENS => [
            'primary' => ['token_hash'],
            'columns' => [
                'token_hash' => ['type' => 'string:255'],
                'client_id' => ['type' => 'string:255'],
                'user_id' => ['type' => 'string:255', 'nullable' => true],
                'scopes' => ['type' => 'text'],
                'expires_at' => ['type' => 'bigint'],
                'created_at' => ['type' => 'bigint'],
                'token_type' => ['type' => 'string:64'],
                'jti' => ['type' => 'string:255', 'nullable' => true],
                'family_id' => ['type' => 'string:255', 'nullable' => true],
                'revoked' => ['type' => 'bool'],
                'dpop_jkt' => ['type' => 'string:255', 'nullable' => true],
            ],
            'indexes' => ['client_id', 'user_id', 'family_id', 'expires_at'],
        ],
        TableNames::REFRESH_TOKENS => [
            'primary' => ['token_hash'],
            'columns' => [
                'token_hash' => ['type' => 'string:255'],
                'client_id' => ['type' => 'string:255'],
                'user_id' => ['type' => 'string:255', 'nullable' => true],
                'scopes' => ['type' => 'text'],
                'expires_at' => ['type' => 'bigint'],
                'created_at' => ['type' => 'bigint'],
                'auth_time' => ['type' => 'bigint', 'nullable' => true],
                'family_id' => ['type' => 'string:255'],
                'parent_token_hash' => ['type' => 'string:255', 'nullable' => true],
                'revoked' => ['type' => 'bool'],
                'dpop_jkt' => ['type' => 'string:255', 'nullable' => true],
            ],
            'indexes' => ['client_id', 'user_id', 'family_id', 'parent_token_hash', 'expires_at'],
        ],
        TableNames::WEBAUTHN_CREDENTIALS => [
            'primary' => ['credential_id'],
            'columns' => [
                'credential_id' => ['type' => 'string:255'],
                'user_id' => ['type' => 'string:255'],
                'public_key_cose' => ['type' => 'text'],
                'user_name' => ['type' => 'text'],
                'display_name' => ['type' => 'text'],
                'sign_count' => ['type' => 'bigint'],
                'aaguid' => ['type' => 'string:32'],
                'transports' => ['type' => 'text'],
                'created_at' => ['type' => 'bigint'],
                'updated_at' => ['type' => 'bigint'],
                'backup_eligible' => ['type' => 'bool'],
                'backup_state' => ['type' => 'bool'],
            ],
            'indexes' => ['user_id'],
        ],
        TableNames::WEBAUTHN_CHALLENGES => [
            'primary' => ['challenge_hash'],
            'columns' => [
                'challenge_hash' => ['type' => 'string:255'],
                'challenge' => ['type' => 'text'],
                'type' => ['type' => 'string:32'],
                'user_id' => ['type' => 'string:255', 'nullable' => true],
                'allow_credentials' => ['type' => 'text', 'nullable' => true],
                'rp_id' => ['type' => 'string:255'],
                'created_at' => ['type' => 'bigint'],
                'expires_at' => ['type' => 'bigint'],
                'metadata' => ['type' => 'text'],
            ],
            'indexes' => ['expires_at', 'user_id'],
        ],
        TableNames::TWO_FACTOR_USERS => [
            'primary' => ['user_id'],
            'columns' => [
                'user_id' => ['type' => 'string:255'],
                'secret' => ['type' => 'text', 'nullable' => true],
                'pending_secret' => ['type' => 'text', 'nullable' => true],
                'pending_recovery_codes' => ['type' => 'text', 'nullable' => true],
                'enabled' => ['type' => 'bool'],
                'enabled_at' => ['type' => 'bigint', 'nullable' => true],
                'created_at' => ['type' => 'bigint'],
                'updated_at' => ['type' => 'bigint'],
            ],
            'indexes' => [],
        ],
        TableNames::TWO_FACTOR_RECOVERY_CODES => [
            'primary' => ['user_id'],
            'columns' => [
                'user_id' => ['type' => 'string:255'],
                'hashes' => ['type' => 'text'],
                'updated_at' => ['type' => 'bigint'],
            ],
            'indexes' => [],
        ],
        TableNames::TWO_FACTOR_TIME_STEPS => [
            'primary' => ['time_key', 'step'],
            'columns' => [
                'time_key' => ['type' => 'string:255'],
                'step' => ['type' => 'bigint'],
                'expires_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['expires_at'],
        ],
        TableNames::TWO_FACTOR_TIME_STEP_STATE => [
            'primary' => ['time_key'],
            'columns' => [
                'time_key' => ['type' => 'string:255'],
                'last_step' => ['type' => 'bigint'],
            ],
            'indexes' => [],
        ],
        TableNames::REMEMBER_TOKENS => [
            'primary' => ['selector'],
            'columns' => [
                'selector' => ['type' => 'string:255'],
                'user_id' => ['type' => 'string:255'],
                'validator_hash' => ['type' => 'string:255'],
                'expires_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['user_id', 'expires_at'],
        ],
        TableNames::REMEMBER_TOKEN_CONSUMED => [
            'primary' => ['selector'],
            'columns' => [
                'selector' => ['type' => 'string:255'],
                'user_id' => ['type' => 'string:255'],
                'validator_hash' => ['type' => 'string:255', 'nullable' => true],
                'expires_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['user_id', 'expires_at'],
        ],
        TableNames::API_TOKENS => [
            'primary' => ['id'],
            'columns' => [
                'id' => ['type' => 'string:255'],
                'name' => ['type' => 'text'],
                'user_id' => ['type' => 'string:255'],
                'permissions' => ['type' => 'text'],
                'expires_at' => ['type' => 'bigint', 'nullable' => true],
                'last_used_at' => ['type' => 'bigint', 'nullable' => true],
                'revoked_at' => ['type' => 'bigint', 'nullable' => true],
                'created_at' => ['type' => 'bigint'],
                'metadata' => ['type' => 'text'],
                'token_hash' => ['type' => 'string:255'],
                'fingerprint' => ['type' => 'string:255'],
            ],
            'indexes' => ['user_id', 'token_hash', 'expires_at'],
        ],
        TableNames::PASSWORD_RESET_TOKENS => [
            'primary' => ['token_hash'],
            'columns' => [
                'token_hash' => ['type' => 'string:255'],
                'user_id' => ['type' => 'string:255'],
                'expires_at' => ['type' => 'bigint'],
                'created_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['expires_at'],
            'unique' => ['user_id'],
        ],
        TableNames::EMAIL_VERIFICATION_TOKENS => [
            'primary' => ['token_hash'],
            'columns' => [
                'token_hash' => ['type' => 'string:255'],
                'user_id' => ['type' => 'string:255'],
                'expires_at' => ['type' => 'bigint'],
                'created_at' => ['type' => 'bigint'],
                'email' => ['type' => 'string:255', 'nullable' => true],
            ],
            'indexes' => ['expires_at'],
            'unique' => ['user_id'],
        ],
        TableNames::OAUTH2_CLIENT_STATES => [
            'primary' => ['state_hash'],
            'columns' => [
                'state_hash' => ['type' => 'string:64'],
                'payload' => ['type' => 'text'],
                'created_at' => ['type' => 'bigint'],
                'expires_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['expires_at'],
        ],
        TableNames::OAUTH2_CLIENT_TOKENS => [
            'primary' => ['token_key'],
            'columns' => [
                'token_key' => ['type' => 'string:255'],
                'payload' => ['type' => 'text'],
                'expires_at' => ['type' => 'bigint', 'nullable' => true],
                'updated_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['expires_at'],
        ],
        TableNames::OIDC_CLIENT_STATES => [
            'primary' => ['state_hash'],
            'columns' => [
                'state_hash' => ['type' => 'string:64'],
                'payload' => ['type' => 'text'],
                'expires_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['expires_at'],
        ],
        TableNames::OIDC_DISCOVERY_CACHE => [
            'primary' => ['issuer_hash'],
            'columns' => [
                'issuer_hash' => ['type' => 'string:64'],
                'issuer' => ['type' => 'text'],
                'payload' => ['type' => 'text'],
                'expires_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['expires_at'],
        ],
        TableNames::OIDC_JWKS_CACHE => [
            'primary' => ['jwks_uri_hash'],
            'columns' => [
                'jwks_uri_hash' => ['type' => 'string:64'],
                'jwks_uri' => ['type' => 'text'],
                'payload' => ['type' => 'text'],
                'expires_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['expires_at'],
        ],
        TableNames::RATE_LIMIT_BUCKETS => [
            'primary' => ['storage_key_hash'],
            'columns' => [
                'storage_key_hash' => ['type' => 'string:64'],
                'algorithm' => ['type' => 'string:32'],
                'window_start' => ['type' => 'bigint'],
                'used' => ['type' => 'bigint'],
                'tokens' => ['type' => 'float'],
                'last_refill' => ['type' => 'bigint'],
                'timestamps' => ['type' => 'text'],
                'version' => ['type' => 'bigint'],
                'expires_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['expires_at'],
        ],
    ];

    private readonly string $tablePrefix;

    /**
     * @var array<string, list<string>>
     */
    private array $sqlCache = [];

    /**
     * @var array<string, list<string>>
     */
    private array $dropCache = [];

    public function __construct(string $tablePrefix = '')
    {
        TableNames::validatePrefix($tablePrefix);
        $this->tablePrefix = $tablePrefix;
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
        return TableNames::all($this->tablePrefix);
    }

    public function table(string $logicalName): string
    {
        return TableNames::table($logicalName, $this->tablePrefix);
    }

    /**
     * @return list<string>
     */
    public static function primaryKey(string $logicalName): array
    {
        $definition = self::TABLES[$logicalName] ?? null;

        if ($definition === null) {
            throw new InvalidArgumentException(sprintf('Unknown auth storage table "%s".', $logicalName));
        }

        return $definition['primary'];
    }

    public function create(ConnectionInterface $connection): void
    {
        $driver = Dialect::normalizeDriver($connection->getDriverName());

        foreach ($this->toSql($driver) as $statement) {
            $connection->execute($statement);
        }

        $this->upgrade($connection);
    }

    /**
     * @param (Closure(string): void)|null $onWarning
     */
    public function upgrade(
        ConnectionInterface $connection,
        bool $deduplicateUniqueIndexes = false,
        ?Closure $onWarning = null,
    ): void {
        $driver = Dialect::normalizeDriver($connection->getDriverName());

        foreach (self::TABLES as $baseName => $tableDefinition) {
            $tableName = $this->tablePrefix . $baseName;
            $existingColumns = $this->existingColumns($connection, $driver, $tableName);

            if ($existingColumns === null) {
                foreach ($this->createTableStatements($baseName, $tableDefinition, $driver) as $statement) {
                    $connection->execute($statement);
                }

                continue;
            }

            foreach ($tableDefinition['columns'] as $column => $columnDefinition) {
                if (in_array($column, $existingColumns, true)) {
                    continue;
                }

                $definition = Dialect::quoteIdentifier($column, $driver)
                    . ' ' . $this->columnType($columnDefinition['type'], $driver);

                if (!($columnDefinition['nullable'] ?? false)) {
                    $definition .= ' NOT NULL';
                }

                $connection->execute(
                    'ALTER TABLE ' . Dialect::quoteIdentifier($tableName, $driver)
                    . ' ADD COLUMN ' . $definition,
                );
            }

            $this->ensureIndexes($connection, $driver, $baseName, $tableDefinition, $tableName);
            $this->ensureUniqueIndexes(
                $connection,
                $driver,
                $baseName,
                $tableName,
                $deduplicateUniqueIndexes,
                $onWarning,
            );
        }
    }

    public function drop(ConnectionInterface $connection): void
    {
        $driver = Dialect::normalizeDriver($connection->getDriverName());

        foreach ($this->dropSql($driver) as $statement) {
            $connection->execute($statement);
        }
    }

    /**
     * @return list<string>
     */
    public function toSql(string $driver): array
    {
        $driver = Dialect::normalizeDriver($driver);

        if (isset($this->sqlCache[$driver])) {
            return $this->sqlCache[$driver];
        }

        $statements = [];

        foreach (self::TABLES as $baseName => $definition) {
            foreach ($this->createTableStatements($baseName, $definition, $driver) as $statement) {
                $statements[] = $statement;
            }
        }

        return $this->sqlCache[$driver] = $statements;
    }

    /**
     * @param array{
     *     primary: list<string>,
     *     columns: array<string, array{type: string, nullable?: bool}>,
     *     indexes: list<string>,
     *     unique?: list<string>
     * } $definition
     * @return list<string>
     */
    private function createTableStatements(string $baseName, array $definition, string $driver): array
    {
        $statements = [$this->createTableSql($baseName, $definition, $driver)];

        if ($driver === 'mysql') {
            return $statements;
        }

        $tableName = $this->tablePrefix . $baseName;
        $quotedTable = Dialect::quoteIdentifier($tableName, $driver);

        foreach ($definition['indexes'] as $column) {
            $indexName = $this->indexName($baseName, $column);
            $statements[] = 'CREATE INDEX IF NOT EXISTS ' . Dialect::quoteIdentifier($indexName, $driver)
                . ' ON ' . $quotedTable . ' (' . Dialect::quoteIdentifier($column, $driver) . ')';
        }

        foreach ($definition['unique'] ?? [] as $column) {
            $indexName = $this->uniqueIndexName($baseName, $column);
            $statements[] = 'CREATE UNIQUE INDEX IF NOT EXISTS ' . Dialect::quoteIdentifier($indexName, $driver)
                . ' ON ' . $quotedTable . ' (' . Dialect::quoteIdentifier($column, $driver) . ')';
        }

        return $statements;
    }

    /**
     * @return list<string>
     */
    public function statements(string $driver): array
    {
        return $this->toSql($driver);
    }

    /**
     * @return list<string>
     */
    public function dropSql(string $driver): array
    {
        $driver = Dialect::normalizeDriver($driver);

        if (isset($this->dropCache[$driver])) {
            return $this->dropCache[$driver];
        }

        $statements = [];

        foreach (array_reverse(TableNames::ALL) as $baseName) {
            $statements[] = 'DROP TABLE IF EXISTS '
                . Dialect::quoteIdentifier($this->tablePrefix . $baseName, $driver);
        }

        return $this->dropCache[$driver] = $statements;
    }

    /**
     * @param array{
     *     primary: list<string>,
     *     columns: array<string, array{type: string, nullable?: bool}>,
     *     indexes: list<string>,
     *     unique?: list<string>
     * } $definition
     */
    private function createTableSql(string $baseName, array $definition, string $driver): string
    {
        $quotedTable = Dialect::quoteIdentifier($this->tablePrefix . $baseName, $driver);
        $lines = [];

        foreach ($definition['columns'] as $column => $columnDefinition) {
            $line = Dialect::quoteIdentifier($column, $driver) . ' ' . $this->columnType($columnDefinition['type'], $driver);

            if (!($columnDefinition['nullable'] ?? false)) {
                $line .= ' NOT NULL';
            }

            $lines[] = $line;
        }

        $primaryColumns = [];

        foreach ($definition['primary'] as $primaryColumn) {
            $primaryColumns[] = Dialect::quoteIdentifier($primaryColumn, $driver);
        }

        $lines[] = 'PRIMARY KEY (' . implode(', ', $primaryColumns) . ')';

        if ($driver === 'mysql') {
            foreach ($definition['indexes'] as $column) {
                $indexName = $this->indexName($baseName, $column);
                $lines[] = 'KEY ' . Dialect::quoteIdentifier($indexName, $driver)
                    . ' (' . Dialect::quoteIdentifier($column, $driver) . ')';
            }

            foreach ($definition['unique'] ?? [] as $column) {
                $indexName = $this->uniqueIndexName($baseName, $column);
                $lines[] = 'UNIQUE KEY ' . Dialect::quoteIdentifier($indexName, $driver)
                    . ' (' . Dialect::quoteIdentifier($column, $driver) . ')';
            }
        }

        return 'CREATE TABLE IF NOT EXISTS ' . $quotedTable . " (\n  " . implode(",\n  ", $lines) . "\n)";
    }

    private function columnType(string $type, string $driver): string
    {
        $parts = explode(':', $type);
        $base = $parts[0];

        return match ($base) {
            'string' => 'VARCHAR(' . ($parts[1] ?? '255') . ')',
            'text' => 'TEXT',
            'int' => $driver === 'mysql' ? 'INT' : 'INTEGER',
            'bigint' => $driver === 'sqlite' ? 'INTEGER' : 'BIGINT',
            'float' => match ($driver) {
                'sqlite' => 'REAL',
                'pgsql' => 'DOUBLE PRECISION',
                default => 'DOUBLE',
            },
            'bool' => 'SMALLINT',
            default => throw new InvalidArgumentException(sprintf('Unsupported auth storage column type "%s".', $type)),
        };
    }

    private function indexName(string $baseName, string $column): string
    {
        return $this->tablePrefix . $baseName . '_' . $column . '_idx';
    }

    private function uniqueIndexName(string $baseName, string $column): string
    {
        return $this->tablePrefix . $baseName . '_' . $column . '_uidx';
    }

    /**
     * @param array{
     *     primary: list<string>,
     *     columns: array<string, array{type: string, nullable?: bool}>,
     *     indexes: list<string>,
     *     unique?: list<string>
     * } $definition
     */
    private function ensureIndexes(
        ConnectionInterface $connection,
        string $driver,
        string $baseName,
        array $definition,
        string $tableName,
    ): void {
        $quotedTable = Dialect::quoteIdentifier($tableName, $driver);

        foreach ($definition['indexes'] as $column) {
            $indexName = $this->indexName($baseName, $column);

            if ($this->indexExists($connection, $driver, $tableName, $indexName)) {
                continue;
            }

            $sql = 'CREATE INDEX ';

            if ($driver !== 'mysql') {
                $sql .= 'IF NOT EXISTS ';
            }

            $connection->execute(
                $sql . Dialect::quoteIdentifier($indexName, $driver)
                . ' ON ' . $quotedTable . ' (' . Dialect::quoteIdentifier($column, $driver) . ')',
            );
        }
    }

    /**
     * @param (Closure(string): void)|null $onWarning
     */
    private function ensureUniqueIndexes(
        ConnectionInterface $connection,
        string $driver,
        string $baseName,
        string $tableName,
        bool $deduplicate,
        ?Closure $onWarning,
    ): void {
        $quotedTable = Dialect::quoteIdentifier($tableName, $driver);
        $definition = self::TABLES[$baseName];

        foreach ($definition['unique'] ?? [] as $column) {
            $indexName = $this->uniqueIndexName($baseName, $column);

            if ($this->indexExists($connection, $driver, $tableName, $indexName)) {
                continue;
            }

            $quotedColumn = Dialect::quoteIdentifier($column, $driver);
            $duplicates = $connection->query(
                'SELECT ' . $quotedColumn . ' AS value FROM ' . $quotedTable
                . ' GROUP BY ' . $quotedColumn . ' HAVING COUNT(*) > 1',
            )->rows();

            if ($duplicates !== []) {
                if (!$deduplicate) {
                    $message = sprintf(
                        'AuthSchema: duplicate values in "%s"."%s"; unique index "%s" was not created. '
                        . 'Resolve duplicates manually or call upgrade($connection, deduplicateUniqueIndexes: true).',
                        $tableName,
                        $column,
                        $indexName,
                    );

                    if ($onWarning !== null) {
                        $onWarning($message);
                    } else {
                        error_log($message);
                    }

                    continue;
                }

                $deleted = $this->deleteDuplicateRows($connection, $driver, $tableName, $column, $definition, $duplicates);
                $message = sprintf(
                    'AuthSchema: removed %d duplicate row(s) from "%s" before creating unique index "%s".',
                    $deleted,
                    $tableName,
                    $indexName,
                );

                if ($onWarning !== null) {
                    $onWarning($message);
                } else {
                    error_log($message);
                }
            }

            $sql = 'CREATE UNIQUE INDEX ';

            if ($driver !== 'mysql') {
                $sql .= 'IF NOT EXISTS ';
            }

            $stableSql = $sql . Dialect::quoteIdentifier($indexName, $driver)
                . ' ON ' . $quotedTable . ' (' . $quotedColumn . ')';
            $connection->execute($stableSql);
        }
    }

    /**
     * @param array{
     *     primary: list<string>,
     *     columns: array<string, array{type: string, nullable?: bool}>,
     *     indexes: list<string>,
     *     unique?: list<string>
     * } $definition
     * @param list<array<string, mixed>> $duplicates
     */
    private function deleteDuplicateRows(
        ConnectionInterface $connection,
        string $driver,
        string $tableName,
        string $column,
        array $definition,
        array $duplicates,
    ): int {
        $quotedTable = Dialect::quoteIdentifier($tableName, $driver);
        $quotedColumn = Dialect::quoteIdentifier($column, $driver);
        $primaryColumn = $definition['primary'][0];
        $quotedPrimary = Dialect::quoteIdentifier($primaryColumn, $driver);
        $deleted = 0;

        foreach ($duplicates as $duplicate) {
            $value = $duplicate['value'] ?? null;

            if (!is_string($value) && !is_int($value)) {
                continue;
            }

            $rows = $connection->query(
                'SELECT ' . $quotedPrimary . ' AS pk FROM ' . $quotedTable
                . ' WHERE ' . $quotedColumn . ' = ?'
                . ' ORDER BY ' . Dialect::quoteIdentifier('expires_at', $driver) . ' DESC, '
                . Dialect::quoteIdentifier('created_at', $driver) . ' DESC',
                [$value],
            )->rows();
            $skip = true;

            foreach ($rows as $row) {
                if ($skip) {
                    $skip = false;
                    continue;
                }

                $pk = $row['pk'] ?? null;

                if (is_string($pk)) {
                    $deleted += $connection->execute(
                        'DELETE FROM ' . $quotedTable . ' WHERE ' . $quotedPrimary . ' = ?',
                        [$pk],
                    )->affectedRows();
                }
            }
        }

        return $deleted;
    }

    private function indexExists(ConnectionInterface $connection, string $driver, string $tableName, string $indexName): bool
    {
        if ($driver === 'sqlite') {
            $rows = $connection->query(
                'PRAGMA index_list(' . Dialect::quoteIdentifier($tableName, $driver) . ')',
            )->rows();
            $key = 'name';
        } elseif ($driver === 'pgsql') {
            $rows = $connection->query(
                'SELECT indexname AS name FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ?',
                [$tableName],
            )->rows();
            $key = 'name';
        } else {
            $rows = $connection->query(
                'SELECT index_name AS name FROM information_schema.statistics'
                . ' WHERE table_schema = DATABASE() AND table_name = ?',
                [$tableName],
            )->rows();
            $key = 'name';
        }

        foreach ($rows as $row) {
            $name = $row[$key] ?? $row[strtoupper($key)] ?? null;

            if ($name === $indexName) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>|null
     */
    private function existingColumns(ConnectionInterface $connection, string $driver, string $tableName): ?array
    {
        if ($driver === 'sqlite') {
            $rows = $connection->query(
                'PRAGMA table_info(' . Dialect::quoteIdentifier($tableName, $driver) . ')',
            )->rows();
        } elseif ($driver === 'pgsql') {
            $rows = $connection->query(
                'SELECT column_name AS name FROM information_schema.columns'
                . ' WHERE table_schema = current_schema() AND table_name = ?',
                [$tableName],
            )->rows();
        } else {
            $rows = $connection->query(
                'SELECT column_name AS name FROM information_schema.columns'
                . ' WHERE table_schema = DATABASE() AND table_name = ?',
                [$tableName],
            )->rows();
        }

        if ($rows === []) {
            return null;
        }

        $columns = [];

        foreach ($rows as $row) {
            $name = $row['name'] ?? $row['NAME'] ?? $row['column_name'] ?? $row['COLUMN_NAME'] ?? null;

            if (is_string($name)) {
                $columns[] = $name;
            }
        }

        return $columns;
    }
}
