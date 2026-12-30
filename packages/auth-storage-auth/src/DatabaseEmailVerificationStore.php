<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Auth;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Auth\EmailVerificationException;
use Renesans\Auth\EmailVerificationStoreInterface;
use Renesans\Auth\EmailVerificationToken;
use Renesans\Database\ConnectionInterface;

final class DatabaseEmailVerificationStore extends AbstractDatabaseStore implements EmailVerificationStoreInterface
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

    public function save(EmailVerificationToken $token): void
    {
        if ($token->expiresAt <= $this->now()) {
            $this->deleteForUser($token->userId);

            return;
        }

        $this->run(function () use ($token): void {
            if ($this->hasUniqueIndex(TableNames::EMAIL_VERIFICATION_TOKENS, 'user_id')) {
                $this->upsert(
                    TableNames::EMAIL_VERIFICATION_TOKENS,
                    ['token_hash', 'user_id', 'expires_at', 'created_at', 'email'],
                    [$token->tokenHash, $token->userId, $token->expiresAt, $token->createdAt, $token->email],
                    ['token_hash', 'expires_at', 'created_at', 'email'],
                    ['user_id'],
                );

                return;
            }

            $this->connection->transaction(function () use ($token): void {
                $this->deleteByColumn(TableNames::EMAIL_VERIFICATION_TOKENS, 'user_id', $token->userId);
                $this->upsert(
                    TableNames::EMAIL_VERIFICATION_TOKENS,
                    ['token_hash', 'user_id', 'expires_at', 'created_at', 'email'],
                    [$token->tokenHash, $token->userId, $token->expiresAt, $token->createdAt, $token->email],
                    ['user_id', 'expires_at', 'created_at', 'email'],
                );
            });
        }, 'Failed to save email verification token', EmailVerificationException::class);
    }

    public function findByTokenHash(string $tokenHash): ?EmailVerificationToken
    {
        if ($tokenHash === '' || str_contains($tokenHash, "\0")) {
            return null;
        }

        $table = $this->table(TableNames::EMAIL_VERIFICATION_TOKENS);

        return $this->run(function () use ($table, $tokenHash): ?EmailVerificationToken {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('token_hash') . ' = ?',
                [$tokenHash],
            )->first();

            if ($row === null) {
                return null;
            }

            $token = $this->decode($tokenHash, $row);

            if ($token === null) {
                $this->deleteRow(TableNames::EMAIL_VERIFICATION_TOKENS, 'token_hash', $tokenHash);

                return null;
            }

            return $token;
        }, 'Failed to find email verification token', EmailVerificationException::class);
    }

    public function consume(string $tokenHash, int $now): ?EmailVerificationToken
    {
        if ($tokenHash === '' || str_contains($tokenHash, "\0")) {
            return null;
        }

        return $this->run(function () use ($tokenHash, $now): ?EmailVerificationToken {
            $row = $this->popRow(TableNames::EMAIL_VERIFICATION_TOKENS, 'token_hash', $tokenHash);

            if ($row === null) {
                return null;
            }

            $token = $this->decode($tokenHash, $row);

            if ($token === null || $token->isExpired($now)) {
                return null;
            }

            return $token;
        }, 'Failed to consume email verification token', EmailVerificationException::class);
    }

    public function deleteByTokenHash(string $tokenHash): bool
    {
        if ($tokenHash === '' || str_contains($tokenHash, "\0")) {
            return false;
        }

        return $this->run(
            fn (): bool => $this->deleteRow(TableNames::EMAIL_VERIFICATION_TOKENS, 'token_hash', $tokenHash) > 0,
            'Failed to delete email verification token',
            EmailVerificationException::class,
        );
    }

    public function deleteForUser(string $userId): void
    {
        if ($userId === '') {
            return;
        }

        $this->run(
            fn (): int => $this->deleteByColumn(TableNames::EMAIL_VERIFICATION_TOKENS, 'user_id', $userId),
            'Failed to delete email verification tokens for user',
            EmailVerificationException::class,
        );
    }

    public function gc(int $now): int
    {
        if ($now < 0) {
            throw new InvalidArgumentException('Email verification token GC timestamp must not be negative.');
        }

        $table = $this->table(TableNames::EMAIL_VERIFICATION_TOKENS);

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
                + $this->deleteByKeys(TableNames::EMAIL_VERIFICATION_TOKENS, 'token_hash', $corrupt);
        }, 'Failed to garbage collect email verification tokens', EmailVerificationException::class);
    }

    public function count(): int
    {
        $table = $this->table(TableNames::EMAIL_VERIFICATION_TOKENS);

        return $this->run(function () use ($table): int {
            $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$this->now()],
            );

            return $this->countRows(TableNames::EMAIL_VERIFICATION_TOKENS);
        }, 'Failed to count email verification tokens', EmailVerificationException::class);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(string $tokenHash, array $row): ?EmailVerificationToken
    {
        try {
            $email = self::decodeRequiredField($row, 'email');

            if ($email !== null && !is_string($email)) {
                throw new InvalidArgumentException('Stored email verification email must be a string.');
            }

            return new EmailVerificationToken(
                userId: self::decodeString($row['user_id'] ?? null, 'user_id'),
                tokenHash: $tokenHash,
                expiresAt: self::decodeInt($row['expires_at'] ?? null, 'expires_at'),
                createdAt: self::decodeInt($row['created_at'] ?? null, 'created_at'),
                email: $email,
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
