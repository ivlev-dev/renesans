<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\DriverInterface;
use Renesans\Database\Sqlite\SqliteDriver;

require_once __DIR__ . '/SqliteTestCase.php';

final class SqliteDriverTest extends SqliteTestCase
{
    #[Test]
    public function exposesDriverMetadata(): void
    {
        $driver = new SqliteDriver();

        $this->assertInstanceOf(DriverInterface::class, $driver);
        $this->assertSame('sqlite', $driver->getName());
    }

    #[Test]
    public function connectsAndReturnsSqliteConnection(): void
    {
        $driver = new SqliteDriver();
        $connection = $driver->connect(new ConnectionOptions(driver: 'sqlite'), $this->loop);

        $this->assertInstanceOf(ConnectionInterface::class, $connection);
        $this->assertSame('sqlite', $connection->getDriverName());
        $connection->close();
    }

    #[Test]
    public function rejectsInvalidOptionTypesAndValues(): void
    {
        $driver = new SqliteDriver();
        $invalidOptions = [
            ['busy_timeout' => 'fast'],
            ['busy_timeout' => -1],
            ['request_timeout' => 'slow'],
            ['request_timeout' => 0],
            ['journal_mode' => 123],
            ['synchronous' => 1],
        ];

        foreach ($invalidOptions as $options) {
            try {
                $driver->connect(
                    new ConnectionOptions(driver: 'sqlite', options: $options),
                    $this->loop,
                );
                $this->fail('Expected InvalidArgumentException for ' . \json_encode($options));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function acceptsNumericStringOptions(): void
    {
        $this->runCoroutine(function (): void {
            $db = $this->connect(':memory:', [
                'busy_timeout' => '1500',
                'request_timeout' => '2.5',
                'journal_mode' => 'MEMORY',
                'synchronous' => 'OFF',
            ]);
            $this->assertSame(1500, (int) $db->query('PRAGMA busy_timeout')->scalar());
            $this->assertSame('memory', $db->query('PRAGMA journal_mode')->scalar());
            $this->assertSame(0, (int) $db->query('PRAGMA synchronous')->scalar());
        });
    }
}
