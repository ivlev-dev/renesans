<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Auth;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Auth\ApiToken;
use Renesans\Auth\ApiTokenStoreInterface;
use Renesans\Auth\AuthException;
use Renesans\Database\ConnectionInterface;

final class DatabaseApiTokenStore extends AbstractDatabaseStore implements ApiTokenStoreInterface
{
    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        ConnectionInterface $connection,
        string $tablePrefix = '',
        ?Closure $clock = null,
        private readonly int $touchIntervalSeconds = 60,
    ) {
        if ($this->touchIntervalSeconds < 0) {
            throw new InvalidArgumentException('API token touch interval must not be negative.');
        }

        parent::__construct($connection, $tablePrefix, $clock);
    }

    public function save(ApiToken $token): void
    {
        if (str_contains($token->id, "\0")) {
            throw new InvalidArgumentException('API token id must not contain null bytes.');
        }

        if ($token->expiresAt !== null && $token->expiresAt <= $this->now()) {
            $this->deleteById($token->id);

            return;
        }

        try {
            $permissions = self::encodeJson($token->permissions);
            $metadata = self::encodeJson($token->metadata);
        } catch (InvalidArgumentException $error) {
            throw new AuthException('Unable to encode API token payload.', 0, $error);
        }

        $this->run(
            fn (): int => $this->upsert(
                TableNames::API_TOKENS,
                [
                    'id',
                    'name',
                    'user_id',
                    'permissions',
                    'expires_at',
                    'last_used_at',
                    'revoked_at',
                    'created_at',
                    'metadata',
                    'token_hash',
                    'fingerprint',
                ],
                [
                    $token->id,
                    $token->name,
                    $token->userId,
                    $permissions,
                    $token->expiresAt,
                    $token->lastUsedAt,
                    $token->revokedAt,
                    $token->createdAt,
                    $metadata,
                    $token->tokenHash,
                    $token->fingerprint,
                ],
            ),
            'Failed to save API token',
            AuthException::class,
        );
    }

    public function findBySelector(string $selector): ?ApiToken
    {
        if ($selector === '' || str_contains($selector, "\0")) {
            return null;
        }

        $table = $this->table(TableNames::API_TOKENS);

        return $this->run(function () use ($table, $selector): ?ApiToken {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('id') . ' = ?',
                [$selector],
            )->first();

            if ($row === null) {
                return null;
            }

            $token = $this->decode($row);

            if ($token === null || $token->isExpired($this->now())) {
                $this->deleteRow(TableNames::API_TOKENS, 'id', $selector);

                return null;
            }

            return $token;
        }, 'Failed to find API token', AuthException::class);
    }

    public function findById(string $id): ?ApiToken
    {
        return $this->findBySelector($id);
    }

    public function listForUser(string $userId): array
    {
        if ($userId === '') {
            return [];
        }

        $table = $this->table(TableNames::API_TOKENS);

        return $this->run(function () use ($table, $userId): array {
            $rows = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('user_id') . ' = ?'
                . ' ORDER BY ' . $this->column('created_at') . ' ASC, ' . $this->column('id') . ' ASC',
                [$userId],
            )->rows();

            $result = [];
            $stale = [];
            $now = $this->now();

            foreach ($rows as $row) {
                $token = $this->decode($row);
                $id = $row['id'] ?? null;

                if ($token === null || $token->isExpired($now)) {
                    if (is_string($id)) {
                        $stale[] = $id;
                    }

                    continue;
                }

                $result[] = $token;
            }

            $this->deleteByKeys(TableNames::API_TOKENS, 'id', $stale);

            return $result;
        }, 'Failed to list API tokens for user', AuthException::class);
    }

    public function revoke(string $id, int $revokedAt): ?ApiToken
    {
        $table = $this->table(TableNames::API_TOKENS);

        return $this->run(function () use ($table, $id, $revokedAt): ?ApiToken {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('id') . ' = ?',
                [$id],
            )->first();

            if ($row === null) {
                return null;
            }

            $token = $this->decode($row);

            if ($token === null || $token->isExpired($this->now())) {
                $this->deleteRow(TableNames::API_TOKENS, 'id', $id);

                return null;
            }

            if ($token->isRevoked()) {
                return $token;
            }

            $revoked = $token->withRevokedAt($revokedAt);
            $updated = $this->connection->execute(
                'UPDATE ' . $table . ' SET ' . $this->column('revoked_at') . ' = ?'
                . ' WHERE ' . $this->column('id') . ' = ? AND '
                . $this->column('revoked_at') . ' IS NULL',
                [$revokedAt, $id],
            );

            if ($updated->affectedRows() === 1) {
                return $revoked;
            }

            $current = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('id') . ' = ?',
                [$id],
            )->first();

            if ($current === null) {
                return null;
            }

            return $this->decode($current);
        }, 'Failed to revoke API token', AuthException::class);
    }

    public function revokeAllForUser(string $userId, int $revokedAt): int
    {
        $table = $this->table(TableNames::API_TOKENS);

        return $this->run(function () use ($table, $userId, $revokedAt): int {
            return $this->connection->transaction(function () use ($table, $userId, $revokedAt): int {
                $rows = $this->connection->query(
                    'SELECT * FROM ' . $table . ' WHERE ' . $this->column('user_id') . ' = ?',
                    [$userId],
                )->rows();
                $now = $this->now();
                $stale = [];
                $hasActive = false;

                foreach ($rows as $row) {
                    $token = $this->decode($row);
                    $id = $row['id'] ?? null;

                    if ($token === null || $token->isExpired($now)) {
                        if (is_string($id)) {
                            $stale[] = $id;
                        }

                        continue;
                    }

                    if (!$token->isRevoked()) {
                        $hasActive = true;
                    }
                }

                if ($hasActive && $revokedAt < 0) {
                    throw new InvalidArgumentException('API token revocation timestamp must not be negative.');
                }

                $this->deleteByKeys(TableNames::API_TOKENS, 'id', $stale);

                $updated = $this->connection->execute(
                    'UPDATE ' . $table . ' SET ' . $this->column('revoked_at') . ' = ?'
                    . ' WHERE ' . $this->column('user_id') . ' = ? AND '
                    . $this->column('revoked_at') . ' IS NULL'
                    . ' AND (' . $this->column('expires_at') . ' IS NULL OR '
                    . $this->column('expires_at') . ' > ?)',
                    [$revokedAt, $userId, $now],
                );

                return $updated->affectedRows();
            });
        }, 'Failed to revoke API tokens for user', AuthException::class);
    }

    public function touchLastUsed(string $id, int $lastUsedAt): void
    {
        if ($lastUsedAt < 0) {
            throw new InvalidArgumentException('API token last used timestamp must not be negative.');
        }

        if ($id === '' || str_contains($id, "\0")) {
            return;
        }

        $table = $this->table(TableNames::API_TOKENS);
        $threshold = $lastUsedAt - $this->touchIntervalSeconds;

        $this->run(function () use ($table, $id, $lastUsedAt, $threshold): void {
            $sql = $this->cachedSql(
                'touch_api_token_last_used',
                fn (): string => 'UPDATE ' . $table . ' SET ' . $this->column('last_used_at') . ' = ?'
                    . ' WHERE ' . $this->column('id') . ' = ?'
                    . ' AND (' . $this->column('last_used_at') . ' IS NULL OR '
                    . $this->column('last_used_at') . ' <= ?)'
                    . ' AND (' . $this->column('expires_at') . ' IS NULL OR '
                    . $this->column('expires_at') . ' > ?)',
            );

            $this->connection->execute($sql, [$lastUsedAt, $id, $threshold, $this->now()]);
        }, 'Failed to update API token last used timestamp', AuthException::class);
    }

    public function gc(int $now): int
    {
        if ($now < 0) {
            throw new InvalidArgumentException('API token GC timestamp must not be negative.');
        }

        $table = $this->table(TableNames::API_TOKENS);

        return $this->run(function () use ($table, $now): int {
            $deleted = $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' IS NOT NULL'
                . ' AND ' . $this->column('expires_at') . ' <= ?',
                [$now],
            );
            $rows = $this->connection->query('SELECT * FROM ' . $table)->rows();
            $corrupt = [];

            foreach ($rows as $row) {
                $id = $row['id'] ?? null;

                if (!is_string($id) || $this->decode($row) !== null) {
                    continue;
                }

                $corrupt[] = $id;
            }

            return $deleted->affectedRows()
                + $this->deleteByKeys(TableNames::API_TOKENS, 'id', $corrupt);
        }, 'Failed to garbage collect API tokens', AuthException::class);
    }

    public function count(): int
    {
        return $this->run(
            fn (): int => $this->countRows(TableNames::API_TOKENS),
            'Failed to count API tokens',
            AuthException::class,
        );
    }

    private function deleteById(string $id): void
    {
        $this->run(
            fn (): mixed => $this->deleteRow(TableNames::API_TOKENS, 'id', $id),
            'Failed to delete API token',
            AuthException::class,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(array $row): ?ApiToken
    {
        try {
            $permissions = self::decodeStringList($row['permissions'] ?? null, 'permissions', true);
            $metadataRaw = self::decodeJson($row['metadata'] ?? null);

            if (!is_array($metadataRaw)) {
                throw new InvalidArgumentException('Stored API token metadata is invalid.');
            }

            $metadata = [];

            foreach ($metadataRaw as $metaKey => $metaValue) {
                if (!is_string($metaKey) || $metaKey === '') {
                    throw new InvalidArgumentException('Stored API token metadata keys are invalid.');
                }

                $metadata[$metaKey] = $metaValue;
            }

            return new ApiToken(
                id: self::decodeString($row['id'] ?? null, 'id'),
                name: self::decodeString($row['name'] ?? null, 'name'),
                userId: self::decodeString($row['user_id'] ?? null, 'user_id'),
                permissions: $permissions,
                expiresAt: self::decodeNullableInt($row['expires_at'] ?? null, 'expires_at'),
                lastUsedAt: self::decodeNullableInt($row['last_used_at'] ?? null, 'last_used_at'),
                revokedAt: self::decodeNullableInt($row['revoked_at'] ?? null, 'revoked_at'),
                createdAt: self::decodeInt($row['created_at'] ?? null, 'created_at'),
                metadata: $metadata,
                tokenHash: self::decodeString($row['token_hash'] ?? null, 'token_hash'),
                fingerprint: self::decodeString($row['fingerprint'] ?? null, 'fingerprint'),
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
