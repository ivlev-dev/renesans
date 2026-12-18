<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Mysql\MysqlDriver;

final class MysqlDriverTest extends TestCase
{
    #[Test]
    public function reportsMysqlDriverName(): void
    {
        $driver = new MysqlDriver();

        self::assertSame('mysql', $driver->getName());
    }
}
