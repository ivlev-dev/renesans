<?php

declare(strict_types=1);

namespace Renesans\Database\Tests;

require_once __DIR__ . '/DatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\PoolOptions;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\Database\Tests\Fixtures\StaleDriver;

final class HardeningTest extends DatabaseTestCase
{
    #[Test]
    public function poolResetsLastInsertIdAndNeverLeaksConnectionState(): void
    {
        $driver = new StaleDriver();
        $pool = new ConnectionPool(
            $driver,
            new ConnectionOptions('fake', database: 'test'),
            new PoolOptions(maxConnections: 1, maxIdle: 1),
            $this->loop,
        );

        $result = $this->runInCoroutine(static function () use ($pool): array {
            $insert = $pool->execute('INSERT INTO items VALUES (1)');
            $insertId = $pool->lastInsertId();
            $selectId = $pool->query('SELECT * FROM items')->lastInsertId();
            $afterSelect = $pool->lastInsertId();
            $failure = null;

            try {
                $pool->beginTransaction();
                $inTransactionId = $pool->lastInsertId();
                $pool->rollBack();
            } catch (\Throwable $error) {
                $failure = $error;
            }

            return [$insert->lastInsertId(), $insertId, $selectId, $afterSelect, $inTransactionId ?? null, $failure];
        });

        self::assertSame(['insert-1', 'insert-1', null, null, null, null], $result);

        $this->runInCoroutine(static function () use ($pool): void {
            self::assertNull($pool->lastInsertId());
        });

        $this->assertSame('insert-1', $pool->lastInsertId());
        $pool->close();
    }

    #[Test]
    public function sqliteMemoryPoolUsesSingleConnectionForAllCoroutines(): void
    {
        $pool = new ConnectionPool(
            new SqliteDriver(),
            new ConnectionOptions('sqlite', database: ':memory:'),
            new PoolOptions(maxConnections: 4, maxIdle: 4),
            $this->loop,
        );

        try {
            $this->runInCoroutine(static function () use ($pool): void {
                $pool->execute('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
                $pool->execute("INSERT INTO items (name) VALUES ('a')");
                self::assertSame('a', $pool->query('SELECT name FROM items')->scalar());
                $stats = $pool->stats();
                self::assertSame(1, $stats['created']);
            });

            $this->runInCoroutine(static function () use ($pool): void {
                self::assertSame(1, (int) $pool->query('SELECT COUNT(*) FROM items')->scalar());
                self::assertSame(1, $pool->stats()['created']);
            });
        } finally {
            $pool->close();
        }
    }
}
