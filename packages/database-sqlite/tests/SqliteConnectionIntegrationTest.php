<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\CoroutineRequiredException;
use Renesans\Database\Exception\ForeignKeyConstraintViolationException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Exception\UniqueConstraintViolationException;
use Renesans\Database\Sqlite\SqliteConnection;

require_once __DIR__ . '/SqliteTestCase.php';

final class SqliteConnectionIntegrationTest extends SqliteTestCase
{
    #[Test]
    public function crudMemDatabaseTracksAffectedRowsAndLastInsertId(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect(':memory:');
            $this->assertSame('sqlite', $db->getDriverName());
            $this->assertFalse($db->isClosed());
            $this->assertNull($db->lastInsertId());

            $create = $db->execute(
                'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, age INTEGER NOT NULL)',
            );
            $this->assertSame(0, $create->affectedRows());

            $first = $db->execute('INSERT INTO users (name, age) VALUES (?, ?)', ['Alice', 30]);
            $this->assertSame(1, $first->affectedRows());
            $this->assertSame('1', $first->lastInsertId());
            $this->assertSame('1', $db->lastInsertId());

            $second = $db->execute('INSERT INTO users (name, age) VALUES (?, ?)', ['Bob', 25]);
            $this->assertSame('2', $second->lastInsertId());
            $this->assertSame('2', $db->lastInsertId());

            $select = $db->query('SELECT id, name, age FROM users ORDER BY id');
            $this->assertSame(2, $select->rowCount());
            $this->assertSame([
                ['id' => 1, 'name' => 'Alice', 'age' => 30],
                ['id' => 2, 'name' => 'Bob', 'age' => 25],
            ], $select->rows());
            $this->assertSame(['id' => 1, 'name' => 'Alice', 'age' => 30], $select->first());
            $this->assertSame(1, $select->scalar());
            $this->assertSame(['Alice', 'Bob'], $select->column(1));

            $update = $db->execute('UPDATE users SET age = age + 1 WHERE name = ?', ['Alice']);
            $this->assertSame(1, $update->affectedRows());

            $delete = $db->execute('DELETE FROM users WHERE age > ?', [30]);
            $this->assertSame(1, $delete->affectedRows());

            $remaining = $db->query('SELECT name, age FROM users');
            $this->assertSame([['name' => 'Bob', 'age' => 25]], $remaining->rows());
        });
    }

    #[Test]
    public function supportsFileDatabaseAndDefaultWalMode(): void
    {
        $path = $this->createTempDatabasePath();

        $this->runCoroutine(function () use ($path): void {
            $db = $this->connect($path);
            $this->assertSame('wal', $db->query('PRAGMA journal_mode')->scalar());
            $this->assertSame(1, (int) $db->query('PRAGMA foreign_keys')->scalar());
            $this->assertSame(1, (int) $db->query('PRAGMA synchronous')->scalar());
            $db->execute('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT)');
            $db->execute('INSERT INTO items (label) VALUES (?)', ['one']);
            $db->close();

            $reopened = $this->connect($path);
            $this->assertSame([['id' => 1, 'label' => 'one']], $reopened->query('SELECT * FROM items')->rows());
        });
    }

    #[Test]
    public function memoryDatabaseDoesNotApplyWalJournalMode(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect(':memory:');
            $this->assertSame('memory', $db->query('PRAGMA journal_mode')->scalar());
            $this->assertSame(5000, (int) $db->query('PRAGMA busy_timeout')->scalar());
        });
    }

    #[Test]
    public function bindsScalarParameterTypes(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute(
                'CREATE TABLE typed (i INTEGER, r REAL, s TEXT, n TEXT, b INTEGER, f INTEGER)',
            );
            $insert = $db->execute(
                'INSERT INTO typed (i, r, s, n, b, f) VALUES (?, ?, ?, ?, ?, ?)',
                [42, 3.25, 'text', null, true, false],
            );
            $this->assertSame(1, $insert->affectedRows());

            $row = $db->query('SELECT * FROM typed')->first();
            $this->assertNotNull($row);
            $this->assertSame(42, $row['i']);
            $this->assertSame(3.25, $row['r']);
            $this->assertSame('text', $row['s']);
            $this->assertNull($row['n']);
            $this->assertSame(1, $row['b']);
            $this->assertSame(0, $row['f']);
        });
    }

    #[Test]
    public function supportsNamedAndPositionalParameters(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE books (id INTEGER PRIMARY KEY, title TEXT, pages INTEGER)');

            $named = $db->execute(
                'INSERT INTO books (title, pages) VALUES (:title, :pages)',
                ['title' => 'Dune', 'pages' => 412],
            );
            $this->assertSame('1', $named->lastInsertId());

            $positional = $db->execute(
                'INSERT INTO books (title, pages) VALUES (?, ?)',
                ['1984', 328],
            );
            $this->assertSame('2', $positional->lastInsertId());

            $byNamed = $db->query(
                'SELECT title FROM books WHERE pages > :min AND title <> :excluded ORDER BY id',
                ['min' => 300, 'excluded' => 'Dune'],
            );
            $this->assertSame([['title' => '1984']], $byNamed->rows());

            $byPositional = $db->query(
                'SELECT title FROM books WHERE id = ?',
                [1],
            );
            $this->assertSame([['title' => 'Dune']], $byPositional->rows());
        });
    }

    #[Test]
    public function commitsAndRollsBackExplicitTransactions(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE events (id INTEGER PRIMARY KEY, name TEXT)');

            $this->assertFalse($db->inTransaction());
            $db->beginTransaction();
            $this->assertTrue($db->inTransaction());
            $db->execute('INSERT INTO events (name) VALUES (?)', ['committed']);
            $db->commit();
            $this->assertFalse($db->inTransaction());

            $db->beginTransaction();
            $db->execute('INSERT INTO events (name) VALUES (?)', ['rolled-back']);
            $this->assertTrue($db->inTransaction());
            $db->rollBack();
            $this->assertFalse($db->inTransaction());

            $rows = $db->query('SELECT name FROM events ORDER BY id')->rows();
            $this->assertSame([['name' => 'committed']], $rows);
        });
    }

    #[Test]
    public function transactionCallbackCommitsAndReturnsValue(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE logs (id INTEGER PRIMARY KEY, message TEXT)');

            $result = $db->transaction(function (SqliteConnection $connection): string {
                $connection->execute('INSERT INTO logs (message) VALUES (?)', ['inside']);
                $connection->execute('INSERT INTO logs (message) VALUES (?)', ['inside-2']);

                return 'done';
            });

            $this->assertSame('done', $result);
            $this->assertFalse($db->inTransaction());
            $this->assertSame(2, $db->query('SELECT COUNT(*) FROM logs')->scalar());
        });
    }

    #[Test]
    public function transactionCallbackRollsBackOnExceptionAndRethrows(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE logs (id INTEGER PRIMARY KEY, message TEXT)');

            try {
                $db->transaction(function (SqliteConnection $connection): void {
                    $connection->execute('INSERT INTO logs (message) VALUES (?)', ['before-error']);
                    throw new \RuntimeException('boom');
                });
                $this->fail('Expected RuntimeException');
            } catch (\RuntimeException $error) {
                $this->assertSame('boom', $error->getMessage());
            }

            $this->assertFalse($db->inTransaction());
            $this->assertSame(0, $db->query('SELECT COUNT(*) FROM logs')->scalar());
        });
    }

    #[Test]
    public function nestedTransactionsUseSavepoints(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');

            $db->beginTransaction();
            $db->execute('INSERT INTO notes (body) VALUES (?)', ['outer-1']);

            $db->beginTransaction();
            $db->execute('INSERT INTO notes (body) VALUES (?)', ['inner-rollback']);
            $this->assertSame(2, $db->query('SELECT COUNT(*) FROM notes')->scalar());
            $db->rollBack();
            $this->assertTrue($db->inTransaction());
            $this->assertSame(1, $db->query('SELECT COUNT(*) FROM notes')->scalar());

            $db->beginTransaction();
            $db->execute('INSERT INTO notes (body) VALUES (?)', ['inner-commit']);
            $db->commit();
            $this->assertTrue($db->inTransaction());
            $this->assertSame(2, $db->query('SELECT COUNT(*) FROM notes')->scalar());

            $db->commit();
            $this->assertFalse($db->inTransaction());
            $rows = $db->query('SELECT body FROM notes ORDER BY id')->rows();
            $this->assertSame([['body' => 'outer-1'], ['body' => 'inner-commit']], $rows);
        });
    }

    #[Test]
    public function nestedTransactionCallbackFailureRollsBackOnlySavepoint(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');

            $db->transaction(function (SqliteConnection $connection): void {
                $connection->execute('INSERT INTO notes (body) VALUES (?)', ['outer']);

                try {
                    $connection->transaction(function (SqliteConnection $inner): void {
                        $inner->execute('INSERT INTO notes (body) VALUES (?)', ['inner']);
                        throw new \RuntimeException('inner-failure');
                    });
                } catch (\RuntimeException $error) {
                    $this->assertSame('inner-failure', $error->getMessage());
                }

                $connection->execute('INSERT INTO notes (body) VALUES (?)', ['outer-after']);
            });

            $rows = $db->query('SELECT body FROM notes ORDER BY id')->rows();
            $this->assertSame([['body' => 'outer'], ['body' => 'outer-after']], $rows);
        });
    }

    #[Test]
    public function commitOrRollbackWithoutTransactionThrowsConnectionException(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();

            try {
                $db->commit();
                $this->fail('Expected ConnectionException');
            } catch (ConnectionException) {
                $this->addToAssertionCount(1);
            }

            try {
                $db->rollBack();
                $this->fail('Expected ConnectionException');
            } catch (ConnectionException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function mapsUniqueConstraintError(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE)');
            $db->execute('INSERT INTO users (email) VALUES (?)', ['a@example.com']);

            try {
                $db->execute('INSERT INTO users (email) VALUES (?)', ['a@example.com']);
                $this->fail('Expected UniqueConstraintViolationException');
            } catch (UniqueConstraintViolationException $error) {
                $this->assertStringContainsString('UNIQUE constraint failed', $error->getMessage());
                $this->assertSame('INSERT INTO users (email) VALUES (?)', $error->getSql());
            }
        });
    }

    #[Test]
    public function mapsForeignKeyConstraintError(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
            $db->execute(
                'CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL REFERENCES parents(id))',
            );

            try {
                $db->execute('INSERT INTO children (parent_id) VALUES (?)', [999]);
                $this->fail('Expected ForeignKeyConstraintViolationException');
            } catch (ForeignKeyConstraintViolationException $error) {
                $this->assertStringContainsString('FOREIGN KEY constraint failed', $error->getMessage());
            }
        });
    }

    #[Test]
    public function canDisableForeignKeysOption(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect(':memory:', ['foreign_keys' => false]);
            $db->execute('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
            $db->execute(
                'CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL REFERENCES parents(id))',
            );
            $db->execute('INSERT INTO children (parent_id) VALUES (?)', [123]);
            $this->assertSame(1, $db->query('SELECT COUNT(*) FROM children')->scalar());
        });
    }

    #[Test]
    public function mapsSyntaxErrorToQueryExceptionWithSql(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $sql = 'SELEC * FROM missing';

            try {
                $db->query($sql);
                $this->fail('Expected QueryException');
            } catch (QueryException $error) {
                $this->assertSame(QueryException::class, $error::class);
                $this->assertSame($sql, $error->getSql());
                $this->assertStringContainsString('syntax error', \strtolower($error->getMessage()));
            }
        });
    }

    #[Test]
    public function closeIsIdempotentAndOperationsFailAfterClose(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $this->assertSame(1, $db->query('SELECT 1 AS value')->scalar());
            $db->close();
            $this->assertTrue($db->isClosed());
            $db->close();
            $this->assertTrue($db->isClosed());

            try {
                $db->query('SELECT 1');
                $this->fail('Expected ConnectionException');
            } catch (ConnectionException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function operationsRequireCoroutineContext(): void
    {
        $db = $this->connect();
        $this->assertFalse($db->isClosed());

        foreach ([
            fn () => $db->query('SELECT 1'),
            fn () => $db->execute('SELECT 1'),
            fn () => $db->beginTransaction(),
            fn () => $db->commit(),
            fn () => $db->rollBack(),
            fn () => $db->transaction(static fn () => null),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected CoroutineRequiredException');
            } catch (CoroutineRequiredException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function usesPathOptionWhenDatabaseIsEmpty(): void
    {
        $path = $this->createTempDatabasePath();

        $this->runCoroutine(function () use ($path): void {
            $driver = new \Renesans\Database\Sqlite\SqliteDriver();
            $connection = $driver->connect(
                new \Renesans\Database\ConnectionOptions(
                    driver: 'sqlite',
                    options: ['path' => $path],
                ),
                $this->loop,
            );
            $this->assertInstanceOf(SqliteConnection::class, $connection);
            $connection->execute('CREATE TABLE t (v INTEGER)');
            $connection->execute('INSERT INTO t (v) VALUES (?)', [5]);
            $this->assertSame(5, $connection->query('SELECT v FROM t')->scalar());
            $connection->close();
        });

        $this->assertFileExists($path);
    }

    #[Test]
    public function reusesAndRecoversStatementAfterConstraintError(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect();
            $db->execute('CREATE TABLE cache_items (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
            $sql = 'INSERT INTO cache_items (id, label) VALUES (?, ?)';
            $db->execute($sql, [1, 'first']);

            try {
                $db->execute($sql, [1, 'duplicate']);
                $this->fail('Expected UniqueConstraintViolationException');
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }

            $db->execute($sql, [2, 'second']);
            $rows = $db->query('SELECT id, label FROM cache_items ORDER BY id')->rows();
            $this->assertSame([
                ['id' => 1, 'label' => 'first'],
                ['id' => 2, 'label' => 'second'],
            ], $rows);
        });
    }
}
