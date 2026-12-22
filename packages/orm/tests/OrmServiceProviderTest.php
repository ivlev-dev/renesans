<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionPool;
use Renesans\Orm\EntityManager;
use Renesans\Orm\EventManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Metadata\MetadataFactory;
use Renesans\Bindings\Orm\OrmServiceProvider;
use Renesans\Orm\SchemaTool;
use Renesans\Orm\Tests\Fixtures\User;

final class OrmServiceProviderTest extends TestCase
{
    #[Test]
    public function itRegistersServicesSingletonAndClosesPoolsOnShutdown(): void
    {
        $path = $this->tempDatabasePath();
        $config = new Config([
            'database' => [
                'default' => 'sqlite',
                'connections' => [
                    'sqlite' => [
                        'driver' => 'sqlite',
                        'database' => $path,
                        'pool' => ['max_connections' => 2],
                    ],
                ],
            ],
            'orm' => ['classes' => [User::class]],
        ]);

        $app = new Application(sys_get_temp_dir(), $config);
        $provider = new OrmServiceProvider();
        $app->register($provider)->boot();

        $this->runCoroutine(function () use ($app, $path): void {
            $pool = $app->get('database.default');
            self::assertInstanceOf(ConnectionPool::class, $pool);
            self::assertSame($pool, $app->get('sqlite'));
            self::assertSame($pool, $app->get('database.connection.sqlite'));
            self::assertSame($pool, $app->get('db.sqlite'));
            self::assertSame($pool, $app->get(ConnectionInterface::class));
            self::assertSame($pool, $app->get(ConnectionPool::class));
            self::assertSame(1, $pool->query('SELECT 1')->scalar());

            $metadataFactory = $app->get(MetadataFactory::class);
            self::assertInstanceOf(MetadataFactory::class, $metadataFactory);
            self::assertSame($metadataFactory, $app->get(MetadataFactory::class));

            $events = $app->get(EventManager::class);
            self::assertInstanceOf(EventManager::class, $events);
            self::assertSame($events, $app->get(EventManager::class));

            $entityManager = $app->get(EntityManager::class);
            self::assertInstanceOf(EntityManager::class, $entityManager);
            self::assertSame($entityManager, $app->get(EntityManager::class));
            self::assertSame($pool, $entityManager->getConnection());
            self::assertSame($metadataFactory, $entityManager->getMetadataFactory());
            self::assertSame($events, $entityManager->getEventManager());

            $schemaTool = $app->get(SchemaTool::class);
            self::assertInstanceOf(SchemaTool::class, $schemaTool);
            self::assertSame($schemaTool, $app->get(SchemaTool::class));
            $schemaTool->createSchema();
            $user = new User('Provider', 20);
            $entityManager->persist($user);
            $entityManager->flush();
            self::assertSame(1, (int) $pool->query('SELECT COUNT(*) FROM users')->scalar());

            $app->shutdown();
            self::assertTrue($app->isShutdown());
            self::assertTrue($pool->isClosed());
        });

        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($path . $suffix)) {
                @unlink($path . $suffix);
            }
        }
    }

    #[Test]
    public function itRejectsUnknownDatabaseDriver(): void
    {
        $config = new Config([
            'database' => [
                'default' => 'bad',
                'connections' => [
                    'bad' => ['driver' => 'oracle'],
                ],
            ],
        ]);
        $app = new Application(sys_get_temp_dir(), $config);

        $this->expectException(OrmException::class);
        $app->register(new OrmServiceProvider())->boot();
    }

    #[Test]
    public function itRejectsMissingDefaultConnection(): void
    {
        $config = new Config([
            'database' => [
                'default' => 'missing',
                'connections' => [
                    'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
                ],
            ],
        ]);
        $app = new Application(sys_get_temp_dir(), $config);

        $this->expectException(OrmException::class);
        $app->register(new OrmServiceProvider())->boot();
    }

    #[Test]
    public function itRejectsNonArrayOrmClassesConfig(): void
    {
        $config = new Config([
            'database' => [
                'default' => 'sqlite',
                'connections' => [
                    'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
                ],
            ],
            'orm' => ['classes' => 'not-an-array'],
        ]);
        $app = new Application(sys_get_temp_dir(), $config);
        $app->register(new OrmServiceProvider())->boot();
        $thrown = false;

        try {
            $app->get(SchemaTool::class);
        } catch (OrmException) {
            $thrown = true;
        } finally {
            $this->runCoroutine(static function () use ($app): void {
                if (!$app->isShutdown()) {
                    $app->shutdown();
                }
            });
        }

        self::assertTrue($thrown);
    }
}
