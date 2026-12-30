<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Auth;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Auth\PasswordResetException;
use Renesans\Auth\PasswordResetStoreInterface;
use Renesans\Auth\PasswordResetToken;
use Renesans\Database\ConnectionInterface;

final class DatabasePasswordResetStore extends AbstractDatabaseStore implements PasswordResetStoreInterface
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

    public function save(PasswordResetToken $token): void
    {
        if ($token->expiresAt <= $this->now()) {
            $this->deleteForUser($token->userId);

            return;
        }

        $this->run(function () use ($token): void {
            if ($this->hasUniqueIndex(TableNames::PASSWORD_RESET_TOKENS, 'user_id')) {
                $this->upsert(
                    TableNames::PASSWORD_RESET_TOKENS,
                    ['token_hash', 'user_id', 'expires_at', 'created_at'],
                    [$token->tokenHash, $token->userId, $token->expiresAt, $token->createdAt],
                    ['token_hash', 'expires_at', 'created_at'],
                    ['user_id'],
                );

                return;
            }

            $this->connection->transaction(function () use ($token): void {
                $this->deleteByColumn(TableNames::PASSWORD_RESET_TOKENS, 'user_id', $token->userId);
                $this->upsert(
                    TableNames::PASSWORD_RESET_TOKENS,
                    ['token_hash', 'user_id', 'expires_at', 'created_at'],
                    [$token->tokenHash, $token->userId, $token->expiresAt, $token->createdAt],
                    ['user_id', 'expires_at', 'created_at'],
                );
            });
        }, 'Failed to save password reset token', PasswordResetException::class);
    }

    public function findByTokenHash(string $tokenHash): ?PasswordResetToken
    {
        if ($tokenHash === '' || str_contains($tokenHash, "\0")) {
            return null;
        }

        $table = $this->table(TableNames::PASSWORD_RESET_TOKENS);

        return $this->run(function () use ($table, $tokenHash): ?PasswordResetToken {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('token_hash') . ' = ?',
                [$tokenHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $token = $this->decode($tokenHash, $row);

            if ($token === null) {
                $this->deleteRow(TableNames::PASSWORD_RESET_TOKENS, 'token_hash', $tokenHash);

                return null;
            }

            return $token;
        }, 'Failed to find password reset token', PasswordResetException::class);
    }

    public function consume(string $tokenHash, int $now): ?PasswordResetToken
    {
        if ($tokenHash === '' || str_contains($tokenHash, "\0")) {
            return null;
        }

        return $this->run(function () use ($tokenHash, $now): ?PasswordResetToken {
            $row = $this->popRow(TableNames::PASSWORD_RESET_TOKENS, 'token_hash', $tokenHash);

            if ($row === null) {
                return null;
            }

            $token = $this->decode($tokenHash, $row);

            if ($token === null || $token->isExpired($now)) {
                return null;
            }

            return $token;
        }, 'Failed to consume password reset token', PasswordResetException::class);
    }

    public function deleteByTokenHash(string $tokenHash): bool
    {
        if ($tokenHash === '' || str_contains($tokenHash, "\0")) {
            return false;
        }

        return $this->run(
            fn (): bool => $this->deleteRow(TableNames::PASSWORD_RESET_TOKENS, 'token_hash', $tokenHash) > 0,
            'Failed to delete password reset token',
            PasswordResetException::class,
        );
    }

    public function deleteForUser(string $userId): void
    {
        if ($userId === '') {
            return;
        }

        $this->run(
            fn (): int => $this->deleteByColumn(TableNames::PASSWORD_RESET_TOKENS, 'user_id', $userId),
            'Failed to delete password reset tokens for user',
            PasswordResetException::class,
        );
    }

    public function gc(int $now): int
    {
        if ($now < 0) {
            throw new InvalidArgumentException('Password reset token GC timestamp must not be negative.');
        }

        $table = $this->table(TableNames::PASSWORD_RESET_TOKENS);

        return $this->run(function () use ($table, $now): int {
            $deleted = $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$now],
            );
            $rows = $this->connection->query('SELECT * FROM ' . $table)->rows();
            $corrupt = [];

            foreach ($rows as $row) {
                $tokenHash = $row['token_hash'] ?? null;

                if (!is_string($tokenHash) || $this->decode($tokenHash, $row) !== null) {
                    continue;
                }

                $corrupt[] = $tokenHash;
            }

            return $deleted->affectedRows()
                + $this->deleteByKeys(TableNames::PASSWORD_RESET_TOKENS, 'token_hash', $corrupt);
        }, 'Failed to garbage collect password reset tokens', PasswordResetException::class);
    }

    public function count(): int
    {
        $table = $this->table(TableNames::PASSWORD_RESET_TOKENS);

        return $this->run(function () use ($table): int {
            $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$this->now()],
            );

            return $this->countRows(TableNames::PASSWORD_RESET_TOKENS);
        }, 'Failed to count password reset tokens', PasswordResetException::class);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(string $tokenHash, array $row): ?PasswordResetToken
    {
        try {
            return new PasswordResetToken(
                userId: self::decodeString($row['user_id'] ?? null, 'user_id'),
                tokenHash: $tokenHash,
                expiresAt: self::decodeInt($row['expires_at'] ?? null, 'expires_at'),
                createdAt: self::decodeInt($row['created_at'] ?? null, 'created_at'),
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
