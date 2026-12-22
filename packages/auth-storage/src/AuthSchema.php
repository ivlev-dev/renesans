<?php

declare(strict_types=1);

namespace Renesans\AuthStorage;

use InvalidArgumentException;
use Renesans\Database\ConnectionInterface;

final class AuthSchema
{
    /**
     * @var array<string, array{
     *     primary: list<string>,
     *     columns: array<string, array{type: string, nullable?: bool}>,
     *     indexes: list<string>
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
                'family_id' => ['type' => 'string:255'],
                'parent_token_hash' => ['type' => 'string:255', 'nullable' => true],
                'revoked' => ['type' => 'bool'],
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
            'indexes' => ['user_id', 'expires_at'],
        ],
        TableNames::EMAIL_VERIFICATION_TOKENS => [
            'primary' => ['token_hash'],
            'columns' => [
                'token_hash' => ['type' => 'string:255'],
                'user_id' => ['type' => 'string:255'],
                'expires_at' => ['type' => 'bigint'],
                'created_at' => ['type' => 'bigint'],
            ],
            'indexes' => ['user_id', 'expires_at'],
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
            $statements[] = $this->createTableSql($baseName, $definition, $driver);

            if ($driver === 'mysql') {
                continue;
            }

            $tableName = $this->tablePrefix . $baseName;
            $quotedTable = Dialect::quoteIdentifier($tableName, $driver);

            foreach ($definition['indexes'] as $column) {
                $indexName = $this->indexName($baseName, $column);
                $statements[] = 'CREATE INDEX IF NOT EXISTS ' . Dialect::quoteIdentifier($indexName, $driver)
                    . ' ON ' . $quotedTable . ' (' . Dialect::quoteIdentifier($column, $driver) . ')';
            }
        }

        return $this->sqlCache[$driver] = $statements;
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
     *     indexes: list<string>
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
}
