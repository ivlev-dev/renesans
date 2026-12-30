<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\TwoFactor;

use Closure;
use InvalidArgumentException;
use Renesans\AuthStorage\AbstractDatabaseStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Exception\DatabaseException;
use Renesans\Database\Exception\UniqueConstraintViolationException;
use Renesans\TwoFactor\TimeStepStoreInterface;
use Renesans\TwoFactor\TwoFactorException;

final class DatabaseTimeStepStore extends AbstractDatabaseStore implements TimeStepStoreInterface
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

    public function reserve(string $key, int $step, int $expiresAt): bool
    {
        self::assertKey($key);

        if ($step < 0) {
            throw new InvalidArgumentException('Time step must not be negative.');
        }

        $now = $this->now();

        if ($expiresAt <= $now) {
            return false;
        }

        $reservations = $this->table(TableNames::TWO_FACTOR_TIME_STEPS);
        $state = $this->table(TableNames::TWO_FACTOR_TIME_STEP_STATE);
        $stateKey = $this->column('time_key');
        $stateStep = $this->column('last_step');
        $reservationKey = $this->column('time_key');
        $reservationStep = $this->column('step');
        $reservationExpires = $this->column('expires_at');

        if ($this->driver() === 'mysql') {
            $stateInsertSql = $this->cachedSql(
                'reserve_state_insert',
                fn (): string => 'INSERT IGNORE INTO ' . $state . ' (' . $stateKey . ', ' . $stateStep . ')'
                    . ' VALUES (?, ?)',
            );
            $stateUpdateSql = $this->cachedSql(
                'reserve_state_update',
                fn (): string => 'UPDATE ' . $state . ' SET ' . $stateStep . ' = ?'
                    . ' WHERE ' . $stateKey . ' = ? AND ' . $stateStep . ' < ?',
            );
            $reservationInsertSql = $this->cachedSql(
                'reserve_step_insert',
                fn (): string => 'INSERT IGNORE INTO ' . $reservations . ' ('
                    . $reservationKey . ', ' . $reservationStep . ', ' . $reservationExpires . ')'
                    . ' VALUES (?, ?, ?)',
            );
            $reservationUpdateSql = $this->cachedSql(
                'reserve_step_update',
                fn (): string => 'UPDATE ' . $reservations . ' SET ' . $reservationExpires . ' = ?'
                    . ' WHERE ' . $reservationKey . ' = ? AND ' . $reservationStep . ' = ?'
                    . ' AND ' . $reservationExpires . ' <= ?',
            );

            try {
                return $this->connection->transaction(function () use (
                    $stateInsertSql,
                    $stateUpdateSql,
                    $reservationInsertSql,
                    $reservationUpdateSql,
                    $key,
                    $step,
                    $expiresAt,
                    $now,
                ): bool {
                    $advanced = $this->connection->execute($stateInsertSql, [$key, $step]);

                    if ($advanced->affectedRows() === 0) {
                        $advanced = $this->connection->execute($stateUpdateSql, [$step, $key, $step]);
                    }

                    if ($advanced->affectedRows() === 0) {
                        return false;
                    }

                    $reserved = $this->connection->execute($reservationInsertSql, [$key, $step, $expiresAt]);

                    if ($reserved->affectedRows() === 0) {
                        $reserved = $this->connection->execute(
                            $reservationUpdateSql,
                            [$expiresAt, $key, $step, $now],
                        );
                    }

                    if ($reserved->affectedRows() === 0) {
                        $this->connection->rollBack();

                        return false;
                    }

                    return true;
                });
            } catch (UniqueConstraintViolationException) {
                return false;
            } catch (DatabaseException $error) {
                throw new TwoFactorException('Failed to reserve time step: ' . $error->getMessage(), 0, $error);
            } catch (InvalidArgumentException $error) {
                throw new TwoFactorException('Stored time step reservation is corrupted.', 0, $error);
            }
        }

        $stateSql = $this->cachedSql(
            'reserve_state',
            fn (): string => 'INSERT INTO ' . $state . ' (' . $stateKey . ', ' . $stateStep . ')'
                . ' VALUES (?, ?) ON CONFLICT (' . $stateKey . ') DO UPDATE SET '
                . $stateStep . ' = excluded.' . $stateStep
                . ' WHERE ' . $state . '.' . $stateStep . ' < excluded.' . $stateStep,
        );
        $reservationSql = $this->cachedSql(
            'reserve_step',
            fn (): string => 'INSERT INTO ' . $reservations . ' ('
                . $reservationKey . ', ' . $reservationStep . ', ' . $reservationExpires . ')'
                . ' VALUES (?, ?, ?) ON CONFLICT (' . $reservationKey . ', ' . $reservationStep
                . ') DO UPDATE SET ' . $reservationExpires . ' = excluded.' . $reservationExpires
                . ' WHERE ' . $reservations . '.' . $reservationExpires . ' <= ?',
        );
        $reservationParams = [$key, $step, $expiresAt, $now];

        try {
            return $this->connection->transaction(function () use (
                $stateSql,
                $reservationSql,
                $reservationParams,
                $key,
                $step,
            ): bool {
                $advanced = $this->connection->execute($stateSql, [$key, $step]);

                if ($advanced->affectedRows() === 0) {
                    return false;
                }

                $reserved = $this->connection->execute($reservationSql, $reservationParams);

                if ($reserved->affectedRows() === 0) {
                    $this->connection->rollBack();

                    return false;
                }

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        } catch (DatabaseException $error) {
            throw new TwoFactorException('Failed to reserve time step: ' . $error->getMessage(), 0, $error);
        } catch (InvalidArgumentException $error) {
            throw new TwoFactorException('Stored time step reservation is corrupted.', 0, $error);
        }
    }

    public function cleanup(int $now): int
    {
        $reservations = $this->table(TableNames::TWO_FACTOR_TIME_STEPS);

        return $this->run(
            fn (): int => $this->connection->execute(
                'DELETE FROM ' . $reservations . ' WHERE ' . $this->column('expires_at') . ' <= ?',
                [$now],
            )->affectedRows(),
            'Failed to clean up time step reservations',
            TwoFactorException::class,
        );
    }

    public function lastUsed(string $key): ?int
    {
        self::assertKey($key);
        $state = $this->table(TableNames::TWO_FACTOR_TIME_STEP_STATE);

        $row = $this->run(
            fn (): ?array => $this->connection->query(
                'SELECT ' . $this->column('last_step') . ' FROM ' . $state
                . ' WHERE ' . $this->column('time_key') . ' = ?',
                [$key],
            )->first(),
            'Failed to read last used time step',
            TwoFactorException::class,
        );

        if ($row === null) {
            return null;
        }

        try {
            return self::decodeInt($row['last_step'] ?? null, 'last_step');
        } catch (InvalidArgumentException $error) {
            throw new TwoFactorException('Stored time step state is corrupted.', 0, $error);
        }
    }

    public function clear(): void
    {
        $reservations = $this->table(TableNames::TWO_FACTOR_TIME_STEPS);
        $state = $this->table(TableNames::TWO_FACTOR_TIME_STEP_STATE);

        $this->run(function () use ($reservations, $state): void {
            $this->connection->transaction(function () use ($reservations, $state): void {
                $this->connection->execute('DELETE FROM ' . $reservations);
                $this->connection->execute('DELETE FROM ' . $state);
            });
        }, 'Failed to clear time step state', TwoFactorException::class);
    }

    private static function assertKey(string $key): void
    {
        if ($key === '' || str_contains($key, "\0")) {
            throw new InvalidArgumentException('Time step key must be a non-empty string without null bytes.');
        }
    }
}
