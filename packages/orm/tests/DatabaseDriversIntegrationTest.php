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
use Renesans\Orm\QueryBuilder;
use Renesans\Orm\SchemaTool;
use Renesans\Orm\Tests\Fixtures\DriverAuthor;
use Renesans\Orm\Tests\Fixtures\DriverCheckEntity;
use Renesans\Orm\Tests\Fixtures\DriverNote;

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

    #[Test]
    public function itOrdersCountsAndPaginatesToManyJoinsOnPostgres(): void
    {
        $this->exerciseToManyJoin('pgsql');
    }

    #[Test]
    public function itOrdersCountsAndPaginatesToManyJoinsOnMysql(): void
    {
        $this->exerciseToManyJoin('mysql');
    }

    private function exerciseToManyJoin(string $driver): void
    {
        $class = $this->driverClass($driver);

        if (!class_exists($class)) {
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
            $tool = new SchemaTool($em, [DriverAuthor::class, DriverNote::class]);
            $tool->createSchema();

            try {
                $alice = new DriverAuthor('Alice');
                $bob = new DriverAuthor('Bob');
                $carol = new DriverAuthor('Carol');
                $em->persist($alice);
                $em->persist($bob);
                $em->persist($carol);
                $em->flush();

                foreach ([10, 50] as $score) {
                    $note = new DriverNote($score);
                    $note->setAuthor($alice);
                    $em->persist($note);
                }

                $bobNote = new DriverNote(30);
                $bobNote->setAuthor($bob);
                $carolNote = new DriverNote(40);
                $carolNote->setAuthor($carol);
                $em->persist($bobNote);
                $em->persist($carolNote);
                $em->flush();
                $em->clear();

                $asc = (new QueryBuilder($em, DriverAuthor::class, 'a'))
                    ->innerJoin('notes', 'n')
                    ->orderBy('n.score', 'ASC')
                    ->getResult();
                self::assertSame(['Alice', 'Bob', 'Carol'], array_map(
                    static fn (DriverAuthor $author): string => $author->getName(),
                    $asc,
                ));

                $desc = (new QueryBuilder($em, DriverAuthor::class, 'a'))
                    ->innerJoin('notes', 'n')
                    ->orderBy('n.score', 'DESC')
                    ->getResult();
                self::assertSame(['Alice', 'Carol', 'Bob'], array_map(
                    static fn (DriverAuthor $author): string => $author->getName(),
                    $desc,
                ));

                $page = (new QueryBuilder($em, DriverAuthor::class, 'a'))
                    ->innerJoin('notes', 'n')
                    ->orderBy('n.score', 'DESC')
                    ->paginate(1, 2);
                self::assertSame(3, $page->getTotal());
                self::assertSame(['Alice', 'Carol'], array_map(
                    static fn (DriverAuthor $author): string => $author->getName(),
                    $page->getItems(),
                ));

                $secondPage = (new QueryBuilder($em, DriverAuthor::class, 'a'))
                    ->innerJoin('notes', 'n')
                    ->orderBy('n.score', 'DESC')
                    ->paginate(2, 2);
                self::assertSame(3, $secondPage->getTotal());
                self::assertSame(['Bob'], array_map(
                    static fn (DriverAuthor $author): string => $author->getName(),
                    $secondPage->getItems(),
                ));
            } finally {
                $tool->dropSchema();
            }
        });

        self::assertTrue($connected);
    }

    private function driverClass(string $driver): string
    {
        return match ($driver) {
            'pgsql' => 'Renesans\\Database\\Postgres\\PostgresDriver',
            'mysql' => 'Renesans\\Database\\Mysql\\MysqlDriver',
            default => '',
        };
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
            [
                'connect_timeout' => 2.0,
                'request_timeout' => 3.0,
                'sslmode' => 'disable',
                'allow_public_key_retrieval' => $driver === 'mysql',
            ],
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
