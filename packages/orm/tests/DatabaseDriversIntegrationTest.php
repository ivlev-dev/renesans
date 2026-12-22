<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\DriverInterface;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Orm\EntityManager;
use Renesans\Orm\SchemaTool;
use Renesans\Orm\Tests\Fixtures\DriverCheckEntity;

final class DatabaseDriversIntegrationTest extends TestCase
{
    #[Test]
    public function itCreatesDropsAndPersistsOnPostgres(): void
    {
        $this->exerciseDriver('pgsql');
    }

    #[Test]
    public function itCreatesDropsAndPersistsOnMysql(): void
    {
        $this->exerciseDriver('mysql');
    }

    private function exerciseDriver(string $driver): void
    {
        $class = match ($driver) {
            'pgsql' => 'Renesans\\Database\\Postgres\\PostgresDriver',
            'mysql' => 'Renesans\\Database\\Mysql\\MysqlDriver',
            default => null,
        };

        if ($class === null || !class_exists($class)) {
            self::markTestSkipped("Driver class for {$driver} is not available");
        }

        $connected = false;

        $this->runCoroutine(function () use ($driver, $class, &$connected): void {
            try {
                $connection = $this->connectReal($driver, $class);
            } catch (ConnectionException) {
                self::markTestSkipped("Database server for {$driver} is not available");
            }

            $connected = true;
            $this->connections[] = $connection;
            $em = new EntityManager($connection);
            $tool = new SchemaTool($em, [DriverCheckEntity::class]);
            $tool->createSchema();

            $entity = new DriverCheckEntity('one');
            $em->persist($entity);
            $em->flush();
            self::assertNotNull($entity->getId());
            $em->clear();

            $loaded = $em->find(DriverCheckEntity::class, $entity->getId());
            self::assertInstanceOf(DriverCheckEntity::class, $loaded);
            self::assertSame('one', $loaded->getName());
            $loaded->setName('two');
            $em->flush();
            $em->clear();

            $updated = $em->find(DriverCheckEntity::class, $entity->getId());
            self::assertInstanceOf(DriverCheckEntity::class, $updated);
            self::assertSame('two', $updated->getName());
            $em->remove($updated);
            $em->flush();
            self::assertNull($em->find(DriverCheckEntity::class, $entity->getId()));

            $tool->dropSchema();
        });

        self::assertTrue($connected);
    }

    private function connectReal(string $driver, string $class): ConnectionInterface
    {
        $host = $this->env($driver === 'pgsql' ? 'POSTGRES_HOST' : 'MYSQL_HOST', $driver === 'pgsql' ? 'postgres' : 'mysql');
        $port = (int) $this->env($driver === 'pgsql' ? 'POSTGRES_PORT' : 'MYSQL_PORT', $driver === 'pgsql' ? '5432' : '3306');
        $database = $this->env($driver === 'pgsql' ? 'POSTGRES_DB' : 'MYSQL_DATABASE', 'renesans');
        $user = $this->env($driver === 'pgsql' ? 'POSTGRES_USER' : 'MYSQL_USER', 'renesans');
        $password = $this->env($driver === 'pgsql' ? 'POSTGRES_PASSWORD' : 'MYSQL_PASSWORD', 'renesans');

        $options = new ConnectionOptions(
            $driver,
            $host,
            $port,
            $database,
            $user,
            $password,
            ['connect_timeout' => 2.0, 'request_timeout' => 3.0],
        );

        $instance = new $class();
        self::assertInstanceOf(DriverInterface::class, $instance);

        return $instance->connect($options, $this->loop);
    }

    private function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }
}
