<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\OAuth2\Server;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\FamilyRevokedException;
use Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface;
use Renesans\OAuth2\Server\Store\StoreException;

final class DatabaseRefreshTokenStore extends AbstractDatabaseStore implements RefreshTokenStoreInterface
{
    private const string FAMILY_GUARD_PREFIX = 'refresh-family-guard:';

    private const int FAMILY_GUARD_EXPIRES_AT = 9223372036854775807;

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        ConnectionInterface $connection,
        string $tablePrefix = '',
        ?Closure $clock = null,
    ) {
        parent::__construct($connection, $tablePrefix, $clock);
    }

    public function save(RefreshToken $token): void
    {
        if ($token->expiresAt <= $this->now()) {
            $this->deleteByHash($token->tokenHash);

            return;
        }

        try {
            $scopes = self::encodeJson($token->scopes->toArray());
        } catch (InvalidArgumentException $error) {
            throw new StoreException('Unable to encode OAuth2 refresh token payload', 0, $error);
        }

        $this->run(
            fn (): int => $this->connection->transaction(function () use ($token, $scopes): int {
                $this->ensureFamilyGuard($token->familyId);

                if ($this->lockFamilyGuard($token->familyId)) {
                    throw new FamilyRevokedException('Refresh token family has been revoked');
                }

                return $this->upsert(
                    TableNames::REFRESH_TOKENS,
                    [
                        'token_hash',
                        'client_id',
                        'user_id',
                        'scopes',
                        'expires_at',
                        'created_at',
                        'auth_time',
                        'family_id',
                        'parent_token_hash',
                        'revoked',
                        'dpop_jkt',
                    ],
                    [
                        $token->tokenHash,
                        $token->clientId,
                        $token->userId,
                        $scopes,
                        $token->expiresAt,
                        $token->createdAt,
                        $token->authTime,
                        $token->familyId,
                        $token->parentTokenHash,
                        self::boolToInt($token->isRevoked()),
                        $token->dpopJkt,
                    ],
                );
            }),
            'Failed to save OAuth2 refresh token',
            StoreException::class,
        );
    }

    public function findByHash(string $tokenHash): ?RefreshToken
    {
        if ($tokenHash === '') {
            return null;
        }

        $table = $this->table(TableNames::REFRESH_TOKENS);

        return $this->run(function () use ($table, $tokenHash): ?RefreshToken {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('token_hash') . ' = ?',
                [$tokenHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $token = $this->decode($row);

            if ($token === null || $token->isExpired($this->now())) {
                $this->deleteRow(TableNames::REFRESH_TOKENS, 'token_hash', $tokenHash);

                return null;
            }

            return $token;
        }, 'Failed to find OAuth2 refresh token', StoreException::class);
    }

    public function findByToken(string $token): ?RefreshToken
    {
        if ($token === '') {
            return null;
        }

        return $this->findByHash(TokenGenerator::hash($token));
    }

    public function consumeByHash(string $tokenHash): ?RefreshToken
    {
        if ($tokenHash === '') {
            return null;
        }

        $table = $this->table(TableNames::REFRESH_TOKENS);
        $hashColumn = $this->column('token_hash');
        $revokedColumn = $this->column('revoked');
        $expiresColumn = $this->column('expires_at');

        return $this->run(function () use ($table, $hashColumn, $revokedColumn, $expiresColumn, $tokenHash): ?RefreshToken {
            $now = $this->now();

            if ($this->driver() === 'pgsql') {
                $updateSql = $this->cachedSql(
                    'consume_refresh_token',
                    fn (): string => 'UPDATE ' . $table . ' SET ' . $revokedColumn . ' = ?'
                        . ' WHERE ' . $hashColumn . ' = ? AND ' . $revokedColumn . ' = ?'
                        . ' AND ' . $expiresColumn . ' > ? RETURNING *',
                );
                $row = $this->connection->execute($updateSql, [1, $tokenHash, 0, $now])->first();

                if ($row !== null) {
                    $token = $this->decode($row);

                    if ($token === null) {
                        $this->deleteRow(TableNames::REFRESH_TOKENS, 'token_hash', $tokenHash);

                        return null;
                    }

                    return $token;
                }

                $row = $this->connection->query(
                    'SELECT * FROM ' . $table . ' WHERE ' . $hashColumn . ' = ?',
                    [$tokenHash],
                )->first();

                if ($row === null) {
                    return null;
                }

                $token = $this->decode($row);

                if ($token === null || $token->isExpired($now)) {
                    $this->deleteRow(TableNames::REFRESH_TOKENS, 'token_hash', $tokenHash);
                }

                return null;
            }

            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $hashColumn . ' = ?',
                [$tokenHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $token = $this->decode($row);

            if ($token === null) {
                $this->deleteRow(TableNames::REFRESH_TOKENS, 'token_hash', $tokenHash);

                return null;
            }

            if ($token->isExpired($now)) {
                $this->deleteRow(TableNames::REFRESH_TOKENS, 'token_hash', $tokenHash);

                return null;
            }

            if ($token->isRevoked()) {
                return null;
            }

            $updated = $this->connection->execute(
                'UPDATE ' . $table . ' SET ' . $revokedColumn . ' = ?'
                . ' WHERE ' . $hashColumn . ' = ? AND ' . $revokedColumn . ' = ?'
                . ' AND ' . $expiresColumn . ' > ?',
                [1, $tokenHash, 0, $now],
            );

            if ($updated->affectedRows() !== 1) {
                return null;
            }

            $token->revoke();

            return $token;
        }, 'Failed to consume OAuth2 refresh token', StoreException::class);
    }

    public function revokeByHash(string $tokenHash): void
    {
        if ($tokenHash === '') {
            return;
        }

        $table = $this->table(TableNames::REFRESH_TOKENS);

        $this->run(
            fn (): mixed => $this->connection->execute(
                'UPDATE ' . $table . ' SET ' . $this->column('revoked') . ' = ?'
                . ' WHERE ' . $this->column('token_hash') . ' = ?',
                [1, $tokenHash],
            ),
            'Failed to revoke OAuth2 refresh token',
            StoreException::class,
        );
    }

    public function revokeByToken(string $token): void
    {
        if ($token === '') {
            return;
        }

        $this->revokeByHash(TokenGenerator::hash($token));
    }

    public function revokeFamily(string $familyId): void
    {
        if ($familyId === '') {
            return;
        }

        $table = $this->table(TableNames::REFRESH_TOKENS);

        $this->run(
            fn (): mixed => $this->connection->transaction(function () use ($table, $familyId): void {
                $this->ensureFamilyGuard($familyId);
                $this->lockFamilyGuard($familyId);
                $this->connection->execute(
                    'UPDATE ' . $table . ' SET ' . $this->column('revoked') . ' = ?'
                    . ' WHERE ' . $this->column('family_id') . ' = ?',
                    [1, $familyId],
                );
            }),
            'Failed to revoke OAuth2 refresh token family',
            StoreException::class,
        );
    }

    public function deleteByHash(string $tokenHash): void
    {
        if ($tokenHash === '') {
            return;
        }

        $this->run(
            fn (): mixed => $this->deleteRow(TableNames::REFRESH_TOKENS, 'token_hash', $tokenHash),
            'Failed to delete OAuth2 refresh token',
            StoreException::class,
        );
    }

    public function purge(): void
    {
        $table = $this->table(TableNames::REFRESH_TOKENS);

        $this->run(function () use ($table): void {
            $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$this->now()],
            );

            $rows = $this->connection->query('SELECT * FROM ' . $table)->rows();
            $corrupt = [];

            foreach ($rows as $row) {
                if ($this->decode($row) !== null) {
                    continue;
                }

                $tokenHash = $row['token_hash'] ?? null;

                if (is_string($tokenHash)) {
                    $corrupt[] = $tokenHash;
                }
            }

            $this->deleteByKeys(TableNames::REFRESH_TOKENS, 'token_hash', $corrupt);
        }, 'Failed to purge OAuth2 refresh tokens', StoreException::class);
    }

    public function count(): int
    {
        $this->purge();

        $table = $this->table(TableNames::REFRESH_TOKENS);
        $sql = $this->cachedSql(
            'count_refresh_tokens_without_guards',
            fn (): string => 'SELECT COUNT(*) AS aggregate FROM ' . $table
                . ' WHERE ' . $this->column('token_hash') . ' NOT LIKE ?',
        );

        return $this->run(function () use ($sql): int {
            $row = $this->connection->query($sql, [self::FAMILY_GUARD_PREFIX . '%'])->first();

            if ($row === null) {
                return 0;
            }

            return self::decodeInt($row['aggregate'] ?? null, 'aggregate');
        }, 'Failed to count OAuth2 refresh tokens', StoreException::class);
    }

    private function ensureFamilyGuard(string $familyId): void
    {
        $table = $this->table(TableNames::REFRESH_TOKENS);
        $prefix = 'INSERT INTO ' . $table . ' ('
            . implode(', ', [
                $this->column('token_hash'),
                $this->column('client_id'),
                $this->column('user_id'),
                $this->column('scopes'),
                $this->column('expires_at'),
                $this->column('created_at'),
                $this->column('family_id'),
                $this->column('parent_token_hash'),
                $this->column('revoked'),
            ])
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)';
        $sql = $this->cachedSql(
            'insert_refresh_family_guard:' . $this->driver(),
            fn (): string => $this->driver() === 'mysql'
                ? $prefix . ' ON DUPLICATE KEY UPDATE ' . $this->column('token_hash') . ' = '
                    . $this->column('token_hash')
                : $prefix . ' ON CONFLICT (' . $this->column('token_hash') . ') DO NOTHING',
        );

        $this->connection->execute($sql, [
            $this->familyGuardTokenHash($familyId),
            '',
            null,
            '[]',
            self::FAMILY_GUARD_EXPIRES_AT,
            $this->now(),
            $familyId,
            null,
            0,
        ]);
    }

    private function lockFamilyGuard(string $familyId): bool
    {
        $table = $this->table(TableNames::REFRESH_TOKENS);
        $suffix = $this->driver() === 'sqlite' ? '' : ' FOR UPDATE';
        $sql = $this->cachedSql(
            'lock_refresh_family_guard:' . $this->driver(),
            fn (): string => 'SELECT ' . $this->column('revoked') . ' FROM ' . $table
                . ' WHERE ' . $this->column('token_hash') . ' = ?' . $suffix,
        );
        $row = $this->connection->query($sql, [$this->familyGuardTokenHash($familyId)])->first();

        if ($row === null) {
            throw new StoreException('OAuth2 refresh token family guard is missing');
        }

        return self::decodeBool($row['revoked'] ?? null, 'revoked');
    }

    private function familyGuardTokenHash(string $familyId): string
    {
        return self::FAMILY_GUARD_PREFIX . hash('sha256', $familyId);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(array $row): ?RefreshToken
    {
        try {
            $scopeList = self::decodeStringList($row['scopes'] ?? null, 'scopes');

            return new RefreshToken(
                tokenHash: self::decodeString($row['token_hash'] ?? null, 'token_hash'),
                clientId: self::decodeString($row['client_id'] ?? null, 'client_id'),
                userId: self::decodeNullableString($row['user_id'] ?? null, 'user_id'),
                scopes: ScopeSet::fromArray($scopeList),
                expiresAt: self::decodeInt($row['expires_at'] ?? null, 'expires_at'),
                createdAt: self::decodeInt($row['created_at'] ?? null, 'created_at'),
                familyId: self::decodeString($row['family_id'] ?? null, 'family_id'),
                parentTokenHash: self::decodeNullableString($row['parent_token_hash'] ?? null, 'parent_token_hash'),
                revoked: self::decodeBool($row['revoked'] ?? null, 'revoked'),
                dpopJkt: self::decodeNullableString(
                    self::decodeRequiredField($row, 'dpop_jkt'),
                    'dpop_jkt',
                ),
                authTime: self::decodeNullableInt(
                    self::decodeRequiredField($row, 'auth_time'),
                    'auth_time',
                ),
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
