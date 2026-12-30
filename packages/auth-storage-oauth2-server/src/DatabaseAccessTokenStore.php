<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\OAuth2\Server;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;
use Renesans\OAuth2\Server\Store\FamilyRevokedException;
use Renesans\OAuth2\Server\Store\StoreException;

final class DatabaseAccessTokenStore extends AbstractDatabaseStore implements AccessTokenStoreInterface
{
    private const string FAMILY_GUARD_PREFIX = 'access-family-guard:';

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

    public function save(AccessToken $token): void
    {
        if ($token->expiresAt <= $this->now()) {
            $this->deleteByHash($token->tokenHash);

            return;
        }

        try {
            $scopes = self::encodeJson($token->scopes->toArray());
        } catch (InvalidArgumentException $error) {
            throw new StoreException('Unable to encode OAuth2 access token payload', 0, $error);
        }

        $this->run(
            fn (): int => $this->connection->transaction(function () use ($token, $scopes): int {
                $familyId = $token->familyId;

                if ($familyId !== null && $familyId !== '') {
                    $this->ensureFamilyGuard($familyId);

                    if ($this->lockFamilyGuard($familyId)) {
                        throw new FamilyRevokedException('Access token family has been revoked');
                    }
                }

                return $this->upsert(
                    TableNames::ACCESS_TOKENS,
                    [
                        'token_hash',
                        'client_id',
                        'user_id',
                        'scopes',
                        'expires_at',
                        'created_at',
                        'token_type',
                        'jti',
                        'family_id',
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
                        $token->tokenType,
                        $token->jti,
                        $token->familyId,
                        self::boolToInt($token->isRevoked()),
                        $token->dpopJkt,
                    ],
                );
            }),
            'Failed to save OAuth2 access token',
            StoreException::class,
        );
    }

    public function findByHash(string $tokenHash): ?AccessToken
    {
        if ($tokenHash === '') {
            return null;
        }

        $table = $this->table(TableNames::ACCESS_TOKENS);

        return $this->run(function () use ($table, $tokenHash): ?AccessToken {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('token_hash') . ' = ?',
                [$tokenHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $token = $this->decode($row);

            if ($token === null || $token->isExpired($this->now())) {
                $this->deleteRow(TableNames::ACCESS_TOKENS, 'token_hash', $tokenHash);

                return null;
            }

            return $token;
        }, 'Failed to find OAuth2 access token', StoreException::class);
    }

    public function findByToken(string $token): ?AccessToken
    {
        if ($token === '') {
            return null;
        }

        return $this->findByHash(TokenGenerator::hash($token));
    }

    public function revokeByHash(string $tokenHash): void
    {
        if ($tokenHash === '') {
            return;
        }

        $table = $this->table(TableNames::ACCESS_TOKENS);

        $this->run(
            fn (): mixed => $this->connection->execute(
                'UPDATE ' . $table . ' SET ' . $this->column('revoked') . ' = ?'
                . ' WHERE ' . $this->column('token_hash') . ' = ?',
                [1, $tokenHash],
            ),
            'Failed to revoke OAuth2 access token',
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

        $table = $this->table(TableNames::ACCESS_TOKENS);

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
            'Failed to revoke OAuth2 access token family',
            StoreException::class,
        );
    }

    public function deleteByHash(string $tokenHash): void
    {
        if ($tokenHash === '') {
            return;
        }

        $this->run(
            fn (): mixed => $this->deleteRow(TableNames::ACCESS_TOKENS, 'token_hash', $tokenHash),
            'Failed to delete OAuth2 access token',
            StoreException::class,
        );
    }

    public function purge(): void
    {
        $table = $this->table(TableNames::ACCESS_TOKENS);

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

            $this->deleteByKeys(TableNames::ACCESS_TOKENS, 'token_hash', $corrupt);
        }, 'Failed to purge OAuth2 access tokens', StoreException::class);
    }

    public function count(): int
    {
        $this->purge();

        $table = $this->table(TableNames::ACCESS_TOKENS);
        $sql = $this->cachedSql(
            'count_access_tokens_without_guards',
            fn (): string => 'SELECT COUNT(*) AS aggregate FROM ' . $table
                . ' WHERE ' . $this->column('token_hash') . ' NOT LIKE ?',
        );

        return $this->run(function () use ($sql): int {
            $row = $this->connection->query($sql, [self::FAMILY_GUARD_PREFIX . '%'])->first();

            if ($row === null) {
                return 0;
            }

            return self::decodeInt($row['aggregate'] ?? null, 'aggregate');
        }, 'Failed to count OAuth2 access tokens', StoreException::class);
    }

    private function ensureFamilyGuard(string $familyId): void
    {
        $table = $this->table(TableNames::ACCESS_TOKENS);
        $prefix = 'INSERT INTO ' . $table . ' ('
            . implode(', ', [
                $this->column('token_hash'),
                $this->column('client_id'),
                $this->column('user_id'),
                $this->column('scopes'),
                $this->column('expires_at'),
                $this->column('created_at'),
                $this->column('token_type'),
                $this->column('jti'),
                $this->column('family_id'),
                $this->column('revoked'),
            ])
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
        $sql = $this->cachedSql(
            'insert_access_family_guard:' . $this->driver(),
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
            'Bearer',
            null,
            $familyId,
            0,
        ]);
    }

    private function lockFamilyGuard(string $familyId): bool
    {
        $table = $this->table(TableNames::ACCESS_TOKENS);
        $suffix = $this->driver() === 'sqlite' ? '' : ' FOR UPDATE';
        $sql = $this->cachedSql(
            'lock_access_family_guard:' . $this->driver(),
            fn (): string => 'SELECT ' . $this->column('revoked') . ' FROM ' . $table
                . ' WHERE ' . $this->column('token_hash') . ' = ?' . $suffix,
        );
        $row = $this->connection->query($sql, [$this->familyGuardTokenHash($familyId)])->first();

        if ($row === null) {
            throw new StoreException('OAuth2 access token family guard is missing');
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
    private function decode(array $row): ?AccessToken
    {
        try {
            $scopeList = self::decodeStringList($row['scopes'] ?? null, 'scopes');

            return new AccessToken(
                tokenHash: self::decodeString($row['token_hash'] ?? null, 'token_hash'),
                clientId: self::decodeString($row['client_id'] ?? null, 'client_id'),
                userId: self::decodeNullableString($row['user_id'] ?? null, 'user_id'),
                scopes: ScopeSet::fromArray($scopeList),
                expiresAt: self::decodeInt($row['expires_at'] ?? null, 'expires_at'),
                createdAt: self::decodeInt($row['created_at'] ?? null, 'created_at'),
                tokenType: self::decodeString($row['token_type'] ?? null, 'token_type'),
                jti: self::decodeNullableString($row['jti'] ?? null, 'jti'),
                familyId: self::decodeNullableString($row['family_id'] ?? null, 'family_id'),
                revoked: self::decodeBool($row['revoked'] ?? null, 'revoked'),
                dpopJkt: self::decodeNullableString(
                    self::decodeRequiredField($row, 'dpop_jkt'),
                    'dpop_jkt',
                ),
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
