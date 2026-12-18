<?php

declare(strict_types=1);

namespace Renesans\Database\Tests;

require_once __DIR__ . '/DatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\CoroutineRequiredException;
use Renesans\Database\Exception\DatabaseException;
use Renesans\Database\Exception\DeadlockException;
use Renesans\Database\Exception\ForeignKeyConstraintViolationException;
use Renesans\Database\Exception\PoolTimeoutException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Exception\UniqueConstraintViolationException;

final class ExceptionTest extends DatabaseTestCase
{
    #[Test]
    public function itStoresSqlInQueryException(): void
    {
        $previous = new \RuntimeException('sqlstate');
        $exception = new QueryException('query failed', 'select 1', $previous);

        self::assertInstanceOf(DatabaseException::class, $exception);
        self::assertSame('query failed', $exception->getMessage());
        self::assertSame('select 1', $exception->getSql());
        self::assertSame($previous, $exception->getPrevious());
    }

    #[Test]
    public function itInheritsQuerySqlInConstraintExceptions(): void
    {
        $unique = new UniqueConstraintViolationException('duplicate', 'insert into t values (1)');
        $foreignKey = new ForeignKeyConstraintViolationException('fk violation', 'delete from t');
        $deadlock = new DeadlockException('deadlock', 'update t');

        self::assertInstanceOf(QueryException::class, $unique);
        self::assertSame('insert into t values (1)', $unique->getSql());
        self::assertInstanceOf(QueryException::class, $foreignKey);
        self::assertSame('delete from t', $foreignKey->getSql());
        self::assertInstanceOf(QueryException::class, $deadlock);
        self::assertSame('update t', $deadlock->getSql());
    }

    #[Test]
    public function itHasExpectedExceptionHierarchy(): void
    {
        self::assertInstanceOf(DatabaseException::class, new ConnectionException('closed'));
        self::assertInstanceOf(DatabaseException::class, new PoolTimeoutException('timeout'));
        self::assertInstanceOf(DatabaseException::class, new CoroutineRequiredException('coroutine'));
    }
}
