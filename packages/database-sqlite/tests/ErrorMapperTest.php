<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Exception\DeadlockException;
use Renesans\Database\Exception\ForeignKeyConstraintViolationException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Exception\UniqueConstraintViolationException;
use Renesans\Database\Sqlite\Internal\ErrorMapper;

final class ErrorMapperTest extends TestCase
{
    #[Test]
    public function mapsUniqueConstraintViolation(): void
    {
        $error = ErrorMapper::map('UNIQUE constraint failed: users.email', 'INSERT INTO users VALUES (?)');

        $this->assertInstanceOf(UniqueConstraintViolationException::class, $error);
        $this->assertSame('INSERT INTO users VALUES (?)', $error->getSql());
    }

    #[Test]
    public function mapsForeignKeyConstraintViolation(): void
    {
        $error = ErrorMapper::map('FOREIGN KEY constraint failed', 'INSERT INTO posts VALUES (?)');

        $this->assertInstanceOf(ForeignKeyConstraintViolationException::class, $error);
        $this->assertSame('INSERT INTO posts VALUES (?)', $error->getSql());
    }

    #[Test]
    public function mapsLockAndBusyErrorsToDeadlock(): void
    {
        foreach ([
            'database is locked',
            'database table is locked',
            'SQLITE_BUSY: database is busy',
        ] as $message) {
            $error = ErrorMapper::map($message, 'UPDATE t SET a = 1');
            $this->assertInstanceOf(DeadlockException::class, $error, $message);
            $this->assertInstanceOf(QueryException::class, $error);
        }
    }

    #[Test]
    public function mapsOtherErrorsToQueryException(): void
    {
        $error = ErrorMapper::map('near "SELEC": syntax error', 'SELEC 1');

        $this->assertSame(QueryException::class, $error::class);
        $this->assertSame('near "SELEC": syntax error', $error->getMessage());
        $this->assertSame('SELEC 1', $error->getSql());
    }

    #[Test]
    public function mapsWorkerErrorResponse(): void
    {
        $error = ErrorMapper::fromResponse([
            'ok' => false,
            'code' => 19,
            'message' => 'UNIQUE constraint failed: t.a',
        ], 'INSERT INTO t VALUES (?)');

        $this->assertInstanceOf(UniqueConstraintViolationException::class, $error);
        $this->assertSame('UNIQUE constraint failed: t.a', $error->getMessage());
    }

    #[Test]
    public function usesFallbackMessageWhenResponseHasNoMessage(): void
    {
        $error = ErrorMapper::fromResponse(['ok' => false], 'SELECT 1');

        $this->assertSame(QueryException::class, $error::class);
        $this->assertSame('SQLite query failed', $error->getMessage());
        $this->assertSame('SELECT 1', $error->getSql());
    }
}
