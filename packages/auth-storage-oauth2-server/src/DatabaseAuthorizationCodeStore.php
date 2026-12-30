<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\OAuth2\Server;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Store\AuthorizationCodeStoreInterface;
use Renesans\OAuth2\Server\Store\StoreException;

final class DatabaseAuthorizationCodeStore extends AbstractDatabaseStore implements AuthorizationCodeStoreInterface
{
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

    public function save(AuthorizationCode $code): void
    {
        if ($code->expiresAt <= $this->now()) {
            $this->delete($code->codeHash);

            return;
        }

        try {
            $scopes = self::encodeJson($code->scopes->toArray());
        } catch (InvalidArgumentException $error) {
            throw new StoreException('Unable to encode OAuth2 authorization code payload', 0, $error);
        }

        $this->run(
            fn (): int => $this->upsert(
                TableNames::AUTHORIZATION_CODES,
                [
                    'code_hash',
                    'client_id',
                    'user_id',
                    'redirect_uri',
                    'scopes',
                    'expires_at',
                    'code_challenge',
                    'code_challenge_method',
                    'nonce',
                    'auth_time',
                    'created_at',
                    'used',
                    'dpop_jkt',
                ],
                [
                    $code->codeHash,
                    $code->clientId,
                    $code->userId,
                    $code->redirectUri,
                    $scopes,
                    $code->expiresAt,
                    $code->codeChallenge,
                    $code->codeChallengeMethod,
                    $code->nonce,
                    $code->authTime,
                    $code->createdAt,
                    self::boolToInt($code->isUsed()),
                    $code->dpopJkt,
                ],
            ),
            'Failed to save OAuth2 authorization code',
            StoreException::class,
        );
    }

    public function find(string $codeHash): ?AuthorizationCode
    {
        if ($codeHash === '') {
            return null;
        }

        $table = $this->table(TableNames::AUTHORIZATION_CODES);

        return $this->run(function () use ($table, $codeHash): ?AuthorizationCode {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('code_hash') . ' = ?',
                [$codeHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $code = $this->decode($row);

            if ($code === null || $code->isExpired($this->now())) {
                $this->deleteRow(TableNames::AUTHORIZATION_CODES, 'code_hash', $codeHash);

                return null;
            }

            return $code;
        }, 'Failed to find OAuth2 authorization code', StoreException::class);
    }

    public function consume(string $codeHash): ?AuthorizationCode
    {
        if ($codeHash === '') {
            return null;
        }

        $table = $this->table(TableNames::AUTHORIZATION_CODES);
        $hashColumn = $this->column('code_hash');
        $usedColumn = $this->column('used');

        return $this->run(function () use ($table, $hashColumn, $usedColumn, $codeHash): ?AuthorizationCode {
            $now = $this->now();

            if ($this->driver() === 'pgsql') {
                $updateSql = $this->cachedSql(
                    'consume_code',
                    fn (): string => 'UPDATE ' . $table . ' SET ' . $usedColumn . ' = ?'
                        . ' WHERE ' . $hashColumn . ' = ? AND ' . $usedColumn . ' = ?'
                        . ' AND ' . $this->column('expires_at') . ' > ? RETURNING *',
                );
                $row = $this->connection->execute($updateSql, [1, $codeHash, 0, $now])->first();

                if ($row !== null) {
                    $code = $this->decode($row);

                    if ($code === null) {
                        $this->deleteRow(TableNames::AUTHORIZATION_CODES, 'code_hash', $codeHash);

                        return null;
                    }

                    return $code;
                }

                $row = $this->connection->query(
                    'SELECT * FROM ' . $table . ' WHERE ' . $hashColumn . ' = ?',
                    [$codeHash],
                )->first();

                if ($row === null) {
                    return null;
                }

                $code = $this->decode($row);

                if ($code === null || $code->isExpired($now)) {
                    $this->deleteRow(TableNames::AUTHORIZATION_CODES, 'code_hash', $codeHash);
                }

                return null;
            }

            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $hashColumn . ' = ?',
                [$codeHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $code = $this->decode($row);

            if ($code === null) {
                $this->deleteRow(TableNames::AUTHORIZATION_CODES, 'code_hash', $codeHash);

                return null;
            }

            if ($code->isExpired($now)) {
                $this->deleteRow(TableNames::AUTHORIZATION_CODES, 'code_hash', $codeHash);

                return null;
            }

            if ($code->isUsed()) {
                return null;
            }

            $updated = $this->connection->execute(
                'UPDATE ' . $table . ' SET ' . $usedColumn . ' = ?'
                . ' WHERE ' . $hashColumn . ' = ? AND ' . $usedColumn . ' = ?',
                [1, $codeHash, 0],
            );

            if ($updated->affectedRows() !== 1) {
                return null;
            }

            $code->markUsed();

            return $code;
        }, 'Failed to consume OAuth2 authorization code', StoreException::class);
    }

    public function delete(string $codeHash): void
    {
        if ($codeHash === '') {
            return;
        }

        $this->run(
            fn (): mixed => $this->deleteRow(TableNames::AUTHORIZATION_CODES, 'code_hash', $codeHash),
            'Failed to delete OAuth2 authorization code',
            StoreException::class,
        );
    }

    public function purge(): void
    {
        $table = $this->table(TableNames::AUTHORIZATION_CODES);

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

                $codeHash = $row['code_hash'] ?? null;

                if (is_string($codeHash)) {
                    $corrupt[] = $codeHash;
                }
            }

            $this->deleteByKeys(TableNames::AUTHORIZATION_CODES, 'code_hash', $corrupt);
        }, 'Failed to purge OAuth2 authorization codes', StoreException::class);
    }

    public function count(): int
    {
        $this->purge();

        return $this->run(
            fn (): int => $this->countRows(TableNames::AUTHORIZATION_CODES),
            'Failed to count OAuth2 authorization codes',
            StoreException::class,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(array $row): ?AuthorizationCode
    {
        try {
            $scopeList = self::decodeStringList($row['scopes'] ?? null, 'scopes');

            return new AuthorizationCode(
                codeHash: self::decodeString($row['code_hash'] ?? null, 'code_hash'),
                clientId: self::decodeString($row['client_id'] ?? null, 'client_id'),
                userId: self::decodeString($row['user_id'] ?? null, 'user_id'),
                redirectUri: self::decodeString($row['redirect_uri'] ?? null, 'redirect_uri'),
                scopes: ScopeSet::fromArray($scopeList),
                expiresAt: self::decodeInt($row['expires_at'] ?? null, 'expires_at'),
                codeChallenge: self::decodeNullableString($row['code_challenge'] ?? null, 'code_challenge'),
                codeChallengeMethod: self::decodeNullableString($row['code_challenge_method'] ?? null, 'code_challenge_method'),
                nonce: self::decodeNullableString($row['nonce'] ?? null, 'nonce'),
                authTime: self::decodeNullableInt($row['auth_time'] ?? null, 'auth_time'),
                createdAt: self::decodeInt($row['created_at'] ?? null, 'created_at'),
                used: self::decodeBool($row['used'] ?? null, 'used'),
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
