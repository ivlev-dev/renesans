<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\TwoFactor;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\TwoFactor\RecoveryCodeException;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RecoveryCodeStoreInterface;
use Renesans\TwoFactor\RecoveryCodesResult;

final class DatabaseRecoveryCodeStore extends AbstractDatabaseStore implements RecoveryCodeStoreInterface
{
    private const int MAX_CONSUME_ATTEMPTS = 1000;

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        ConnectionInterface $connection,
        private readonly RecoveryCodeManager $manager,
        string $tablePrefix = '',
        ?Closure $clock = null,
    ) {
        parent::__construct($connection, $tablePrefix, $clock);
    }

    public function store(string $userId, array $hashedCodes): void
    {
        self::assertUserId($userId);
        $normalized = self::normalizeHashes($hashedCodes);

        if ($normalized === []) {
            $this->clear($userId);

            return;
        }

        $payload = self::encode($normalized);

        $this->run(
            fn (): int => $this->upsert(
                TableNames::TWO_FACTOR_RECOVERY_CODES,
                ['user_id', 'hashes', 'updated_at'],
                [$userId, $payload, $this->now()],
            ),
            'Failed to store recovery codes',
            RecoveryCodeException::class,
        );
    }

    public function get(string $userId): array
    {
        self::assertUserId($userId);
        $table = $this->table(TableNames::TWO_FACTOR_RECOVERY_CODES);

        $row = $this->run(
            fn (): ?array => $this->connection->query(
                'SELECT ' . $this->column('hashes') . ' FROM ' . $table
                . ' WHERE ' . $this->column('user_id') . ' = ?',
                [$userId],
            )->first(),
            'Failed to read recovery codes',
            RecoveryCodeException::class,
        );

        if ($row === null) {
            return [];
        }

        return self::decode($row['hashes'] ?? null);
    }

    public function consume(string $userId, string $code): bool
    {
        self::assertUserId($userId);
        $table = $this->table(TableNames::TWO_FACTOR_RECOVERY_CODES);

        return $this->run(function () use ($table, $userId, $code): bool {
            $selectSql = $this->cachedSql(
                'select_recovery_hashes',
                fn (): string => 'SELECT ' . $this->column('hashes') . ' FROM ' . $table
                    . ' WHERE ' . $this->column('user_id') . ' = ?',
            );
            $updateSql = $this->cachedSql(
                'update_recovery_hashes',
                fn (): string => 'UPDATE ' . $table . ' SET ' . $this->column('hashes') . ' = ?, '
                    . $this->column('updated_at') . ' = ? WHERE ' . $this->column('user_id') . ' = ?'
                    . ' AND ' . $this->column('hashes') . ' = ?',
            );
            $deleteSql = $this->cachedSql(
                'delete_recovery_hashes',
                fn (): string => 'DELETE FROM ' . $table . ' WHERE ' . $this->column('user_id') . ' = ?'
                    . ' AND ' . $this->column('hashes') . ' = ?',
            );

            for ($attempt = 0; $attempt < self::MAX_CONSUME_ATTEMPTS; $attempt++) {
                $row = $this->connection->query($selectSql, [$userId])->first();

                if ($row === null) {
                    return false;
                }

                $raw = $row['hashes'] ?? null;
                $hashes = self::decode($raw);

                if ($hashes === []) {
                    return false;
                }

                $remaining = $this->manager->verifyAndConsume($code, $hashes);

                if ($remaining === null) {
                    return false;
                }

                if ($remaining === []) {
                    $deleted = $this->connection->execute($deleteSql, [$userId, $raw]);

                    if ($deleted->affectedRows() === 1) {
                        return true;
                    }

                    continue;
                }

                $updated = $this->connection->execute(
                    $updateSql,
                    [self::encode($remaining), $this->now(), $userId, $raw],
                );

                if ($updated->affectedRows() === 1) {
                    return true;
                }
            }

            throw new RecoveryCodeException('Unable to consume recovery code due to concurrent updates.');
        }, 'Failed to consume recovery code', RecoveryCodeException::class);
    }

    public function count(string $userId): int
    {
        return count($this->get($userId));
    }

    public function regenerate(string $userId, ?int $count = null): RecoveryCodesResult
    {
        self::assertUserId($userId);
        $result = $this->manager->generate($count);
        $this->store($userId, $result->hashedCodes);

        return $result;
    }

    public function clear(string $userId): void
    {
        self::assertUserId($userId);
        $this->run(
            fn (): mixed => $this->deleteRow(TableNames::TWO_FACTOR_RECOVERY_CODES, 'user_id', $userId),
            'Failed to clear recovery codes',
            RecoveryCodeException::class,
        );
    }

    public function has(string $userId): bool
    {
        return $this->count($userId) > 0;
    }

    /**
     * @param list<string> $hashes
     */
    private static function encode(array $hashes): string
    {
        try {
            return self::encodeJson($hashes);
        } catch (InvalidArgumentException $error) {
            throw new RecoveryCodeException('Unable to encode recovery codes.', 0, $error);
        }
    }

    /**
     * @return list<string>
     */
    private static function decode(mixed $raw): array
    {
        try {
            $decoded = self::decodeJson($raw);
        } catch (InvalidArgumentException $error) {
            throw new RecoveryCodeException('Stored recovery codes are corrupted.', 0, $error);
        }

        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new RecoveryCodeException('Stored recovery codes are corrupted.');
        }

        $result = [];

        foreach ($decoded as $hash) {
            if (!is_string($hash) || $hash === '') {
                throw new RecoveryCodeException('Stored recovery codes are corrupted.');
            }

            $result[] = $hash;
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $hashedCodes
     * @return list<string>
     */
    private static function normalizeHashes(array $hashedCodes): array
    {
        if (!array_is_list($hashedCodes)) {
            throw new InvalidArgumentException('Hashed recovery codes must be a list.');
        }

        $normalized = [];

        foreach ($hashedCodes as $hash) {
            if (!is_string($hash) || $hash === '') {
                throw new InvalidArgumentException('Hashed recovery codes must be non-empty strings.');
            }

            $normalized[] = $hash;
        }

        return $normalized;
    }

    private static function assertUserId(string $userId): void
    {
        if ($userId === '' || str_contains($userId, "\0")) {
            throw new InvalidArgumentException('User ID must be a non-empty string without null bytes.');
        }
    }
}
