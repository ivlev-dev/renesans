<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests\Command;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Bindings\Orm\Command\MakeEntityCommand;
use Renesans\Orm\Metadata\MetadataFactory;

final class MakeEntityCommandTest extends CommandTestCase
{
    private function makePlainApp(): Application
    {
        return new Application($this->tempDirectory(), new Config(), new Env());
    }

    #[Test]
    public function itGeneratesEntityWithNamespaceAndLoadsMetadata(): void
    {
        $app = $this->makePlainApp();
        $dir = $this->tempDirectory();
        $class = 'Renesans\\Orm\\Tests\\Command\\Generated\\UserProfile';

        $result = $this->runConsole(
            $app,
            [new MakeEntityCommand($app)],
            ['bin/console', 'make:entity', $class, '--path', $dir],
        );

        $file = $dir . '/UserProfile.php';

        self::assertSame(0, $result['code']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString($file, $result['stdout']);
        self::assertFileExists($file);

        $contents = (string) file_get_contents($file);
        self::assertStringContainsString("declare(strict_types=1);", $contents);
        self::assertStringContainsString("namespace Renesans\\Orm\\Tests\\Command\\Generated;", $contents);
        self::assertStringContainsString('use Renesans\\Orm\\Attribute\\Column;', $contents);
        self::assertStringContainsString('use Renesans\\Orm\\Attribute\\Entity;', $contents);
        self::assertStringContainsString("#[Entity(table: 'user_profile')]", $contents);
        self::assertStringContainsString('class UserProfile', $contents);
        self::assertStringContainsString("#[Column(type: 'int', primary: true, generated: true)]", $contents);
        self::assertStringContainsString('private ?int $id = null;', $contents);
        self::assertStringContainsString('public function getId(): ?int', $contents);
        self::assertStringContainsString('public function setId(?int $id): void', $contents);

        require_once $file;

        $metadataFactory = new MetadataFactory();
        $metadata = $metadataFactory->getMetadata($class);
        self::assertSame('user_profile', $metadata->tableName);
        self::assertSame(['id'], $metadata->idProperties);
        self::assertSame('int', $metadata->properties['id']->type);
        self::assertTrue($metadata->properties['id']->generated);
    }

    #[Test]
    public function itGeneratesEntityWithoutNamespace(): void
    {
        $app = $this->makePlainApp();
        $dir = $this->tempDirectory();

        $result = $this->runConsole(
            $app,
            [new MakeEntityCommand($app)],
            ['bin/console', 'make:entity', 'GeneratedWidget', '--path', $dir],
        );

        $file = $dir . '/GeneratedWidget.php';
        self::assertSame(0, $result['code']);
        self::assertFileExists($file);

        $contents = (string) file_get_contents($file);
        self::assertStringNotContainsString('namespace ', $contents);
        self::assertStringContainsString("#[Entity(table: 'generated_widget')]", $contents);
        self::assertStringContainsString('class GeneratedWidget', $contents);

        require_once $file;

        $metadata = (new MetadataFactory())->getMetadata('GeneratedWidget');
        self::assertSame('generated_widget', $metadata->tableName);
        self::assertSame(['id'], $metadata->idProperties);
    }

    #[Test]
    public function itUsesCustomTableOption(): void
    {
        $app = $this->makePlainApp();
        $dir = $this->tempDirectory();
        $class = 'Renesans\\Orm\\Tests\\Command\\Generated\\CustomThing';

        $result = $this->runConsole(
            $app,
            [new MakeEntityCommand($app)],
            ['bin/console', 'make:entity', $class, '--table', 'custom_things', '--path', $dir],
        );

        self::assertSame(0, $result['code']);
        $file = $dir . '/CustomThing.php';
        $contents = (string) file_get_contents($file);
        self::assertStringContainsString("#[Entity(table: 'custom_things')]", $contents);

        require_once $file;
        $metadata = (new MetadataFactory())->getMetadata($class);
        self::assertSame('custom_things', $metadata->tableName);
    }

    #[Test]
    public function itRefusesToOverwriteWithoutForceAndOverwritesWithForce(): void
    {
        $app = $this->makePlainApp();
        $dir = $this->tempDirectory();
        $class = 'Renesans\\Orm\\Tests\\Command\\Generated\\OverwriteMe';
        $command = new MakeEntityCommand($app);

        $first = $this->runConsole(
            $app,
            [$command],
            ['bin/console', 'make:entity', $class, '--table', 'first_table', '--path', $dir],
        );
        self::assertSame(0, $first['code']);
        $file = $dir . '/OverwriteMe.php';
        $original = (string) file_get_contents($file);

        $second = $this->runConsole(
            $app,
            [$command],
            ['bin/console', 'make:entity', $class, '--table', 'second_table', '--path', $dir],
        );
        self::assertSame(1, $second['code']);
        self::assertStringContainsString('already exists', $second['stderr']);
        self::assertSame($original, (string) file_get_contents($file));
        self::assertStringContainsString('first_table', $original);

        $third = $this->runConsole(
            $app,
            [$command],
            ['bin/console', 'make:entity', $class, '--table', 'second_table', '--path', $dir, '--force'],
        );
        self::assertSame(0, $third['code']);
        self::assertSame('', $third['stderr']);
        $updated = (string) file_get_contents($file);
        self::assertNotSame($original, $updated);
        self::assertStringContainsString('second_table', $updated);
        self::assertStringNotContainsString('first_table', $updated);
    }

    #[Test]
    public function itRejectsInvalidClassNames(): void
    {
        $app = $this->makePlainApp();
        $dir = $this->tempDirectory();
        $command = new MakeEntityCommand($app);

        foreach (['123Bad', 'App\\1Bad', 'App\\Entity\\', 'Bad-Name', 'App\\\\User'] as $invalid) {
            $result = $this->runConsole(
                $app,
                [$command],
                ['bin/console', 'make:entity', $invalid, '--path', $dir],
            );

            self::assertSame(1, $result['code'], $invalid);
            self::assertStringContainsString('Invalid entity class name', $result['stderr'], $invalid);
        }

        self::assertSame([], glob($dir . '/*.php') ?: []);
    }

    #[Test]
    public function itRejectsInvalidTableName(): void
    {
        $app = $this->makePlainApp();
        $dir = $this->tempDirectory();

        $result = $this->runConsole(
            $app,
            [new MakeEntityCommand($app)],
            ['bin/console', 'make:entity', 'SomeEntity', '--table', 'bad-table', '--path', $dir],
        );

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('Invalid table name', $result['stderr']);
        self::assertFileDoesNotExist($dir . '/SomeEntity.php');
    }

    #[Test]
    public function itUsesDefaultBasePathDirectoryAndCreatesIt(): void
    {
        $baseDir = $this->tempDirectory();
        $app = new Application($baseDir, new Config(), new Env());

        $result = $this->runConsole(
            $app,
            [new MakeEntityCommand($app)],
            ['bin/console', 'make:entity', 'DefaultPathEntity'],
        );

        $expected = $baseDir . '/src/Entity/DefaultPathEntity.php';
        self::assertSame(0, $result['code']);
        self::assertSame('', $result['stderr']);
        self::assertFileExists($expected);
        self::assertStringContainsString($expected, $result['stdout']);
    }

    #[Test]
    public function itIsRegisteredAndAutowiredThroughConsoleKernel(): void
    {
        $baseDir = $this->tempDirectory();
        $app = new Application($baseDir, new Config([
            'console' => ['commands' => [MakeEntityCommand::class]],
        ]), new Env());
        $kernel = new ConsoleKernel($app);
        $console = $kernel->getConsole();

        self::assertTrue($console->has('make:entity'));
        self::assertInstanceOf(MakeEntityCommand::class, $console->get('make:entity'));
        self::assertSame('Create a new entity class', $console->get('make:entity')->description());
    }
}
