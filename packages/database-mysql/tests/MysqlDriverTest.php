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

    #[Test]
    public function doesNotRequireOpensslButSuggestsIt(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('ext-openssl', $composer['require'] ?? []);
        self::assertArrayHasKey('ext-openssl', $composer['suggest'] ?? []);
    }

}
