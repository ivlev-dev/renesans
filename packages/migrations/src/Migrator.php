<?php

declare(strict_types=1);

namespace Renesans\Migrations;

use InvalidArgumentException;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\CoroutineRunner;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Orm\Internal\SqlHelper;
use Throwable;

final class Migrator
{
    private readonly MigrationRepository $repository;

    private readonly MigrationLockInterface $lock;

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly MigrationLoader $loader,
        ?MigrationRepository $repository = null,
        ?MigrationLockInterface $lock = null,
        private readonly ?string $lockKey = 'renesans_migrations',
    ) {
        $this->repository = $repository ?? new MigrationRepository($connection);
        $this->lock = $lock ?? new MigrationLock();
    }

    public function getRepository(): MigrationRepository
    {
        return $this->repository;
    }

    public function getLoader(): MigrationLoader
    {
        return $this->loader;
    }

    /**
     * @return list<string>
     */
    public function pending(): array
    {
        return CoroutineRunner::run(fn (): array => $this->pendingVersions($this->loader->load()));
    }

    /**
     * Ensures the migrations journal table exists.
     */
    public function install(): void
    {
        CoroutineRunner::run(function (): void {
            $this->repository->ensureTable();
        });
    }

    /**
     * Drops all user tables and views in the current schema.
     *
     * @return list<string> Executed SQL statements.
     */
    public function wipe(): array
    {
        return CoroutineRunner::run(function (): array {
            $this->acquireLock();

            try {
                return (new SchemaWiper($this->connection))->wipe();
            } finally {
                $this->releaseLock();
            }
        });
    }

    /**
     * Drops the whole schema and runs all migrations again.
     *
     * @return list<array{version: string, name: string, status: string, executionMs: int, sql: ?list<string>}>
     */
    public function fresh(): array
    {
        return CoroutineRunner::run(function (): array {
            $this->acquireLock();

            try {
                (new SchemaWiper($this->connection))->wipe();

                return $this->migrateInternal(null, false, true);
            } finally {
                $this->releaseLock();
            }
        });
    }

    /**
     * Rolls back every applied migration regardless of its batch.
     *
     * @return list<array{version: string, name: string, status: string, executionMs: int, sql: ?list<string>}>
     */
    public function reset(): array
    {
        return CoroutineRunner::run(fn (): array => $this->resetInternal());
    }

    /**
     * Rolls back every applied migration and runs all migrations again.
     *
     * @return list<array{version: string, name: string, status: string, executionMs: int, sql: ?list<string>}>
     */
    public function refresh(): array
    {
        return CoroutineRunner::run(function (): array {
            $this->acquireLock();

            try {
                return array_merge(
                    $this->resetInternal(true),
                    $this->migrateInternal(null, false, true),
                );
            } finally {
                $this->releaseLock();
            }
        });
    }

    /**
     * @return list<array{version: string, name: string, status: string, executionMs: int, sql: ?list<string>}>
     */
    public function migrate(?int $limit = null, bool $dryRun = false): array
    {
        if ($limit !== null && $limit < 0) {
            throw new InvalidArgumentException('Migration limit must be greater than or equal to zero');
        }

        return CoroutineRunner::run(fn (): array => $this->migrateInternal($limit, $dryRun));
    }

    /**
     * @return list<array{version: string, name: string, status: string, executionMs: int, sql: ?list<string>}>
     */
    public function rollback(?int $steps = null, bool $dryRun = false): array
    {
        if ($steps !== null && $steps < 0) {
            throw new InvalidArgumentException('Rollback steps must be greater than or equal to zero');
        }

        return CoroutineRunner::run(fn (): array => $this->rollbackInternal($steps, $dryRun));
    }

    /**
     * @return list<array{
     *     version: string,
     *     name: string,
     *     status: string,
     *     batch: ?int,
     *     appliedAt: ?string,
     *     executionMs: ?int
     * }>
     */
    public function status(): array
    {
        return CoroutineRunner::run(function (): array {
            $migrations = $this->loader->load();
            $logged = $this->repository->exists() ? $this->repository->getRan() : [];
            $loggedByVersion = [];

            foreach ($logged as $record) {
                $loggedByVersion[$record['version']] = $record;
            }

            $versions = array_unique(array_merge(array_keys($migrations), array_keys($loggedByVersion)));
            sort($versions, \SORT_STRING);
            $result = [];

            foreach ($versions as $version) {
                $migration = $migrations[$version] ?? null;
                $record = $loggedByVersion[$version] ?? null;

                if ($migration !== null && $record !== null) {
                    $result[] = [
                        'version' => $version,
                        'name' => $record['name'],
                        'status' => 'applied',
                        'batch' => $record['batch'],
                        'appliedAt' => $record['appliedAt'],
                        'executionMs' => $record['executionMs'],
                    ];

                    continue;
                }

                if ($migration !== null) {
                    $result[] = [
                        'version' => $version,
                        'name' => $this->migrationName($version, $migration),
                        'status' => 'pending',
                        'batch' => null,
                        'appliedAt' => null,
                        'executionMs' => null,
                    ];

                    continue;
                }

                if ($record !== null) {
                    $result[] = [
                        'version' => $version,
                        'name' => $record['name'],
                        'status' => 'missing',
                        'batch' => $record['batch'],
                        'appliedAt' => $record['appliedAt'],
                        'executionMs' => $record['executionMs'],
                    ];
                }
            }

            return $result;
        });
    }

    /**
     * @return list<array{version: string, name: string, status: string, executionMs: int, sql: ?list<string>}>
     */
    private function migrateInternal(?int $limit, bool $dryRun, bool $lockHeld = false): array
    {
        $migrations = $this->loader->load();
        $pending = $this->pendingVersions($migrations);

        if ($pending === []) {
            if (!$dryRun) {
                $this->repository->ensureTable();
            }

            return [];
        }

        if ($limit !== null && $limit > 0) {
            $pending = array_slice($pending, 0, $limit);
        }

        if ($dryRun) {
            $records = [];

            foreach ($pending as $version) {
                $migration = $migrations[$version];
                $name = $this->migrationName($version, $migration);

                if (!$migration instanceof AbstractMigration) {
                    throw new MigrationException(
                        sprintf("Dry-run is only supported for AbstractMigration (version '%s')", $version),
                    );
                }

                $records[] = [
                    'version' => $version,
                    'name' => $name,
                    'status' => 'dry-run',
                    'executionMs' => 0,
                    'sql' => $migration->upSql(),
                ];
            }

            return $records;
        }

        if (!$lockHeld) {
            $this->acquireLock();
        }

        try {
            $this->repository->ensureTable();
            $pending = $this->pendingVersions($migrations);

            if ($pending === []) {
                return [];
            }

            if ($limit !== null && $limit > 0) {
                $pending = array_slice($pending, 0, $limit);
            }

            $batch = $this->repository->getNextBatch();
            $records = [];
            $transactional = $this->usesTransactionalDdl();

            foreach ($pending as $version) {
                $migration = $migrations[$version];
                $name = $this->migrationName($version, $migration);

                if ($this->repository->has($version)) {
                    $records[] = [
                        'version' => $version,
                        'name' => $name,
                        'status' => 'skipped',
                        'executionMs' => 0,
                        'sql' => null,
                    ];

                    continue;
                }

                $start = hrtime(true);
                $executionMs = 0;

                try {
                    if ($transactional) {
                        $this->connection->transaction(function (ConnectionInterface $connection) use (
                            $migration,
                            $version,
                            $name,
                            $batch,
                            $start,
                            &$executionMs,
                        ): void {
                            $migration->up($connection);
                            $executionMs = (int) round((hrtime(true) - $start) / 1_000_000);
                            $this->repository->log($version, $name, $batch, $executionMs);
                        });
                    } else {
                        $migration->up($this->connection);
                        $executionMs = (int) round((hrtime(true) - $start) / 1_000_000);
                        $this->repository->log($version, $name, $batch, $executionMs);
                    }
                } catch (Throwable $error) {
                    throw new MigrationException(
                        sprintf("Migration '%s' failed: %s", $version, $error->getMessage()),
                        0,
                        $error,
                    );
                }

                $records[] = [
                    'version' => $version,
                    'name' => $name,
                    'status' => 'migrated',
                    'executionMs' => $executionMs,
                    'sql' => null,
                ];
            }

            return $records;
        } finally {
            if (!$lockHeld) {
                $this->releaseLock();
            }
        }
    }

    /**
     * @return list<array{version: string, name: string, status: string, executionMs: int, sql: ?list<string>}>
     */
    private function rollbackInternal(?int $steps, bool $dryRun): array
    {
        if ($steps === 0) {
            return [];
        }

        return $this->rollbackRecords(fn (): array => $this->rollbackCandidates($steps), $dryRun);
    }

    /**
     * @return list<array{version: string, name: string, status: string, executionMs: int, sql: ?list<string>}>
     */
    private function resetInternal(bool $lockHeld = false): array
    {
        return $this->rollbackRecords(fn (): array => $this->resetCandidates(), false, $lockHeld);
    }

    /**
     * @return list<array{version: string, name: string, batch: int, appliedAt: string, executionMs: int}>
     */
    private function resetCandidates(): array
    {
        if (!$this->repository->exists()) {
            return [];
        }

        return array_reverse($this->repository->getRan());
    }

    /**
     * @param callable(): list<array{version: string, name: string, batch: int, appliedAt: string, executionMs: int}> $candidateProvider
     * @return list<array{version: string, name: string, status: string, executionMs: int, sql: ?list<string>}>
     */
    private function rollbackRecords(callable $candidateProvider, bool $dryRun, bool $lockHeld = false): array
    {
        $targets = $this->buildRollbackTargets($candidateProvider());

        if ($targets === []) {
            return [];
        }

        if ($dryRun) {
            $result = [];

            foreach ($targets as $target) {
                $record = $target['record'];
                $migration = $target['migration'];

                if (!$migration instanceof AbstractMigration) {
                    throw new MigrationException(
                        sprintf("Dry-run is only supported for AbstractMigration (version '%s')", $record['version']),
                    );
                }

                $result[] = [
                    'version' => $record['version'],
                    'name' => $record['name'],
                    'status' => 'dry-run',
                    'executionMs' => 0,
                    'sql' => $migration->downSql(),
                ];
            }

            return $result;
        }

        if (!$lockHeld) {
            $this->acquireLock();
        }

        try {
            $targets = $this->buildRollbackTargets($candidateProvider());
            $result = [];
            $transactional = $this->usesTransactionalDdl();

            foreach ($targets as $target) {
                $record = $target['record'];
                $migration = $target['migration'];
                $version = $record['version'];

                if (!$this->repository->has($version)) {
                    $result[] = [
                        'version' => $version,
                        'name' => $record['name'],
                        'status' => 'skipped',
                        'executionMs' => 0,
                        'sql' => null,
                    ];

                    continue;
                }

                $start = hrtime(true);
                $executionMs = 0;

                try {
                    if ($transactional) {
                        $this->connection->transaction(function (ConnectionInterface $connection) use (
                            $migration,
                            $version,
                            $start,
                            &$executionMs,
                        ): void {
                            $migration->down($connection);
                            $executionMs = (int) round((hrtime(true) - $start) / 1_000_000);
                            $this->repository->remove($version);
                        });
                    } else {
                        $migration->down($this->connection);
                        $executionMs = (int) round((hrtime(true) - $start) / 1_000_000);
                        $this->repository->remove($version);
                    }
                } catch (Throwable $error) {
                    throw new MigrationException(
                        sprintf("Rollback of migration '%s' failed: %s", $version, $error->getMessage()),
                        0,
                        $error,
                    );
                }

                $result[] = [
                    'version' => $version,
                    'name' => $record['name'],
                    'status' => 'rolled-back',
                    'executionMs' => $executionMs,
                    'sql' => null,
                ];
            }

            return $result;
        } finally {
            if (!$lockHeld) {
                $this->releaseLock();
            }
        }
    }

    /**
     * @return list<array{version: string, name: string, batch: int, appliedAt: string, executionMs: int}>
     */
    private function rollbackCandidates(?int $steps): array
    {
        if (!$this->repository->exists()) {
            return [];
        }

        if ($steps === null) {
            $batch = $this->repository->getLastBatch();

            if ($batch === null) {
                return [];
            }

            return $this->repository->getByBatch($batch);
        }

        $ran = $this->repository->getRan();

        if ($ran === []) {
            return [];
        }

        $selected = array_slice($ran, -$steps);

        return array_reverse($selected);
    }

    /**
     * @param array<string, MigrationInterface> $migrations
     * @return list<string>
     */
    private function pendingVersions(array $migrations): array
    {
        $logged = $this->repository->exists() ? $this->repository->loggedVersions() : [];
        $pending = array_values(array_diff(array_keys($migrations), $logged));
        sort($pending, \SORT_STRING);

        return $pending;
    }

    /**
     * @param list<array{version: string, name: string, batch: int, appliedAt: string, executionMs: int}> $records
     * @return list<array{record: array{version: string, name: string, batch: int, appliedAt: string, executionMs: int}, migration: MigrationInterface}>
     */
    private function buildRollbackTargets(array $records): array
    {
        $migrations = $this->loader->load();
        $targets = [];

        foreach ($records as $record) {
            $version = $record['version'];
            $migration = $migrations[$version] ?? null;

            if ($migration === null) {
                throw new MigrationException(sprintf("Migration '%s' not found", $version));
            }

            $targets[] = ['record' => $record, 'migration' => $migration];
        }

        return $targets;
    }

    private function migrationName(string $version, MigrationInterface $migration): string
    {
        if ($migration instanceof AbstractMigration) {
            $description = trim($migration->getDescription());

            if ($description !== '') {
                return $description;
            }
        }

        return $version;
    }

    private function usesTransactionalDdl(): bool
    {
        if ($this->connection->inTransaction()) {
            return false;
        }

        $driver = SqlHelper::normalizeDriver($this->connection->getDriverName());

        return $driver === 'pgsql' || $driver === 'sqlite';
    }

    private function acquireLock(): void
    {
        if ($this->lockKey === null || $this->lockKey === '') {
            return;
        }

        $this->lock->acquire($this->connection, $this->lockKey);
    }

    private function releaseLock(): void
    {
        if ($this->lockKey === null || $this->lockKey === '') {
            return;
        }

        $this->lock->release($this->connection, $this->lockKey);
    }
}
