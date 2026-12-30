<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Console\Console;
use Renesans\Console\Interaction;
use Renesans\Console\Output;
use Renesans\Console\Tests\Fixtures\ConflictOptionCommand;
use Renesans\Console\Tests\Fixtures\FailCommand;
use Renesans\Console\Tests\Fixtures\GreetCommand;
use Renesans\Console\Tests\Fixtures\InteractiveGreetCommand;
use Renesans\Console\Tests\Fixtures\PlainCommand;
use Renesans\Console\Tests\Fixtures\VerbosityCommand;

final class ConsoleGlobalOptionsTest extends TestCase
{
    /**
     * @param list<string> $argv
     * @param list<string> $inputLines
     * @return array{code: int, stdout: string, stderr: string, output: Output, interaction: ?Interaction}
     */
    private function runConsole(Console $console, array $argv, array $inputLines = []): array
    {
        $streams = $this->makeStreams();
        $input = fopen('php://memory', 'r+');

        if (!is_resource($input)) {
            self::fail('Unable to open memory stream');
        }

        foreach ($inputLines as $line) {
            fwrite($input, $line);
        }

        rewind($input);

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $interaction = new Interaction($input, $output);
            $code = $console->run($argv, $output, $interaction);

            $result = [
                'code' => $code,
                'stdout' => $this->streamContents($streams['stdout']),
                'stderr' => $this->streamContents($streams['stderr']),
                'output' => $output,
                'interaction' => $interaction,
            ];

            rewind($streams['stdout']);
            rewind($streams['stderr']);

            return $result;
        } finally {
            $this->closeStreams($streams);

            if (is_resource($input)) {
                fclose($input);
            }
        }
    }

    #[Test]
    public function itWorksWithCommandsImplementingOnlyCommandInterface(): void
    {
        $console = new Console();
        $console->add(new PlainCommand());

        $result = $this->runConsole($console, ['bin/console', 'plain']);

        self::assertSame(0, $result['code']);
        self::assertSame('plain' . PHP_EOL, $result['stdout']);
    }

    #[Test]
    public function itCallsInteractBeforeExecute(): void
    {
        $console = new Console();
        $command = new InteractiveGreetCommand();
        $console->add($command);

        $result = $this->runConsole($console, ['bin/console', 'interactive-greet'], ["Alice\n", "y\n"]);

        self::assertSame(0, $result['code']);
        self::assertTrue($command->interacted);
        self::assertSame('Your name? [world] Uppercase? (yes/no) HELLO, ALICE!' . PHP_EOL, $result['stdout']);
    }

    #[Test]
    public function itSkipsInteractWithNoInteractionOption(): void
    {
        $console = new Console();
        $command = new InteractiveGreetCommand();
        $console->add($command);

        foreach ([['bin/console', 'interactive-greet', '--no-interaction'], ['bin/console', 'interactive-greet', '-n']] as $argv) {
            $result = $this->runConsole($console, $argv);

            self::assertSame(0, $result['code']);
            self::assertFalse($command->interacted);
            self::assertSame('Hello, world!' . PHP_EOL, $result['stdout']);
        }
    }

    #[Test]
    public function itAppliesQuietOption(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        foreach ([['bin/console', 'greet', '--quiet'], ['bin/console', 'greet', '-q']] as $argv) {
            $result = $this->runConsole($console, $argv);

            self::assertSame(0, $result['code']);
            self::assertSame('', $result['stdout']);
            self::assertTrue($result['output']->isQuiet());
        }
    }

    #[Test]
    public function itAppliesVerboseOption(): void
    {
        $console = new Console();
        $console->add(new VerbosityCommand());

        $normal = $this->runConsole($console, ['bin/console', 'verbosity']);
        self::assertSame(Output::VERBOSITY_NORMAL . PHP_EOL, $normal['stdout']);

        foreach ([['bin/console', 'verbosity', '--verbose'], ['bin/console', 'verbosity', '-v']] as $argv) {
            $result = $this->runConsole($console, $argv);

            self::assertSame(Output::VERBOSITY_VERBOSE . PHP_EOL, $result['stdout']);
            self::assertSame(Output::VERBOSITY_VERBOSE, $result['output']->getVerbosity());
        }
    }

    #[Test]
    public function itAppliesAnsiAndNoAnsiOptions(): void
    {
        $console = new Console();
        $console->add(new VerbosityCommand());

        $ansi = $this->runConsole($console, ['bin/console', 'verbosity', '--ansi']);
        self::assertTrue($ansi['output']->isDecorated());

        $noAnsi = $this->runConsole($console, ['bin/console', 'verbosity', '--ansi', '--no-ansi']);
        self::assertFalse($noAnsi['output']->isDecorated());
    }

    #[Test]
    public function itShowsHelpThroughGlobalOptionAndExitsZero(): void
    {
        $console = new Console();
        $console->add(new GreetCommand());

        foreach ([['bin/console', 'greet', '--help'], ['bin/console', 'greet', '-h']] as $argv) {
            $result = $this->runConsole($console, $argv);

            self::assertSame(0, $result['code']);
            self::assertSame('', $result['stderr']);
            self::assertStringContainsString('Usage:', $result['stdout']);
            self::assertStringContainsString('--no-interaction', $result['stdout']);
            self::assertStringContainsString('--ansi', $result['stdout']);
        }
    }

    #[Test]
    public function itDoesNotDuplicateGlobalOptionsConflictingWithCommandOnes(): void
    {
        $console = new Console();
        $console->add(new ConflictOptionCommand());

        $result = $this->runConsole($console, ['bin/console', 'conflict', '--verbose=custom']);

        self::assertSame(0, $result['code']);
        self::assertSame('custom' . PHP_EOL, $result['stdout']);
    }

    #[Test]
    public function itKeepsErrorCodesAndWritesErrorsEvenInQuietMode(): void
    {
        $console = new Console();
        $console->add(new FailCommand());

        $result = $this->runConsole($console, ['bin/console', 'fail', '--quiet']);

        self::assertSame(1, $result['code']);
        self::assertSame('', $result['stdout']);
        self::assertSame('Command failed with an internal error.' . PHP_EOL, $result['stderr']);
    }
}
