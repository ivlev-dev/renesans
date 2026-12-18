<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Console\Exception\ConsoleException;
use Renesans\Console\Exception\InvalidInputException;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;

final class InputDefinitionTest extends TestCase
{
    private function makeDefinition(): InputDefinition
    {
        return new InputDefinition()
            ->addArgument(new InputArgument('name', '', false, 'default-name'))
            ->addOption(new InputOption('verbose', 'v', InputOption::VALUE_NONE))
            ->addOption(new InputOption('force', 'f', InputOption::VALUE_NONE))
            ->addOption(new InputOption('name-option', 'n', InputOption::VALUE_REQUIRED))
            ->addOption(new InputOption('color', 'c', InputOption::VALUE_OPTIONAL, '', 'blue'))
            ->addOption(new InputOption('tag', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY));
    }

    #[Test]
    public function itParsesLongOptionsWithEqualsAndSpace(): void
    {
        $definition = $this->makeDefinition();

        $input = $definition->parse(['--name-option=foo']);
        self::assertSame('foo', $input->getOption('name-option'));
        self::assertTrue($input->hasOption('name-option'));

        $input = $definition->parse(['--name-option', 'bar']);
        self::assertSame('bar', $input->getOption('name-option'));

        $input = $definition->parse(['--name-option', '-5']);
        self::assertSame('-5', $input->getOption('name-option'));

        $input = $definition->parse(['--name-option=']);
        self::assertSame('', $input->getOption('name-option'));
    }

    #[Test]
    public function itRequiresValueForRequiredLongOption(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->makeDefinition()->parse(['--name-option']);
    }

    #[Test]
    public function itHandlesOptionalLongOption(): void
    {
        $definition = $this->makeDefinition();

        $input = $definition->parse([]);
        self::assertSame('blue', $input->getOption('color'));
        self::assertFalse($input->hasOption('color'));

        $input = $definition->parse(['--color=red']);
        self::assertSame('red', $input->getOption('color'));
        self::assertTrue($input->hasOption('color'));

        $input = $definition->parse(['--color']);
        self::assertTrue($input->getOption('color'));
        self::assertTrue($input->hasOption('color'));
    }

    #[Test]
    public function itHandlesValueNoneLongOption(): void
    {
        $definition = $this->makeDefinition();

        $input = $definition->parse(['--verbose']);
        self::assertTrue($input->getOption('verbose'));
        self::assertTrue($input->hasOption('verbose'));

        $input = $definition->parse(['--verbose', '--verbose']);
        self::assertTrue($input->getOption('verbose'));

        $input = $definition->parse([]);
        self::assertFalse($input->getOption('verbose'));
        self::assertFalse($input->hasOption('verbose'));
    }

    #[Test]
    public function itRejectsValueForValueNoneLongOption(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->makeDefinition()->parse(['--verbose=true']);
    }

    #[Test]
    public function itAccumulatesArrayLongOptionValues(): void
    {
        $definition = $this->makeDefinition();

        $input = $definition->parse(['--tag=a', '--tag', 'b']);
        self::assertSame(['a', 'b'], $input->getOption('tag'));
        self::assertTrue($input->hasOption('tag'));

        $input = $definition->parse(['--tag=one']);
        self::assertSame(['one'], $input->getOption('tag'));

        $input = $definition->parse([]);
        self::assertSame([], $input->getOption('tag'));
        self::assertFalse($input->hasOption('tag'));
    }

    #[Test]
    public function itRejectsUnknownLongOptionWithNameInMessage(): void
    {
        try {
            $this->makeDefinition()->parse(['--nope']);
            self::fail('Expected exception');
        } catch (InvalidInputException $error) {
            self::assertStringContainsString('--nope', $error->getMessage());
        }
    }

    #[Test]
    public function itParsesShortOptionsInAllForms(): void
    {
        $definition = $this->makeDefinition();

        $input = $definition->parse(['-v']);
        self::assertTrue($input->getOption('verbose'));

        $input = $definition->parse(['-nvalue']);
        self::assertSame('value', $input->getOption('name-option'));

        $input = $definition->parse(['-n=value']);
        self::assertSame('value', $input->getOption('name-option'));

        $input = $definition->parse(['-n', 'value']);
        self::assertSame('value', $input->getOption('name-option'));

        $input = $definition->parse(['-n', '-5']);
        self::assertSame('-5', $input->getOption('name-option'));

        $input = $definition->parse(['-c']);
        self::assertTrue($input->getOption('color'));

        $input = $definition->parse(['-c=red']);
        self::assertSame('red', $input->getOption('color'));

        $input = $definition->parse(['-cred']);
        self::assertSame('red', $input->getOption('color'));
    }

    #[Test]
    public function itRequiresValueForRequiredShortOption(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->makeDefinition()->parse(['-n']);
    }

    #[Test]
    public function itParsesGroupedShortOptions(): void
    {
        $definition = $this->makeDefinition();

        $input = $definition->parse(['-vf']);
        self::assertTrue($input->getOption('verbose'));
        self::assertTrue($input->getOption('force'));

        $input = $definition->parse(['-vfnvalue']);
        self::assertTrue($input->getOption('verbose'));
        self::assertTrue($input->getOption('force'));
        self::assertSame('value', $input->getOption('name-option'));

        $input = $definition->parse(['-vfn', 'value']);
        self::assertTrue($input->getOption('verbose'));
        self::assertTrue($input->getOption('force'));
        self::assertSame('value', $input->getOption('name-option'));
    }

    #[Test]
    public function itAccumulatesArrayShortOptionValues(): void
    {
        $definition = $this->makeDefinition();
        $input = $definition->parse(['-ta', '-t', 'b', '-tc']);

        self::assertSame(['a', 'b', 'c'], $input->getOption('tag'));
    }

    #[Test]
    public function itRejectsValueForValueNoneShortOption(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->makeDefinition()->parse(['-v=1']);
    }

    #[Test]
    public function itRejectsUnknownShortOptionWithNameInMessage(): void
    {
        try {
            $this->makeDefinition()->parse(['-z']);
            self::fail('Expected exception');
        } catch (InvalidInputException $error) {
            self::assertStringContainsString('-z', $error->getMessage());
        }
    }

    #[Test]
    public function itStopsParsingOptionsAfterDoubleDash(): void
    {
        $definition = new InputDefinition()
            ->addArgument(new InputArgument('value'))
            ->addOption(new InputOption('verbose', 'v', InputOption::VALUE_NONE));

        $input = $definition->parse(['--verbose', '--', '--not-an-option']);

        self::assertTrue($input->getOption('verbose'));
        self::assertSame('--not-an-option', $input->getArgument('value'));

        $input = $definition->parse(['--', '-v']);
        self::assertFalse($input->getOption('verbose'));
        self::assertSame('-v', $input->getArgument('value'));
    }

    #[Test]
    public function itDistributesPositionalArgumentsAndDefaults(): void
    {
        $definition = new InputDefinition()
            ->addArgument(new InputArgument('first', '', true))
            ->addArgument(new InputArgument('second', '', false, 'default'));

        $input = $definition->parse(['one']);
        self::assertSame('one', $input->getArgument('first'));
        self::assertSame('default', $input->getArgument('second'));
        self::assertTrue($input->hasArgument('first'));
        self::assertTrue($input->hasArgument('second'));

        $input = $definition->parse(['one', 'two']);
        self::assertSame('one', $input->getArgument('first'));
        self::assertSame('two', $input->getArgument('second'));
        self::assertSame(['first' => 'one', 'second' => 'two'], $input->getArguments());
    }

    #[Test]
    public function itThrowsOnMissingRequiredArgument(): void
    {
        $definition = new InputDefinition()->addArgument(new InputArgument('name', '', true));

        try {
            $definition->parse([]);
            self::fail('Expected exception');
        } catch (InvalidInputException $error) {
            self::assertStringContainsString('name', $error->getMessage());
        }
    }

    #[Test]
    public function itThrowsOnTooManyArguments(): void
    {
        $definition = new InputDefinition()
            ->addArgument(new InputArgument('first', '', false, null));

        $this->expectException(InvalidInputException::class);
        $definition->parse(['one', 'two']);
    }

    #[Test]
    public function itLetsArrayArgumentConsumeAllRemainingTokens(): void
    {
        $definition = new InputDefinition()
            ->addArgument(new InputArgument('command', '', false, null))
            ->addArgument(new InputArgument('files', '', false, [], true));

        $input = $definition->parse(['run', 'a', 'b', 'c']);
        self::assertSame('run', $input->getArgument('command'));
        self::assertSame(['a', 'b', 'c'], $input->getArgument('files'));

        $input = $definition->parse(['run']);
        self::assertSame('run', $input->getArgument('command'));
        self::assertSame([], $input->getArgument('files'));

        $definitionWithOptionalFirst = new InputDefinition()
            ->addArgument(new InputArgument('command', '', false, 'default'))
            ->addArgument(new InputArgument('files', '', false, [], true));

        $input = $definitionWithOptionalFirst->parse(['run']);
        self::assertSame('run', $input->getArgument('command'));
        self::assertSame([], $input->getArgument('files'));
    }

    #[Test]
    public function itThrowsWhenRequiredArrayArgumentIsMissing(): void
    {
        $definition = new InputDefinition()
            ->addArgument(new InputArgument('files', '', true, null, true));

        $this->expectException(InvalidInputException::class);
        $definition->parse([]);
    }

    #[Test]
    public function itReturnsInputInstanceAndDefaults(): void
    {
        $definition = $this->makeDefinition();
        $input = $definition->parse([]);

        self::assertInstanceOf(Input::class, $input);
        self::assertSame('default-name', $input->getArgument('name'));
        self::assertSame('default-name', $input->getArguments()['name']);
        self::assertSame(
            ['verbose' => false, 'force' => false, 'name-option' => null, 'color' => 'blue', 'tag' => []],
            $input->getOptions(),
        );
    }

    #[Test]
    public function itMarksOptionAsProvidedEvenWhenValueMatchesDefault(): void
    {
        $definition = new InputDefinition()
            ->addOption(new InputOption('color', null, InputOption::VALUE_OPTIONAL, '', 'blue'));

        $input = $definition->parse(['--color=blue']);

        self::assertTrue($input->hasOption('color'));
        self::assertSame('blue', $input->getOption('color'));
    }

    #[Test]
    public function itRejectsUnknownNamesOnInput(): void
    {
        $input = $this->makeDefinition()->parse([]);

        $this->expectException(InvalidArgumentException::class);
        $input->getOption('missing');
    }

    #[Test]
    public function itRejectsUnknownArgumentNameOnInput(): void
    {
        $input = $this->makeDefinition()->parse([]);

        $this->expectException(InvalidArgumentException::class);
        $input->getArgument('missing');
    }

    #[Test]
    public function itRejectsDuplicateArgument(): void
    {
        $this->expectException(ConsoleException::class);
        new InputDefinition()
            ->addArgument(new InputArgument('name'))
            ->addArgument(new InputArgument('name'));
    }

    #[Test]
    public function itRejectsRequiredArgumentAfterOptional(): void
    {
        $this->expectException(ConsoleException::class);
        new InputDefinition()
            ->addArgument(new InputArgument('first', '', false))
            ->addArgument(new InputArgument('second', '', true));
    }

    #[Test]
    public function itRejectsDuplicateOptionName(): void
    {
        try {
            new InputDefinition()
                ->addOption(new InputOption('verbose', 'v'))
                ->addOption(new InputOption('verbose', 'x'));
            self::fail('Expected exception');
        } catch (ConsoleException $error) {
            self::assertStringContainsString('verbose', $error->getMessage());
        }
    }

    #[Test]
    public function itRejectsDuplicateOptionShortcut(): void
    {
        try {
            new InputDefinition()
                ->addOption(new InputOption('verbose', 'v'))
                ->addOption(new InputOption('version', 'v'));
            self::fail('Expected exception');
        } catch (ConsoleException $error) {
            self::assertStringContainsString('v', $error->getMessage());
        }
    }

    #[Test]
    public function itProvidesDefinitionGetters(): void
    {
        $definition = $this->makeDefinition();

        self::assertTrue($definition->hasArgument('name'));
        self::assertFalse($definition->hasArgument('missing'));
        self::assertSame('name', $definition->getArgument('name')->getName());
        self::assertArrayHasKey('name', $definition->getArguments());

        self::assertTrue($definition->hasOption('verbose'));
        self::assertFalse($definition->hasOption('missing'));
        self::assertSame('verbose', $definition->getOption('verbose')->getName());
        self::assertArrayHasKey('verbose', $definition->getOptions());
    }

    #[Test]
    public function itThrowsOnUnknownDefinitionNames(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->makeDefinition()->getArgument('missing');
    }

    #[Test]
    public function itThrowsOnUnknownOptionInDefinition(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->makeDefinition()->getOption('missing');
    }
}
