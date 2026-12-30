<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Console\Console;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Console\Exception\ConsoleException;
use Renesans\Console\Output;
use Renesans\Console\Tests\Fixtures\CodeCommand;
use Renesans\Console\Tests\Fixtures\Dependency;
use Renesans\Console\Tests\Fixtures\FailCommand;
use Renesans\Console\Tests\Fixtures\GreetCommand;
use Renesans\Console\Tests\Fixtures\NotACommand;
use Renesans\Console\Tests\Fixtures\ServiceCommand;
use Renesans\Console\Tests\Fixtures\TestCommandProvider;
use Renesans\EventLoop\Loop;

final class ConsoleKernelTest extends TestCase
{
    protected function setUp(): void
    {
        Loop::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();
        parent::tearDown();
    }

    private function makeApp(mixed $commands = null): Application
    {
        $dir = $this->makeTempDirectory();
        $values = $commands === null ? [] : ['console' => ['commands' => $commands]];

        return new Application($dir, new Config($values), new Env());
    }

    #[Test]
    public function itLazilyCreatesConsoleWithBuiltInCommands(): void
    {
        $kernel = new ConsoleKernel($this->makeApp());
        $console = $kernel->getConsole();

        self::assertInstanceOf(Console::class, $console);
        self::assertSame($console, $kernel->getConsole());
        self::assertTrue($console->has('list'));
        self::assertTrue($console->has('help'));
    }

    #[Test]
    public function itRegistersCommandsFromObjectClassAndService(): void
    {
        $app = $this->makeApp([
            new CodeCommand(),
            GreetCommand::class,
            'console.service',
        ]);
        $service = new ServiceCommand(new Dependency());
        $app->getContainer()->value('console.service', $service);
        $kernel = new ConsoleKernel($app);

        $console = $kernel->getConsole();

        self::assertTrue($console->has('code'));
        self::assertTrue($console->has('greet'));
        self::assertTrue($console->has('service'));
        self::assertSame($service, $console->get('service'));
    }

    #[Test]
    public function itAutowiresClassCommandDependencies(): void
    {
        $app = $this->makeApp([ServiceCommand::class]);
        $app->getContainer()->value(Dependency::class, new Dependency());
        $kernel = new ConsoleKernel($app);

        $console = $kernel->getConsole();

        self::assertTrue($console->has('service'));
        self::assertInstanceOf(ServiceCommand::class, $console->get('service'));
    }

    #[Test]
    public function itRejectsNonArrayConfig(): void
    {
        $kernel = new ConsoleKernel($this->makeApp('invalid'));

        try {
            $kernel->getConsole();
            self::fail('Expected exception');
        } catch (ConsoleException $error) {
            self::assertStringContainsString('console.commands', $error->getMessage());
        }
    }

    #[Test]
    public function itRejectsInvalidConfigEntry(): void
    {
        $kernel = new ConsoleKernel($this->makeApp([123]));

        $this->expectException(ConsoleException::class);
        $kernel->getConsole();
    }

    #[Test]
    public function itRejectsEmptyStringConfigEntry(): void
    {
        $kernel = new ConsoleKernel($this->makeApp(['']));

        $this->expectException(ConsoleException::class);
        $kernel->getConsole();
    }

    #[Test]
    public function itRejectsUnknownCommandString(): void
    {
        $kernel = new ConsoleKernel($this->makeApp(['missing.command']));

        try {
            $kernel->getConsole();
            self::fail('Expected exception');
        } catch (ConsoleException $error) {
            self::assertStringContainsString('missing.command', $error->getMessage());
        }
    }

    #[Test]
    public function itRejectsObjectNotImplementingCommandInterface(): void
    {
        $kernel = new ConsoleKernel($this->makeApp([new NotACommand()]));

        $this->expectException(ConsoleException::class);
        $kernel->getConsole();
    }

    #[Test]
    public function itRejectsClassNotImplementingCommandInterface(): void
    {
        $kernel = new ConsoleKernel($this->makeApp([NotACommand::class]));

        try {
            $kernel->getConsole();
            self::fail('Expected exception');
        } catch (ConsoleException $error) {
            self::assertStringContainsString('must implement', $error->getMessage());
        }
    }

    #[Test]
    public function itRejectsServiceNotImplementingCommandInterface(): void
    {
        $app = $this->makeApp(['console.not_command']);
        $app->getContainer()->value('console.not_command', new NotACommand());
        $kernel = new ConsoleKernel($app);

        try {
            $kernel->getConsole();
            self::fail('Expected exception');
        } catch (ConsoleException $error) {
            self::assertStringContainsString('must implement', $error->getMessage());
        }
    }

    #[Test]
    public function itRejectsDuplicateConfiguredCommands(): void
    {
        $kernel = new ConsoleKernel($this->makeApp([new GreetCommand(), new GreetCommand()]));

        try {
            $kernel->getConsole();
            self::fail('Expected exception');
        } catch (ConsoleException $error) {
            self::assertStringContainsString('already exists', $error->getMessage());
        }
    }

    #[Test]
    public function itUsesProvidedConsoleInstance(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());
        $app = $this->makeApp('invalid');
        $kernel = new ConsoleKernel($app, $console);

        self::assertSame($console, $kernel->getConsole());
    }

    #[Test]
    public function itBootsApplicationRunsCommandAndShutsDown(): void
    {
        $app = $this->makeApp([new CodeCommand()]);
        $shutdown = false;
        $app->onShutdown(static function () use (&$shutdown): void {
            $shutdown = true;
        });
        $kernel = new ConsoleKernel($app);
        $streams = $this->makeStreams();

        try {
            self::assertFalse($app->isBooted());
            $output = new Output($streams['stdout'], $streams['stderr']);
            $code = $kernel->run(['bin/console', 'code', '3'], $output);

            self::assertSame(3, $code);
            self::assertTrue($app->isBooted());
            self::assertTrue($shutdown);
            self::assertTrue($app->isShutdown());
            self::assertSame('', $this->streamContents($streams['stdout']));
            self::assertSame('', $this->streamContents($streams['stderr']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itShutsDownEvenWhenCommandThrows(): void
    {
        $app = $this->makeApp([new FailCommand()]);
        $shutdown = false;
        $app->onShutdown(static function () use (&$shutdown): void {
            $shutdown = true;
        });
        $kernel = new ConsoleKernel($app);
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr']);
            $code = $kernel->run(['bin/console', 'fail'], $output);

            self::assertSame(1, $code);
            self::assertTrue($shutdown);
            self::assertTrue($app->isShutdown());
            self::assertStringContainsString('Command failed with an internal error.', $this->streamContents($streams['stderr']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itDoesNotMaskCommandExitCodeOrPrimaryErrorWhenShutdownFails(): void
    {
        $app = $this->makeApp([new CodeCommand()]);
        $app->onShutdown(static function (): void {
            throw new \RuntimeException('secret dsn shutdown');
        });
        $kernel = new ConsoleKernel($app);
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $code = $kernel->run(['bin/console', 'code', '3'], $output);

            self::assertSame(3, $code);
            self::assertTrue($app->isShutdown());
            $stderr = $this->streamContents($streams['stderr']);
            self::assertStringContainsString('Application shutdown failed.', $stderr);
            self::assertStringNotContainsString('secret dsn', $stderr);

            $verboseStreams = $this->makeStreams();

            try {
                $app2 = $this->makeApp([new CodeCommand()]);
                $app2->onShutdown(static function (): void {
                    throw new \RuntimeException('secret dsn shutdown');
                });
                $kernel2 = new ConsoleKernel($app2);
                $verboseOutput = new Output($verboseStreams['stdout'], $verboseStreams['stderr'], false);
                $verboseOutput->setVerbosity(Output::VERBOSITY_VERBOSE);
                $verboseCode = $kernel2->run(['bin/console', 'code', '0'], $verboseOutput);
                self::assertSame(1, $verboseCode);
                self::assertStringContainsString('secret dsn shutdown', $this->streamContents($verboseStreams['stderr']));
            } finally {
                $this->closeStreams($verboseStreams);
            }
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itResolvesCommandsRegisteredByProviderDuringBoot(): void
    {
        $app = $this->makeApp(['console.service']);
        $provider = new TestCommandProvider();
        $app->register($provider);
        $shutdown = false;
        $app->onShutdown(static function () use (&$shutdown): void {
            $shutdown = true;
        });
        $kernel = new ConsoleKernel($app);
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr']);
            $code = $kernel->run(['bin/console', 'service'], $output);

            self::assertSame(0, $code);
            self::assertTrue($provider->booted);
            self::assertTrue($shutdown);
            self::assertTrue($app->isShutdown());
            self::assertSame('injected value' . PHP_EOL, $this->streamContents($streams['stdout']));
            self::assertSame('', $this->streamContents($streams['stderr']));
        } finally {
            $this->closeStreams($streams);
        }
    }
}
