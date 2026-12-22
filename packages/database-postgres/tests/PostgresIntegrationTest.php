<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Future;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\ForeignKeyConstraintViolationException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Exception\UniqueConstraintViolationException;

use function Renesans\Coroutine\async;

final class PostgresIntegrationTest extends PostgresTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
    }

    #[Test]
    public function connectsAndSelectsOne(): void
    {
        $snapshot = $this->runCoroutine(function (): array {
            $connection = $this->connect();
            $result = $connection->query('SELECT 1 AS value');

            return [
                'driver' => $connection->getDriverName(),
                'closed' => $connection->isClosed(),
                'inTransaction' => $connection->inTransaction(),
                'lastInsertId' => $connection->lastInsertId(),
                'result' => $result,
            ];
        });

        self::assertSame('pgsql', $snapshot['driver']);
        self::assertFalse($snapshot['closed']);
        self::assertFalse($snapshot['inTransaction']);
        self::assertNull($snapshot['lastInsertId']);
        self::assertSame([['value' => 1]], $snapshot['result']->rows());
    }

    #[Test]
    public function runsSimpleMultiStatementAndEmptyQuery(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();
            $result = $connection->query('SELECT 1 AS a; SELECT 2 AS b');
            self::assertCount(2, $result->rows());
            self::assertSame(1, $result->rows()[0]['a']);
            self::assertSame(2, $result->rows()[1]['b']);
            $empty = $connection->query('');
            self::assertSame([], $empty->rows());
            self::assertSame(0, $empty->affectedRows());
        });
    }

    #[Test]
    public function executesParameterizedQueriesWithTypedDecoding(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();
            $result = $connection->query(
                'SELECT ?::int AS i, ?::text AS s, ?::bool AS b, ?::float8 AS f, ?::jsonb AS j, ?::int AS n',
                [42, 'hello', true, 1.5, '{"a":1,"b":[true,null]}', null],
            );

            self::assertSame(
                [
                    [
                        'i' => 42,
                        's' => 'hello',
                        'b' => true,
                        'f' => 1.5,
                        'j' => ['a' => 1, 'b' => [true, null]],
                        'n' => null,
                    ],
                ],
                $result->rows(),
            );

            $executed = $connection->execute('SELECT ?::int AS v', [7]);
            self::assertSame([['v' => 7]], $executed->rows());

            $date = new \DateTimeImmutable('2024-05-06 07:08:09.123456', new \DateTimeZone('UTC'));
            $dateResult = $connection->query('SELECT ?::timestamptz AS ts', [$date]);
            self::assertStringStartsWith('2024-05-06 07:08:09.123456+00', $dateResult->rows()[0]['ts']);
        });
    }

    #[Test]
    public function createsTempTableAndRunsCrudWithAffectedRows(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();
            $create = $connection->execute(
                'CREATE TEMP TABLE items (id serial PRIMARY KEY, name text NOT NULL, active boolean NOT NULL DEFAULT true)',
            );
            self::assertSame(0, $create->affectedRows());

            $first = $connection->execute('INSERT INTO items (name, active) VALUES (?, ?)', ['alpha', true]);
            self::assertSame(1, $first->affectedRows());
            self::assertNull($connection->lastInsertId());

            $second = $connection->execute('INSERT INTO items (name, active) VALUES (?, ?)', ['beta', false]);
            self::assertSame(1, $second->affectedRows());

            $returned = $connection->execute(
                'INSERT INTO items (name, active) VALUES (?, ?) RETURNING id, name',
                ['gamma', true],
            );
            self::assertSame(1, $returned->affectedRows());
            self::assertCount(1, $returned->rows());
            self::assertSame('gamma', $returned->rows()[0]['name']);
            self::assertIsInt($returned->rows()[0]['id']);

            $select = $connection->query('SELECT id, name, active FROM items ORDER BY id');
            self::assertCount(3, $select->rows());
            self::assertSame('alpha', $select->rows()[0]['name']);
            self::assertTrue($select->rows()[0]['active']);
            self::assertFalse($select->rows()[1]['active']);
            self::assertIsInt($select->rows()[0]['id']);

            $update = $connection->execute('UPDATE items SET active = ? WHERE name = ?', [false, 'alpha']);
            self::assertSame(1, $update->affectedRows());

            $updateAll = $connection->execute('UPDATE items SET active = ?', [true]);
            self::assertSame(3, $updateAll->affectedRows());

            $delete = $connection->execute('DELETE FROM items WHERE id = ?', [$select->rows()[0]['id']]);
            self::assertSame(1, $delete->affectedRows());

            $count = $connection->query('SELECT count(*)::int AS c FROM items');
            self::assertSame(2, $count->rows()[0]['c']);
        });
    }

    #[Test]
    public function commitsAndRollsBackTransactions(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();
            $connection->execute('CREATE TEMP TABLE tx_items (id int PRIMARY KEY, label text)');

            $connection->beginTransaction();
            self::assertTrue($connection->inTransaction());
            $connection->execute('INSERT INTO tx_items (id, label) VALUES (?, ?)', [1, 'committed']);
            $connection->commit();
            self::assertFalse($connection->inTransaction());

            $connection->beginTransaction();
            self::assertTrue($connection->inTransaction());
            $connection->execute('INSERT INTO tx_items (id, label) VALUES (?, ?)', [2, 'rolled back']);
            $connection->rollBack();
            self::assertFalse($connection->inTransaction());

            self::assertSame(1, $connection->query('SELECT count(*)::int AS c FROM tx_items')->rows()[0]['c']);

            $value = $connection->transaction(function () use ($connection): string {
                $connection->execute('INSERT INTO tx_items (id, label) VALUES (?, ?)', [3, 'callback']);

                return 'done';
            });
            self::assertSame('done', $value);
            self::assertFalse($connection->inTransaction());
            self::assertSame(2, $connection->query('SELECT count(*)::int AS c FROM tx_items')->rows()[0]['c']);

            $caught = null;

            try {
                $connection->transaction(function () use ($connection): void {
                    $connection->execute('INSERT INTO tx_items (id, label) VALUES (?, ?)', [4, 'failed']);
                    throw new \RuntimeException('boom');
                });
            } catch (\RuntimeException $error) {
                $caught = $error;
            }

            self::assertInstanceOf(\RuntimeException::class, $caught);
            self::assertSame('boom', $caught->getMessage());
            self::assertFalse($connection->inTransaction());
            self::assertSame(2, $connection->query('SELECT count(*)::int AS c FROM tx_items')->rows()[0]['c']);
        });
    }

    #[Test]
    public function supportsNestedSavepoints(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();
            $connection->execute('CREATE TEMP TABLE sp_items (id int PRIMARY KEY)');

            $connection->beginTransaction();
            $connection->execute('INSERT INTO sp_items (id) VALUES (?)', [1]);

            $connection->beginTransaction();
            $connection->execute('INSERT INTO sp_items (id) VALUES (?)', [2]);
            $connection->rollBack();
            $connection->execute('INSERT INTO sp_items (id) VALUES (?)', [3]);

            $connection->beginTransaction();
            $connection->execute('INSERT INTO sp_items (id) VALUES (?)', [4]);
            $connection->commit();

            $connection->commit();
            $ids = \array_column($connection->query('SELECT id FROM sp_items ORDER BY id')->rows(), 'id');
            self::assertSame([1, 3, 4], $ids);

            $connection->beginTransaction();
            $connection->execute('INSERT INTO sp_items (id) VALUES (?)', [5]);
            $connection->beginTransaction();
            $connection->execute('INSERT INTO sp_items (id) VALUES (?)', [6]);
            $connection->commit();
            $connection->rollBack();

            self::assertFalse($connection->inTransaction());
            $ids = \array_column($connection->query('SELECT id FROM sp_items ORDER BY id')->rows(), 'id');
            self::assertSame([1, 3, 4], $ids);
        });
    }

    #[Test]
    public function mapsUniqueForeignKeyAndGenericQueryErrors(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();
            $connection->execute('CREATE TEMP TABLE unique_items (id int PRIMARY KEY, code text UNIQUE)');
            $connection->execute('INSERT INTO unique_items (id, code) VALUES (?, ?)', [1, 'x']);

            $uniqueError = null;

            try {
                $connection->execute('INSERT INTO unique_items (id, code) VALUES (?, ?)', [2, 'x']);
            } catch (\Throwable $error) {
                $uniqueError = $error;
            }

            self::assertInstanceOf(UniqueConstraintViolationException::class, $uniqueError);
            self::assertStringContainsString('23505', $uniqueError->getMessage());
            self::assertFalse($connection->inTransaction());
            self::assertSame(1, $connection->query('SELECT count(*)::int AS c FROM unique_items')->rows()[0]['c']);

            $connection->execute('CREATE TEMP TABLE parents (id int PRIMARY KEY)');
            $connection->execute(
                'CREATE TEMP TABLE children (id int PRIMARY KEY, parent_id int REFERENCES parents(id))',
            );
            $foreignError = null;

            try {
                $connection->execute('INSERT INTO children (id, parent_id) VALUES (?, ?)', [1, 999]);
            } catch (\Throwable $error) {
                $foreignError = $error;
            }

            self::assertInstanceOf(ForeignKeyConstraintViolationException::class, $foreignError);
            self::assertStringContainsString('23503', $foreignError->getMessage());

            $queryError = null;

            try {
                $connection->query('SELECT * FROM missing_table_xyz');
            } catch (\Throwable $error) {
                $queryError = $error;
            }

            self::assertInstanceOf(QueryException::class, $queryError);
            self::assertNotInstanceOf(UniqueConstraintViolationException::class, $queryError);
            self::assertStringContainsString('SQLSTATE 42P01', $queryError->getMessage());
            self::assertSame(1, $connection->query('SELECT 1 AS alive')->rows()[0]['alive']);
        });
    }

    #[Test]
    public function runsConcurrentQueriesFromTwoCoroutines(): void
    {
        $this->runCoroutine(function (): void {
            $first = $this->connect();
            $second = $this->connect();

            $startedAt = \hrtime(true);
            $futureOne = async(
                fn (): int => $first->query('SELECT ?::int AS v, pg_sleep(0.5)', [1])->rows()[0]['v'],
            );
            $futureTwo = async(
                fn (): int => $second->query('SELECT ?::int AS v, pg_sleep(0.5)', [2])->rows()[0]['v'],
            );
            $values = Future::all([$futureOne, $futureTwo])->await();
            $elapsed = (\hrtime(true) - $startedAt) / 1_000_000_000;

            self::assertSame([1, 2], $values);
            self::assertLessThan(0.95, $elapsed);

            $sameConnectionOne = async(
                fn (): int => $first->query('SELECT ?::int AS v, pg_sleep(0.05)', [10])->rows()[0]['v'],
            );
            $sameConnectionTwo = async(
                fn (): int => $first->query('SELECT ?::int AS v, pg_sleep(0.05)', [20])->rows()[0]['v'],
            );
            self::assertSame([10, 20], Future::all([$sameConnectionOne, $sameConnectionTwo])->await());
        });
    }

    #[Test]
    public function closesConnectionIdempotentlyAndRejectsFurtherQueries(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();
            self::assertFalse($connection->isClosed());
            self::assertSame([['v' => 1]], $connection->query('SELECT 1 AS v')->rows());

            $connection->close();
            self::assertTrue($connection->isClosed());
            $connection->close();
            self::assertTrue($connection->isClosed());

            $error = null;

            try {
                $connection->query('SELECT 1');
            } catch (\Throwable $caught) {
                $error = $caught;
            }

            self::assertInstanceOf(ConnectionException::class, $error);

            $transactionError = null;

            try {
                $connection->beginTransaction();
            } catch (\Throwable $caught) {
                $transactionError = $caught;
            }

            self::assertInstanceOf(ConnectionException::class, $transactionError);
        });
    }

    #[Test]
    public function reusesPreparedStatementAcrossRepeatedQueries(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect();

            for ($value = 1; $value <= 3; $value++) {
                $result = $connection->query('SELECT ?::int AS value', [$value]);
                self::assertSame([['value' => $value]], $result->rows());
            }
        });
    }

    #[Test]
    public function enforcesRequestTimeoutAndClosesConnection(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connect(['request_timeout' => 0.5]);
            $startedAt = \hrtime(true);
            $error = null;

            try {
                $connection->query('SELECT pg_sleep(1.5)');
            } catch (\Throwable $caught) {
                $error = $caught;
            }

            $elapsed = (\hrtime(true) - $startedAt) / 1_000_000_000;
            self::assertInstanceOf(ConnectionException::class, $error);
            self::assertTrue($connection->isClosed());
            self::assertLessThan(1.2, $elapsed);
        });
    }
}
