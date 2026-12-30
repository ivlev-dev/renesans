<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Console\Command\HelpCommand;
use Renesans\Console\Command\ListCommand;
use Renesans\Console\Console;
use Renesans\Console\Exception\CommandNotFoundException;
use Renesans\Console\Exception\ConsoleException;
use Renesans\Console\Output;
use Renesans\Console\Tests\Fixtures\CodeCommand;
use Renesans\Console\Tests\Fixtures\EmptyNameCommand;
use Renesans\Console\Tests\Fixtures\FailCommand;
use Renesans\Console\Tests\Fixtures\GreetCommand;
use Renesans\Console\Tests\Fixtures\InputErrorCommand;

final class ConsoleTest extends TestCase
{
    /**
     * @param list<string> $argv
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runConsole(Console $console, array $argv): array
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr']);
            $code = $console->run($argv, $output);

            return [
                'code' => $code,
                'stdout' => $this->streamContents($streams['stdout']),
                'stderr' => $this->streamContents($streams['stderr']),
            ];
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itHasBuiltInCommands(): void
    {
        $console = new Console();

        self::assertTrue($console->has('list'));
        self::assertTrue($console->has('help'));
        self::assertFalse($console->has('missing'));
        self::assertInstanceOf(ListCommand::class, $console->get('list'));
        self::assertInstanceOf(HelpCommand::class, $console->get('help'));
    }

    #[Test]
    public function itThrowsForUnknownCommandOnGet(): void
    {
        $console = new Console();

        $this->expectException(CommandNotFoundException::class);
        $console->get('missing');
    }

    #[Test]
    public function itRejectsDuplicateCommand(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        $this->expectException(ConsoleException::class);
        $console->add(new GreetCommand());
    }

    #[Test]
    public function itRejectsEmptyCommandName(): void
    {
        $console = new Console();

        $this->expectException(ConsoleException::class);
        $console->add(new EmptyNameCommand());
    }

    #[Test]
    public function itSortsCommandsByName(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());
        $console->add(new CodeCommand());

        self::assertSame(['code', 'greet', 'help', 'list'], array_keys($console->commands()));
    }

    #[Test]
    public function itRunsListCommandWhenNoTokensGiven(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        $result = $this->runConsole($console, []);

        self::assertSame(0, $result['code']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString('Available commands:', $result['stdout']);
        self::assertStringContainsString('greet', $result['stdout']);
        self::assertStringContainsString('Greet someone', $result['stdout']);
        self::assertStringContainsString('help', $result['stdout']);
        self::assertStringContainsString('list', $result['stdout']);
    }

    #[Test]
    public function itRunsListCommandWhenOnlyScriptNameGiven(): void
    {
        $console = new Console();

        $result = $this->runConsole($console, ['bin/console']);

        self::assertSame(0, $result['code']);
        self::assertStringContainsString('Available commands:', $result['stdout']);
    }

    #[Test]
    public function itShowsListOnGlobalHelpOption(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        foreach ([['bin/console', '--help'], ['bin/console', '-h']] as $argv) {
            $result = $this->runConsole($console, $argv);

            self::assertSame(0, $result['code']);
            self::assertSame('', $result['stderr']);
            self::assertStringContainsString('Available commands:', $result['stdout']);
            self::assertStringContainsString('greet', $result['stdout']);
        }
    }

    #[Test]
    public function itRunsCommandWithArgumentsAndOptions(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        $result = $this->runConsole(
            $console,
            ['bin/console', 'greet', 'Alice', '-u', '--times=2', '--tag=a', '-T', 'b'],
        );

        self::assertSame(0, $result['code']);
        self::assertSame('', $result['stderr']);
        self::assertSame(
            str_repeat('HELLO, ALICE! [a,b]' . PHP_EOL, 2),
            $result['stdout'],
        );
    }

    #[Test]
    public function itUsesCommandArgumentDefaults(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        $result = $this->runConsole($console, ['bin/console', 'greet']);

        self::assertSame(0, $result['code']);
        self::assertSame('Hello, world!' . PHP_EOL, $result['stdout']);
    }

    #[Test]
    public function itReturnsCommandExitCode(): void
    {
        $console = new Console();
        $console->add(new CodeCommand());

        $result = $this->runConsole($console, ['bin/console', 'code', '1']);

        self::assertSame(1, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertSame('', $result['stderr']);
    }

    #[Test]
    public function itReturnsTwoForUnknownCommand(): void
    {
        $console = new Console();

        $result = $this->runConsole($console, ['bin/console', 'nope']);

        self::assertSame(2, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertSame('Command "nope" is not defined.' . PHP_EOL, $result['stderr']);
    }

    #[Test]
    public function itReturnsTwoForInvalidInput(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        $result = $this->runConsole($console, ['bin/console', 'greet', '--unknown']);

        self::assertSame(2, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('--unknown', $result['stderr']);
    }

    #[Test]
    public function itReturnsTwoForMissingOptionValue(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        $result = $this->runConsole($console, ['bin/console', 'greet', '--times']);

        self::assertSame(2, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString('--times', $result['stderr']);
    }

    #[Test]
    public function itReturnsTwoForInvalidInputExceptionFromCommand(): void
    {
        $console = new Console();
        $console->add(new InputErrorCommand());

        $result = $this->runConsole($console, ['bin/console', 'input-error']);

        self::assertSame(2, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertSame('bad input' . PHP_EOL, $result['stderr']);
    }

    #[Test]
    public function itReturnsOneForUnhandledExceptionFromCommand(): void
    {
        $console = new Console();
        $console->add(new FailCommand());

        $result = $this->runConsole($console, ['bin/console', 'fail']);

        self::assertSame(1, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertSame('Command failed with an internal error.' . PHP_EOL, $result['stderr']);
    }

    #[Test]
    public function itShowsUnhandledExceptionDetailsOnlyInVerboseMode(): void
    {
        $console = new Console();
        $console->add(new FailCommand());

        $result = $this->runConsole($console, ['bin/console', 'fail', '-v']);

        self::assertSame(1, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertSame('boom' . PHP_EOL, $result['stderr']);
    }

    #[Test]
    public function itShowsGeneralHelp(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        $result = $this->runConsole($console, ['bin/console', 'help']);

        self::assertSame(0, $result['code']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString('Available commands:', $result['stdout']);
        self::assertStringContainsString('greet', $result['stdout']);
        self::assertStringContainsString('Run "help <command>"', $result['stdout']);
    }

    #[Test]
    public function itShowsCommandHelp(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        $result = $this->runConsole($console, ['bin/console', 'help', 'greet']);

        self::assertSame(0, $result['code']);
        self::assertSame('', $result['stderr']);
        self::assertStringContainsString('greet', $result['stdout']);
        self::assertStringContainsString('Greet someone', $result['stdout']);
        self::assertStringContainsString('Usage:', $result['stdout']);
        self::assertStringContainsString('greet [options] [arguments]', $result['stdout']);
        self::assertStringContainsString('Arguments:', $result['stdout']);
        self::assertStringContainsString('name', $result['stdout']);
        self::assertStringContainsString('optional', $result['stdout']);
        self::assertStringContainsString('default=world', $result['stdout']);
        self::assertStringContainsString('Person to greet', $result['stdout']);
        self::assertStringContainsString('Options:', $result['stdout']);
        self::assertStringContainsString('-u, --uppercase', $result['stdout']);
        self::assertStringContainsString('none', $result['stdout']);
        self::assertStringContainsString('Uppercase output', $result['stdout']);
        self::assertStringContainsString('-t, --times', $result['stdout']);
        self::assertStringContainsString('required', $result['stdout']);
        self::assertStringContainsString('default=1', $result['stdout']);
        self::assertStringContainsString('-T, --tag', $result['stdout']);
        self::assertStringContainsString('array', $result['stdout']);
        self::assertStringContainsString('-h, --help', $result['stdout']);
    }

    #[Test]
    public function itReturnsTwoForUnknownCommandInHelp(): void
    {
        $console = new Console();

        $result = $this->runConsole($console, ['bin/console', 'help', 'nope']);

        self::assertSame(2, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertSame('Command "nope" is not defined.' . PHP_EOL, $result['stderr']);
    }

    #[Test]
    public function itShowsCommandHelpOnCommandHelpOption(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        foreach ([['bin/console', 'greet', '--help'], ['bin/console', 'greet', '-h']] as $argv) {
            $result = $this->runConsole($console, $argv);

            self::assertSame(0, $result['code']);
            self::assertSame('', $result['stderr']);
            self::assertStringContainsString('Greet someone', $result['stdout']);
            self::assertStringContainsString('Usage:', $result['stdout']);
            self::assertStringNotContainsString('Hello,', $result['stdout']);
        }
    }
}
