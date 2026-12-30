<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Auth;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Auth\AuthException;
use Renesans\Auth\RememberToken;
use Renesans\Auth\RememberTokenConsumeResult;
use Renesans\Auth\RememberTokenStoreInterface;
use Renesans\Database\ConnectionInterface;

final class DatabaseRememberTokenStore extends AbstractDatabaseStore implements RememberTokenStoreInterface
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

    public function find(string $selector): ?RememberToken
    {
        if ($selector === '' || str_contains($selector, "\0")) {
            return null;
        }

        $table = $this->table(TableNames::REMEMBER_TOKENS);

        return $this->run(function () use ($table, $selector): ?RememberToken {
            $row = $this->connection->query(
                'SELECT * FROM ' . $table . ' WHERE ' . $this->column('selector') . ' = ?',
                [$selector],
            )->first();

            if ($row === null) {
                return null;
            }

            $token = $this->decode($selector, $row);

            if ($token === null || $token->isExpired($this->now())) {
                $this->deleteRow(TableNames::REMEMBER_TOKENS, 'selector', $selector);

                return null;
            }

            return $token;
        }, 'Failed to find remember token', AuthException::class);
    }

    public function consume(string $selector, string $validatorHash, int $now): RememberTokenConsumeResult
    {
        if ($selector === '' || str_contains($selector, "\0") || $validatorHash === '') {
            return RememberTokenConsumeResult::rejected();
        }

        return $this->run(function () use ($selector, $validatorHash, $now): RememberTokenConsumeResult {
            $result = $this->connection->transaction(function () use ($selector, $validatorHash, $now): ?RememberTokenConsumeResult {
                $table = $this->table(TableNames::REMEMBER_TOKENS);

                $row = $this->connection->query(
                    'SELECT * FROM ' . $table . ' WHERE ' . $this->column('selector') . ' = ?',
                    [$selector],
                )->first();

                if ($row === null) {
                    return null;
                }

                $token = $this->decode($selector, $row);

                if ($token === null) {
                    $this->deleteRow(TableNames::REMEMBER_TOKENS, 'selector', $selector);

                    return RememberTokenConsumeResult::rejected();
                }

                if ($token->isExpired($now)) {
                    $this->deleteRow(TableNames::REMEMBER_TOKENS, 'selector', $selector);

                    return RememberTokenConsumeResult::rejected();
                }

                if (!hash_equals($token->getValidatorHash(), $validatorHash)) {
                    return RememberTokenConsumeResult::rejected();
                }

                $deleted = $this->connection->execute(
                    'DELETE FROM ' . $table
                    . ' WHERE ' . $this->column('selector') . ' = ?'
                    . ' AND ' . $this->column('validator_hash') . ' = ?',
                    [$selector, $validatorHash],
                );

                if ($deleted->affectedRows() !== 1) {
                    return null;
                }

                $this->upsert(
                    TableNames::REMEMBER_TOKEN_CONSUMED,
                    ['selector', 'user_id', 'validator_hash', 'expires_at'],
                    [$selector, $token->getUserId(), $token->getValidatorHash(), $token->getExpiresAt()],
                    ['user_id', 'validator_hash', 'expires_at'],
                );

                return RememberTokenConsumeResult::consumed($token);
            });

            return $result ?? $this->reuseOrRejected($selector, $validatorHash, $now);
        }, 'Failed to consume remember token', AuthException::class);
    }

    public function save(RememberToken $token): void
    {
        $selector = $token->getSelector();

        if ($selector === '' || str_contains($selector, "\0")) {
            throw new InvalidArgumentException('Remember token selector must not contain null bytes.');
        }

        if ($token->getExpiresAt() - $this->now() <= 0) {
            $this->delete($selector);

            return;
        }

        $this->run(function () use ($token, $selector): int {
            $this->deleteByColumn(TableNames::REMEMBER_TOKEN_CONSUMED, 'selector', $selector);

            return $this->upsert(
                TableNames::REMEMBER_TOKENS,
                ['selector', 'user_id', 'validator_hash', 'expires_at'],
                [
                    $token->getSelector(),
                    $token->getUserId(),
                    $token->getValidatorHash(),
                    $token->getExpiresAt(),
                ],
            );
        }, 'Failed to save remember token', AuthException::class);
    }

    public function delete(string $selector): void
    {
        if ($selector === '' || str_contains($selector, "\0")) {
            return;
        }

        $this->run(function () use ($selector): int {
            $this->deleteRow(TableNames::REMEMBER_TOKENS, 'selector', $selector);

            return $this->deleteRow(TableNames::REMEMBER_TOKEN_CONSUMED, 'selector', $selector);
        }, 'Failed to delete remember token', AuthException::class);
    }

    public function deleteForUser(string $userId): void
    {
        if ($userId === '') {
            return;
        }

        $this->run(function () use ($userId): int {
            return $this->connection->transaction(function () use ($userId): int {
                return $this->deleteByColumn(TableNames::REMEMBER_TOKENS, 'user_id', $userId)
                    + $this->deleteByColumn(TableNames::REMEMBER_TOKEN_CONSUMED, 'user_id', $userId);
            });
        }, 'Failed to delete remember tokens for user', AuthException::class);
    }

    public function gc(int $now): int
    {
        if ($now < 0) {
            throw new InvalidArgumentException('Remember token GC timestamp must not be negative.');
        }

        $table = $this->table(TableNames::REMEMBER_TOKENS);
        $consumedTable = $this->table(TableNames::REMEMBER_TOKEN_CONSUMED);

        return $this->run(function () use ($table, $consumedTable, $now): int {
            $this->connection->execute(
                'DELETE FROM ' . $consumedTable . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$now],
            );
            $deleted = $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$now],
            );
            $rows = $this->connection->query('SELECT * FROM ' . $table)->rows();
            $corrupt = [];

            foreach ($rows as $row) {
                $selector = $row['selector'] ?? null;

                if (!is_string($selector) || $this->decode($selector, $row) !== null) {
                    continue;
                }

                $corrupt[] = $selector;
            }

            return $deleted->affectedRows()
                + $this->deleteByKeys(TableNames::REMEMBER_TOKENS, 'selector', $corrupt);
        }, 'Failed to garbage collect remember tokens', AuthException::class);
    }

    public function count(): int
    {
        $table = $this->table(TableNames::REMEMBER_TOKENS);

        return $this->run(function () use ($table): int {
            $this->connection->execute(
                'DELETE FROM ' . $table . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$this->now()],
            );

            return $this->countRows(TableNames::REMEMBER_TOKENS);
        }, 'Failed to count remember tokens', AuthException::class);
    }

    private function reuseOrRejected(string $selector, string $validatorHash, int $now): RememberTokenConsumeResult
    {
        $table = $this->table(TableNames::REMEMBER_TOKEN_CONSUMED);
        $row = $this->connection->query(
            'SELECT * FROM ' . $table . ' WHERE ' . $this->column('selector') . ' = ?',
            [$selector],
        )->first();

        if ($row === null) {
            return RememberTokenConsumeResult::rejected();
        }

        try {
            $userId = self::decodeString($row['user_id'] ?? null, 'user_id');
            $expiresAt = self::decodeInt($row['expires_at'] ?? null, 'expires_at');
            $storedValidatorHash = self::decodeNullableString(
                $row['validator_hash'] ?? null,
                'validator_hash',
            );
        } catch (InvalidArgumentException) {
            $this->deleteRow(TableNames::REMEMBER_TOKEN_CONSUMED, 'selector', $selector);

            return RememberTokenConsumeResult::rejected();
        }

        if ($expiresAt <= $now) {
            $this->deleteRow(TableNames::REMEMBER_TOKEN_CONSUMED, 'selector', $selector);

            return RememberTokenConsumeResult::rejected();
        }

        if ($storedValidatorHash === null || $storedValidatorHash === '' || !hash_equals($storedValidatorHash, $validatorHash)) {
            return RememberTokenConsumeResult::rejected();
        }

        return RememberTokenConsumeResult::reused($userId);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function decode(string $selector, array $row): ?RememberToken
    {
        try {
            return new RememberToken(
                selector: $selector,
                userId: self::decodeString($row['user_id'] ?? null, 'user_id'),
                validatorHash: self::decodeString($row['validator_hash'] ?? null, 'validator_hash'),
                expiresAt: self::decodeInt($row['expires_at'] ?? null, 'expires_at'),
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
