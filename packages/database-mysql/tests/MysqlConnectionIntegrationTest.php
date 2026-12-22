<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Future;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\ForeignKeyConstraintViolationException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Exception\UniqueConstraintViolationException;
use Time\Duration;

use function Renesans\Coroutine\async;

require_once __DIR__ . '/MysqlIntegrationTestCase.php';

final class MysqlConnectionIntegrationTest extends MysqlIntegrationTestCase
{
    #[Test]
    public function connectsAndRunsSelectOne(): void
    {
        $this->runInCoroutine(function (): void {
            $connection = $this->connect();

            self::assertSame('mysql', $connection->getDriverName());
            self::assertFalse($connection->isClosed());
            self::assertFalse($connection->inTransaction());
            self::assertNull($connection->lastInsertId());

            $result = $connection->query('SELECT 1 AS one');

            self::assertCount(1, $result->rows());
            self::assertSame(1, $result->rows()[0]['one']);
            self::assertSame(0, $result->affectedRows());
            self::assertNull($result->lastInsertId());
        });
    }

    #[Test]
    public function executesParameterizedQueriesWithAllSupportedTypes(): void
    {
        $this->runInCoroutine(function (): void {
            $connection = $this->connect();

            $direct = $connection->query(
                'SELECT ? AS i, ? AS s, ? AS n, ? AS b, ? AS f',
                [42, 'hello', null, true, 1.5],
            );
            $row = $direct->rows()[0];

            self::assertSame(42, (int) $row['i']);
            self::assertSame('hello', (string) $row['s']);
            self::assertNull($row['n']);
            self::assertSame(1, (int) $row['b']);
            self::assertSame(1.5, (float) $row['f']);

            $named = $connection->query('SELECT :a AS a, :b AS b', ['a' => 7, 'b' => 'named']);
            self::assertSame(7, (int) $named->rows()[0]['a']);
            self::assertSame('named', $named->rows()[0]['b']);

            $connection->execute(
                'CREATE TEMPORARY TABLE param_types ('
                . 'i BIGINT NOT NULL, s VARCHAR(50) NOT NULL, n INT NULL, '
                . 'b TINYINT NOT NULL, f DOUBLE NOT NULL, d DECIMAL(10,2) NOT NULL)',
            );
            $insert = $connection->execute(
                'INSERT INTO param_types (i, s, n, b, f, d) VALUES (?, ?, ?, ?, ?, ?)',
                [42, 'hello', null, true, 1.5, '12.50'],
            );
            self::assertSame(1, $insert->affectedRows());

            $result = $connection->query('SELECT * FROM param_types');
            self::assertCount(1, $result->rows());
            $stored = $result->rows()[0];
            self::assertSame(42, $stored['i']);
            self::assertSame('hello', $stored['s']);
            self::assertNull($stored['n']);
            self::assertSame(1, $stored['b']);
            self::assertSame(1.5, $stored['f']);
            self::assertSame('12.50', $stored['d']);
        });
    }

    #[Test]
    public function performsTempTableCrudWithAffectedRowsAndLastInsertId(): void
    {
        $this->runInCoroutine(function (): void {
            $connection = $this->connect();

            $connection->execute(
                'CREATE TEMPORARY TABLE items ('
                . 'id INT AUTO_INCREMENT PRIMARY KEY, '
                . 'name VARCHAR(64) NOT NULL, '
                . 'qty INT NOT NULL)',
            );

            $first = $connection->execute(
                'INSERT INTO items (name, qty) VALUES (?, ?)',
                ['apple', 3],
            );
            self::assertSame(1, $first->affectedRows());
            self::assertSame('1', $first->lastInsertId());
            self::assertSame('1', $connection->lastInsertId());

            $second = $connection->execute(
                'INSERT INTO items (name, qty) VALUES (?, ?)',
                ['banana', 2],
            );
            self::assertSame(1, $second->affectedRows());
            self::assertSame('2', $second->lastInsertId());

            $rows = $connection->query('SELECT id, name, qty FROM items ORDER BY id')->rows();
            self::assertCount(2, $rows);
            self::assertSame(1, $rows[0]['id']);
            self::assertSame('apple', $rows[0]['name']);
            self::assertSame(3, $rows[0]['qty']);
            self::assertSame(2, $rows[1]['id']);
            self::assertSame('banana', $rows[1]['name']);

            $update = $connection->execute(
                'UPDATE items SET qty = ? WHERE name = ?',
                [5, 'apple'],
            );
            self::assertSame(1, $update->affectedRows());

            $delete = $connection->execute('DELETE FROM items WHERE id = ?', [2]);
            self::assertSame(1, $delete->affectedRows());

            $remaining = $connection->query('SELECT qty FROM items')->rows();
            self::assertCount(1, $remaining);
            self::assertSame(5, $remaining[0]['qty']);

            $textUpdate = $connection->execute('UPDATE items SET qty = 7 WHERE name = \'apple\'');
            self::assertSame(1, $textUpdate->affectedRows());
        });
    }

    #[Test]
    public function commitsAndRollsBackTransactions(): void
    {
        $this->runInCoroutine(function (): void {
            $connection = $this->connect();
            $connection->execute(
                'CREATE TEMPORARY TABLE ledger (id INT AUTO_INCREMENT PRIMARY KEY, amount INT NOT NULL)',
            );

            $connection->transaction(function (ConnectionInterface $tx): void {
                self::assertTrue($tx->inTransaction());
                $tx->execute('INSERT INTO ledger (amount) VALUES (?)', [100]);
            });
            self::assertFalse($connection->inTransaction());

            try {
                $connection->transaction(function (ConnectionInterface $tx): void {
                    $tx->execute('INSERT INTO ledger (amount) VALUES (?)', [200]);
                    throw new \RuntimeException('rollback me');
                });
                self::fail('Expected exception was not thrown');
            } catch (\RuntimeException $error) {
                self::assertSame('rollback me', $error->getMessage());
            }

            self::assertFalse($connection->inTransaction());

            $rows = $connection->query('SELECT amount FROM ledger ORDER BY id')->rows();
            self::assertCount(1, $rows);
            self::assertSame(100, $rows[0]['amount']);

            $connection->beginTransaction();
            self::assertTrue($connection->inTransaction());
            $connection->execute('INSERT INTO ledger (amount) VALUES (?)', [300]);
            $connection->rollBack();
            self::assertFalse($connection->inTransaction());

            $connection->beginTransaction();
            $connection->execute('INSERT INTO ledger (amount) VALUES (?)', [400]);
            $connection->commit();

            $rows = $connection->query('SELECT amount FROM ledger ORDER BY id')->rows();
            self::assertSame([100, 400], array_column($rows, 'amount'));

            try {
                $connection->commit();
                self::fail('Expected commit without active transaction to throw');
            } catch (QueryException) {
            }
        });
    }

    #[Test]
    public function handlesNestedSavepoints(): void
    {
        $this->runInCoroutine(function (): void {
            $connection = $this->connect();
            $connection->execute('CREATE TEMPORARY TABLE nested (name VARCHAR(32) NOT NULL)');

            $connection->beginTransaction();
            $connection->execute('INSERT INTO nested (name) VALUES (?)', ['outer']);
            $connection->beginTransaction();
            $connection->execute('INSERT INTO nested (name) VALUES (?)', ['inner']);
            $connection->rollBack();
            self::assertTrue($connection->inTransaction());
            $connection->execute('INSERT INTO nested (name) VALUES (?)', ['after']);
            $connection->commit();

            $rows = $connection->query('SELECT name FROM nested ORDER BY name')->rows();
            self::assertSame(['after', 'outer'], array_column($rows, 'name'));

            $connection->beginTransaction();
            $connection->execute('INSERT INTO nested (name) VALUES (?)', ['x']);
            $connection->beginTransaction();
            $connection->execute('INSERT INTO nested (name) VALUES (?)', ['y']);
            $connection->commit();
            self::assertTrue($connection->inTransaction());
            $connection->rollBack();
            self::assertFalse($connection->inTransaction());

            $rows = $connection->query('SELECT name FROM nested ORDER BY name')->rows();
            self::assertSame(['after', 'outer'], array_column($rows, 'name'));
        });
    }

    #[Test]
    public function mapsUniqueAndForeignKeyErrors(): void
    {
        $this->runInCoroutine(function (): void {
            $connection = $this->connect();
            $suffix = bin2hex(random_bytes(4));
            $parent = 'mysql_test_parent_' . $suffix;
            $child = 'mysql_test_child_' . $suffix;

            try {
                $connection->execute(
                    'CREATE TABLE `' . $parent . '` (id INT PRIMARY KEY) ENGINE=InnoDB',
                );
                $connection->execute(
                    'CREATE TABLE `' . $child . '` ('
                    . 'id INT PRIMARY KEY, '
                    . 'parent_id INT NOT NULL, '
                    . 'CONSTRAINT `fk_' . $suffix . '` FOREIGN KEY (parent_id) '
                    . 'REFERENCES `' . $parent . '` (id)) ENGINE=InnoDB',
                );

                $connection->execute('INSERT INTO `' . $parent . '` (id) VALUES (?)', [2]);

                try {
                    $connection->execute('INSERT INTO `' . $parent . '` (id) VALUES (?)', [2]);
                    self::fail('Expected unique constraint violation');
                } catch (UniqueConstraintViolationException $error) {
                    self::assertStringContainsString('1062', $error->getMessage());
                }

                try {
                    $connection->execute(
                        'INSERT INTO `' . $child . '` (id, parent_id) VALUES (?, ?)',
                        [1, 99],
                    );
                    self::fail('Expected foreign key constraint violation');
                } catch (ForeignKeyConstraintViolationException $error) {
                    self::assertStringContainsString('1452', $error->getMessage());
                }

                $connection->execute(
                    'INSERT INTO `' . $child . '` (id, parent_id) VALUES (?, ?)',
                    [1, 2],
                );

                try {
                    $connection->execute('DELETE FROM `' . $parent . '` WHERE id = ?', [2]);
                    self::fail('Expected foreign key constraint violation on delete');
                } catch (ForeignKeyConstraintViolationException $error) {
                    self::assertStringContainsString('1451', $error->getMessage());
                }

                self::assertSame(
                    1,
                    $connection->query('SELECT COUNT(*) AS total FROM `' . $child . '`')->rows()[0]['total'],
                );
            } finally {
                $connection->execute('DROP TABLE IF EXISTS `' . $child . '`');
                $connection->execute('DROP TABLE IF EXISTS `' . $parent . '`');
            }
        });
    }

    #[Test]
    public function runsTwoConnectionsConcurrentlyInCoroutines(): void
    {
        $connectionA = $this->runInCoroutine(fn (): ConnectionInterface => $this->connect());
        $connectionB = $this->runInCoroutine(fn (): ConnectionInterface => $this->connect());

        $future = Future::all([
            'a' => async(static function () use ($connectionA): array {
                return $connectionA->query(
                    'SELECT SLEEP(0.15) AS slept, ? AS tag',
                    [11],
                )->rows()[0];
            }),
            'b' => async(static function () use ($connectionB): array {
                return $connectionB->query(
                    'SELECT SLEEP(0.15) AS slept, ? AS tag',
                    [22],
                )->rows()[0];
            }),
        ]);

        $deadline = hrtime(true) + 3_000_000_000;

        while (!$future->isSettled()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                self::fail('Concurrent queries did not finish in time');
            }

            $remaining = min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        $results = $future->await();

        self::assertSame(11, (int) $results['a']['tag']);
        self::assertSame(22, (int) $results['b']['tag']);
        self::assertSame(0, (int) $results['a']['slept']);
        self::assertSame(0, (int) $results['b']['slept']);
    }

    #[Test]
    public function closesConnectionIdempotentlyAndRejectsFurtherQueries(): void
    {
        $this->runInCoroutine(function (): void {
            $connection = $this->connect();

            self::assertFalse($connection->isClosed());
            self::assertSame(1, $connection->query('SELECT 1 AS one')->rows()[0]['one']);

            $connection->close();
            self::assertTrue($connection->isClosed());

            $connection->close();
            self::assertTrue($connection->isClosed());

            try {
                $connection->query('SELECT 1');
                self::fail('Expected query on closed connection to throw');
            } catch (ConnectionException) {
            }
        });
    }

    #[Test]
    public function reusesPreparedStatementAcrossRepeatedQueries(): void
    {
        $this->runInCoroutine(function (): void {
            $connection = $this->connect();

            for ($value = 1; $value <= 3; $value++) {
                $result = $connection->query('SELECT ? AS value, ? AS label', [$value, 'item']);
                self::assertSame($value, (int) $result->rows()[0]['value']);
                self::assertSame('item', $result->rows()[0]['label']);
            }
        });
    }

    #[Test]
    public function enforcesRequestTimeout(): void
    {
        $this->runInCoroutine(function (): void {
            $connection = $this->connect(['request_timeout' => 0.25]);

            try {
                $connection->query('SELECT SLEEP(2)');
                self::fail('Expected request timeout');
            } catch (ConnectionException $error) {
                self::assertStringContainsString('timed out', strtolower($error->getMessage()));
            }
        });
    }
}
