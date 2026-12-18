<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Exception\DeadlockException;
use Renesans\Database\Exception\ForeignKeyConstraintViolationException;
use Renesans\Database\Exception\QueryException;
use Renesans\Database\Exception\UniqueConstraintViolationException;
use Renesans\Database\Postgres\Internal\ErrorMapper;

final class ErrorMapperTest extends TestCase
{
    #[Test]
    public function mapsSqlStateToSpecificExceptions(): void
    {
        $unique = ErrorMapper::fromFields(['C' => '23505', 'M' => 'duplicate', 'D' => 'Key (id)'], 'INSERT ...');
        self::assertInstanceOf(UniqueConstraintViolationException::class, $unique);
        self::assertStringContainsString('SQLSTATE 23505: duplicate', $unique->getMessage());
        self::assertStringContainsString('Key (id)', $unique->getMessage());

        $fk = ErrorMapper::fromFields(['C' => '23503', 'M' => 'fk violation'], 'INSERT ...');
        self::assertInstanceOf(ForeignKeyConstraintViolationException::class, $fk);

        $deadlock = ErrorMapper::fromFields(['C' => '40P01', 'M' => 'deadlock'], null);
        self::assertInstanceOf(DeadlockException::class, $deadlock);

        $serialization = ErrorMapper::fromFields(['C' => '40001', 'M' => 'serialization'], null);
        self::assertInstanceOf(DeadlockException::class, $serialization);

        $generic = ErrorMapper::fromFields(['C' => '42601', 'M' => 'syntax error'], 'BAD SQL');
        self::assertInstanceOf(QueryException::class, $generic);
        self::assertStringContainsString('SQLSTATE 42601: syntax error', $generic->getMessage());
    }
}
