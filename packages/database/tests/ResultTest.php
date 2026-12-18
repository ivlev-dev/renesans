<?php

declare(strict_types=1);

namespace Renesans\Database\Tests;

require_once __DIR__ . '/DatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\Result;

final class ResultTest extends DatabaseTestCase
{
    #[Test]
    public function itCreatesEmptyResult(): void
    {
        $result = new Result();

        self::assertSame([], $result->rows());
        self::assertSame(0, $result->rowCount());
        self::assertSame(0, $result->affectedRows());
        self::assertNull($result->lastInsertId());
        self::assertNull($result->first());
        self::assertNull($result->scalar());
        self::assertSame([], $result->column());
    }

    #[Test]
    public function itExposesRowsAndMetadata(): void
    {
        $rows = [
            ['id' => 1, 'name' => 'alpha'],
            ['id' => 2, 'name' => 'beta'],
        ];
        $result = new Result($rows, 3, '42');

        self::assertSame($rows, $result->rows());
        self::assertSame(2, $result->rowCount());
        self::assertSame(3, $result->affectedRows());
        self::assertSame('42', $result->lastInsertId());
        self::assertSame($rows[0], $result->first());
        self::assertSame(1, $result->scalar());
        self::assertSame([1, 2], $result->column());
        self::assertSame(['alpha', 'beta'], $result->column(1));
        self::assertSame([], $result->column(5));
    }

    #[Test]
    public function itNormalizesRowKeysToAList(): void
    {
        $result = new Result([5 => ['value' => 'a'], 9 => ['value' => 'b']]);

        self::assertSame([['value' => 'a'], ['value' => 'b']], $result->rows());
        self::assertSame('a', $result->scalar());
    }
}
