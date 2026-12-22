<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/XmlTempFiles.php';
require_once __DIR__ . '/Fixtures/XmlEntities.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Database\ConnectionInterface;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Metadata\MetadataFactory;
use Renesans\Orm\Metadata\Xml\XmlMappingLoader;
use Renesans\Bindings\Orm\OrmServiceProvider;
use Renesans\Orm\SchemaTool;
use Renesans\Orm\Tests\Fixtures\XmlComment;
use Renesans\Orm\Tests\Fixtures\XmlPost;
use Renesans\Orm\Tests\Fixtures\XmlProfile;
use Renesans\Orm\Tests\Fixtures\XmlTag;
use Renesans\Orm\Tests\Fixtures\XmlTempFiles;
use Renesans\Orm\Tests\Fixtures\XmlUser;

final class XmlOrmServiceProviderTest extends TestCase
{
    use XmlTempFiles;

    protected function tearDown(): void
    {
        $this->cleanupXmlTempFiles();
        parent::tearDown();
    }

    #[Test]
    public function itLoadsXmlMappingsFromConfiguration(): void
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
            'orm' => [
                'classes' => [
                    XmlUser::class,
                    XmlProfile::class,
                    XmlPost::class,
                    XmlComment::class,
                    XmlTag::class,
                ],
                'xml_mappings' => __DIR__ . '/Fixtures/xml/entities.xml',
            ],
        ]);

        $app = new Application(sys_get_temp_dir(), $config);
        $app->register(new OrmServiceProvider())->boot();

        $this->runCoroutine(function () use ($app): void {
            $metadataFactory = $app->get(MetadataFactory::class);
            self::assertInstanceOf(MetadataFactory::class, $metadataFactory);
            self::assertInstanceOf(XmlMappingLoader::class, $metadataFactory->getXmlLoader());
            self::assertTrue($metadataFactory->getXmlLoader()?->has(XmlUser::class) ?? false);
            self::assertSame($app->get(XmlMappingLoader::class), $metadataFactory->getXmlLoader());

            $entityManager = $app->get(EntityManager::class);
            self::assertInstanceOf(EntityManager::class, $entityManager);
            $metadata = $entityManager->getClassMetadata(XmlUser::class);
            self::assertSame('xml_users', $metadata->tableName);
            self::assertSame(['id'], $metadata->idProperties);

            $schemaTool = $app->get(SchemaTool::class);
            self::assertInstanceOf(SchemaTool::class, $schemaTool);
            $schemaTool->createSchema();

            $user = new XmlUser('Provider');
            $entityManager->persist($user);
            $entityManager->flush();
            $id = $user->getId();
            self::assertNotNull($id);
            $entityManager->clear();
            $loaded = $entityManager->find(XmlUser::class, $id);
            self::assertInstanceOf(XmlUser::class, $loaded);
            self::assertSame('Provider', $loaded->getName());

            $connection = $app->get(ConnectionInterface::class);
            self::assertInstanceOf(ConnectionInterface::class, $connection);
            self::assertSame(1, (int) $connection->query('SELECT COUNT(*) FROM xml_users')->scalar());

            $app->shutdown();
        });
    }

    #[Test]
    public function itFallsBackToConfigOrmDirectory(): void
    {
        $basePath = $this->xmlDirectory();
        mkdir($basePath . '/config/orm', 0777, true);
        file_put_contents(
            $basePath . '/config/orm/entities.xml',
            (string) file_get_contents(__DIR__ . '/Fixtures/xml/entities.xml'),
        );
        $config = new Config([
            'database' => [
                'default' => 'sqlite',
                'connections' => [
                    'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
                ],
            ],
            'orm' => ['classes' => [XmlUser::class]],
        ]);

        $app = new Application($basePath, $config);
        $app->register(new OrmServiceProvider())->boot();

        $this->runCoroutine(function () use ($app): void {
            $factory = $app->get(MetadataFactory::class);
            self::assertInstanceOf(MetadataFactory::class, $factory);
            self::assertInstanceOf(XmlMappingLoader::class, $factory->getXmlLoader());
            self::assertSame('xml_users', $factory->getMetadata(XmlUser::class)->tableName);
            $app->shutdown();
        });
    }

    #[Test]
    public function itUsesNoXmlLoaderWithoutConfigurationOrDirectory(): void
    {
        $config = new Config([
            'database' => [
                'default' => 'sqlite',
                'connections' => [
                    'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
                ],
            ],
        ]);
        $basePath = $this->xmlDirectory();
        $app = new Application($basePath, $config);
        $app->register(new OrmServiceProvider())->boot();

        $this->runCoroutine(function () use ($app): void {
            $factory = $app->get(MetadataFactory::class);
            self::assertInstanceOf(MetadataFactory::class, $factory);
            self::assertNull($factory->getXmlLoader());
            $app->shutdown();
        });
    }

    #[Test]
    public function itRejectsInvalidXmlMappingsConfigurationType(): void
    {
        $config = new Config([
            'database' => [
                'default' => 'sqlite',
                'connections' => [
                    'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
                ],
            ],
            'orm' => ['xml_mappings' => 123],
        ]);
        $app = new Application($this->xmlDirectory(), $config);

        $this->expectException(OrmException::class);
        $app->register(new OrmServiceProvider())->boot();
    }
}
