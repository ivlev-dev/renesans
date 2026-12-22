<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests\Command;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Console\Console;
use Renesans\Console\Output;
use Renesans\Bindings\Orm\Command\SchemaCreateCommand;
use Renesans\Bindings\Orm\Command\SchemaDropCommand;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Tests\Fixtures\FinalEntity;

final class SchemaCommandsTest extends CommandTestCase
{
    #[Test]
    public function schemaCreateSqlPrintsStatementsWithoutExecuting(): void
    {
        $app = $this->makeApp([FinalEntity::class]);

        try {
            $this->runCoroutine(function () use ($app): void {
                $result = $this->runConsole(
                    $app,
                    [new SchemaCreateCommand($app)],
                    ['bin/console', 'orm:schema:create', '--sql'],
                );

                self::assertSame(0, $result['code']);
                self::assertSame('', $result['stderr']);
                self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "final_entities"', $result['stdout']);
                self::assertStringContainsString('"id" INTEGER PRIMARY KEY AUTOINCREMENT', $result['stdout']);
                self::assertNotContains('final_entities', $this->tableNames($app));
            });
        } finally {
            $this->runCoroutine(fn () => $this->shutdown($app));
        }
    }

    #[Test]
    public function schemaCreateCreatesSchemaAndIsIdempotent(): void
    {
        $app = $this->makeApp([FinalEntity::class]);

        try {
            $this->runCoroutine(function () use ($app): void {
                $create = new SchemaCreateCommand($app);
                $first = $this->runConsole(
                    $app,
                    [$create],
                    ['bin/console', 'orm:schema:create'],
                );

                self::assertSame(0, $first['code']);
                self::assertSame('', $first['stderr']);
                self::assertStringContainsString('Schema created.', $first['stdout']);
                self::assertContains('final_entities', $this->tableNames($app));

                $entityManager = $app->get(EntityManager::class);
                self::assertInstanceOf(EntityManager::class, $entityManager);
                $entity = new FinalEntity('Command');
                $entityManager->persist($entity);
                $entityManager->flush();
                self::assertNotNull($entity->getId());

                $second = $this->runConsole(
                    $app,
                    [$create],
                    ['bin/console', 'orm:schema:create'],
                );

                self::assertSame(0, $second['code']);
                self::assertStringContainsString('Schema created.', $second['stdout']);

                $entityManager->clear();
                $found = $entityManager->find(FinalEntity::class, $entity->getId());
                self::assertInstanceOf(FinalEntity::class, $found);
                self::assertSame('Command', $found->getName());
            });
        } finally {
            $this->runCoroutine(fn () => $this->shutdown($app));
        }
    }

    #[Test]
    public function schemaCreateFailsWithoutConfiguredClasses(): void
    {
        $app = $this->makeApp([]);

        try {
            $result = $this->runCoroutine(fn () => $this->runConsole(
                $app,
                [new SchemaCreateCommand($app)],
                ['bin/console', 'orm:schema:create'],
            ));

            self::assertSame(1, $result['code']);
            self::assertStringContainsString('No entity classes configured (orm.classes).', $result['stderr']);
            self::assertSame('', $result['stdout']);
        } finally {
            $this->runCoroutine(fn () => $this->shutdown($app));
        }
    }

    #[Test]
    public function schemaCreateFailsWhenClassesConfigMissing(): void
    {
        $app = $this->makeApp();

        try {
            $result = $this->runCoroutine(fn () => $this->runConsole(
                $app,
                [new SchemaCreateCommand($app)],
                ['bin/console', 'orm:schema:create'],
            ));

            self::assertSame(1, $result['code']);
            self::assertStringContainsString('No entity classes configured (orm.classes).', $result['stderr']);
        } finally {
            $this->runCoroutine(fn () => $this->shutdown($app));
        }
    }

    #[Test]
    public function schemaCreateFailsOnInvalidClassesConfig(): void
    {
        $app = $this->makeApp('not-an-array');

        try {
            $result = $this->runCoroutine(fn () => $this->runConsole(
                $app,
                [new SchemaCreateCommand($app)],
                ['bin/console', 'orm:schema:create'],
            ));

            self::assertSame(1, $result['code']);
            self::assertStringContainsString("orm.classes", $result['stderr']);
        } finally {
            $this->runCoroutine(fn () => $this->shutdown($app));
        }
    }

    #[Test]
    public function schemaDropRequiresForce(): void
    {
        $app = $this->makeApp([FinalEntity::class]);

        try {
            $this->runCoroutine(function () use ($app): void {
                $create = $this->runConsole($app, [new SchemaCreateCommand($app)], ['bin/console', 'orm:schema:create']);
                self::assertSame(0, $create['code']);

                $result = $this->runConsole(
                    $app,
                    [new SchemaDropCommand($app)],
                    ['bin/console', 'orm:schema:drop'],
                );

                self::assertSame(1, $result['code']);
                self::assertStringContainsString('Use --force to drop the schema.', $result['stderr']);
                self::assertSame('', $result['stdout']);
                self::assertContains('final_entities', $this->tableNames($app));
            });
        } finally {
            $this->runCoroutine(fn () => $this->shutdown($app));
        }
    }

    #[Test]
    public function schemaDropSqlPrintsStatementsWithoutExecuting(): void
    {
        $app = $this->makeApp([FinalEntity::class]);

        try {
            $this->runCoroutine(function () use ($app): void {
                $create = $this->runConsole($app, [new SchemaCreateCommand($app)], ['bin/console', 'orm:schema:create']);
                self::assertSame(0, $create['code']);

                $result = $this->runConsole(
                    $app,
                    [new SchemaDropCommand($app)],
                    ['bin/console', 'orm:schema:drop', '--sql'],
                );

                self::assertSame(0, $result['code']);
                self::assertSame('', $result['stderr']);
                self::assertStringContainsString('DROP TABLE IF EXISTS "final_entities"', $result['stdout']);
                self::assertContains('final_entities', $this->tableNames($app));
            });
        } finally {
            $this->runCoroutine(fn () => $this->shutdown($app));
        }
    }

    #[Test]
    public function schemaDropWithForceDropsSchema(): void
    {
        $app = $this->makeApp([FinalEntity::class]);

        try {
            $this->runCoroutine(function () use ($app): void {
                $create = $this->runConsole($app, [new SchemaCreateCommand($app)], ['bin/console', 'orm:schema:create']);
                self::assertSame(0, $create['code']);

                $result = $this->runConsole(
                    $app,
                    [new SchemaDropCommand($app)],
                    ['bin/console', 'orm:schema:drop', '--force'],
                );

                self::assertSame(0, $result['code']);
                self::assertSame('', $result['stderr']);
                self::assertStringContainsString('Schema dropped.', $result['stdout']);
                self::assertNotContains('final_entities', $this->tableNames($app));
            });
        } finally {
            $this->runCoroutine(fn () => $this->shutdown($app));
        }
    }

    #[Test]
    public function schemaDropFailsWithoutConfiguredClasses(): void
    {
        $app = $this->makeApp([]);

        try {
            $result = $this->runCoroutine(fn () => $this->runConsole(
                $app,
                [new SchemaDropCommand($app)],
                ['bin/console', 'orm:schema:drop', '--force'],
            ));

            self::assertSame(1, $result['code']);
            self::assertStringContainsString('No entity classes configured (orm.classes).', $result['stderr']);
        } finally {
            $this->runCoroutine(fn () => $this->shutdown($app));
        }
    }

    #[Test]
    public function commandsAreAutowiredByTheContainer(): void
    {
        $app = new Application($this->tempDirectory(), new \Renesans\Config\Config(), new \Renesans\Config\Env());
        $container = $app->getContainer();

        foreach ([SchemaCreateCommand::class, SchemaDropCommand::class] as $class) {
            $command = $container->get($class);
            self::assertInstanceOf($class, $command);
        }

        $console = new Console();
        $console->add($container->get(SchemaCreateCommand::class));
        $console->add($container->get(SchemaDropCommand::class));

        self::assertTrue($console->has('orm:schema:create'));
        self::assertTrue($console->has('orm:schema:drop'));
    }
}
