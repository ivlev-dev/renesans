<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\MigrationRepository;

final class MigrationRepositoryTest extends TestCase
{
    #[Test]
    public function itManagesJournalOnSqlite(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $this->exerciseRepository($connection, 'migrations', '"');
        });
    }

    #[Test]
    public function itManagesJournalOnPostgres(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connectionForDriver('pgsql');
            $table = 'migrations_test_' . bin2hex(random_bytes(4));

            try {
                $this->exerciseRepository($connection, $table, '"');
            } finally {
                $connection->execute('DROP TABLE IF EXISTS "' . $table . '"');
            }
        });
    }

    #[Test]
    public function itManagesJournalOnMysql(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connectionForDriver('mysql');
            $table = 'migrations_test_' . bin2hex(random_bytes(4));

            try {
                $this->exerciseRepository($connection, $table, '`');
            } finally {
                $connection->execute('DROP TABLE IF EXISTS `' . $table . '`');
            }
        });
    }

    #[Test]
    public function itRejectsInvalidTableName(): void
    {
        $this->expectException(MigrationException::class);
        new MigrationRepository($this->sqliteConnection(), 'bad;table');
    }

    #[Test]
    public function itRejectsEmptyTableName(): void
    {
        $this->expectException(MigrationException::class);
        new MigrationRepository($this->sqliteConnection(), '');
    }

    private function exerciseRepository(ConnectionInterface $connection, string $table, string $quote): void
    {
        $repository = new MigrationRepository($connection, $table);
        self::assertSame($table, $repository->table());
        self::assertFalse($repository->exists());
        self::assertSame([], $repository->getRan());
        self::assertSame([], $repository->loggedVersions());
        self::assertNull($repository->getLastBatch());
        self::assertSame(1, $repository->getNextBatch());
        self::assertFalse($repository->has('001'));
        self::assertSame([], $repository->getByBatch(1));

        $repository->ensureTable();
        $repository->ensureTable();
        self::assertTrue($repository->exists());

        $repository->log('20240101000002', 'second', 1, 12, '2024-01-01 00:00:00');
        $repository->log('20240101000001', 'first', 1, 5);
        $repository->log('20240101000003', 'third', 2, 30, '2024-01-02 10:00:00');

        self::assertTrue($repository->has('20240101000001'));
        self::assertSame(2, $repository->getLastBatch());
        self::assertSame(3, $repository->getNextBatch());

        $ran = $repository->getRan();
        self::assertCount(3, $ran);
        self::assertSame('20240101000001', $ran[0]['version']);
        self::assertSame('first', $ran[0]['name']);
        self::assertSame(1, $ran[0]['batch']);
        self::assertSame(5, $ran[0]['executionMs']);
        self::assertSame('2024-01-01 00:00:00', $ran[1]['appliedAt']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $ran[0]['appliedAt']);

        self::assertSame(['20240101000001', '20240101000002', '20240101000003'], $repository->loggedVersions());
        self::assertSame(['20240101000004'], $repository->getPending([
            '20240101000004',
            '20240101000002',
            '20240101000001',
            '20240101000003',
        ]));

        $batchOne = $repository->getByBatch(1);
        self::assertCount(2, $batchOne);
        self::assertSame('20240101000002', $batchOne[0]['version']);
        self::assertSame('20240101000001', $batchOne[1]['version']);

        $repository->remove('20240101000002');
        self::assertFalse($repository->has('20240101000002'));

        $connection->execute('DROP TABLE IF EXISTS ' . $quote . $table . $quote);
        self::assertFalse($repository->exists());
    }
}
