<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Console\Exception\ConsoleException;
use Renesans\Console\Interaction;
use Renesans\Console\Output;

final class InteractionTest extends TestCase
{
    /**
     * @param list<string> $lines
     * @return array{interaction: Interaction, streams: array{stdout: resource, stderr: resource}, input: resource}
     */
    private function makeInteraction(array $lines): array
    {
        $input = fopen('php://memory', 'r+');
        $streams = $this->makeStreams();

        if (!is_resource($input)) {
            self::fail('Unable to open memory stream');
        }

        foreach ($lines as $line) {
            fwrite($input, $line);
        }

        rewind($input);
        $output = new Output($streams['stdout'], $streams['stderr'], false);

        return [
            'interaction' => new Interaction($input, $output),
            'streams' => $streams,
            'input' => $input,
        ];
    }

    /**
     * @param array{interaction: Interaction, streams: array{stdout: resource, stderr: resource}, input: resource} $context
     */
    private function closeContext(array $context): void
    {
        $this->closeStreams($context['streams']);

        if (is_resource($context['input'])) {
            fclose($context['input']);
        }
    }

    #[Test]
    public function itAsksAndReturnsTrimmedAnswer(): void
    {
        $context = $this->makeInteraction(["  Alice  \n"]);

        try {
            $answer = $context['interaction']->ask('Your name?');

            self::assertSame('Alice', $answer);
            self::assertStringContainsString('Your name?', $this->streamContents($context['streams']['stdout']));
        } finally {
            $this->closeContext($context);
        }
    }

    #[Test]
    public function itUsesDefaultForEmptyInput(): void
    {
        $context = $this->makeInteraction(["\n"]);

        try {
            self::assertSame('world', $context['interaction']->ask('Name?', 'world'));
            self::assertStringContainsString('[world]', $this->streamContents($context['streams']['stdout']));
        } finally {
            $this->closeContext($context);
        }
    }

    #[Test]
    public function itReturnsDefaultOnEofForAsk(): void
    {
        $context = $this->makeInteraction([]);

        try {
            self::assertSame('fallback', $context['interaction']->ask('Name?', 'fallback'));
        } finally {
            $this->closeContext($context);
        }
    }

    #[Test]
    public function itThrowsOnEofWithoutDefault(): void
    {
        $context = $this->makeInteraction([]);

        try {
            $this->expectException(ConsoleException::class);
            $context['interaction']->ask('Name?');
        } finally {
            $this->closeContext($context);
        }
    }

    #[Test]
    public function itRetriesAskWhenValidatorFails(): void
    {
        $context = $this->makeInteraction(["bad\n", "42\n"]);
        $calls = 0;
        $validator = static function (string $value) use (&$calls): int {
            $calls++;

            if (!ctype_digit($value)) {
                throw new InvalidArgumentException('Must be a number');
            }

            return (int) $value;
        };

        try {
            $result = $context['interaction']->ask('Count?', null, $validator);

            self::assertSame(42, $result);
            self::assertSame(2, $calls);
            self::assertStringContainsString('Must be a number', $this->streamContents($context['streams']['stderr']));
        } finally {
            $this->closeContext($context);
        }
    }

    #[Test]
    public function itConfirmsWithEnglishAndRussianAnswers(): void
    {
        foreach ([['y', true], ['YES', true], ['д', true], ['Да', true], ['n', false], ['NO', false], ['н', false], ['нет', false]] as [$answer, $expected]) {
            $context = $this->makeInteraction([$answer . "\n"]);

            try {
                self::assertSame($expected, $context['interaction']->confirm('Continue?'));
            } finally {
                $this->closeContext($context);
            }
        }
    }

    #[Test]
    public function itUsesConfirmDefaultOnEmptyAndEofAndRetriesInvalid(): void
    {
        $empty = $this->makeInteraction(["\n"]);

        try {
            self::assertTrue($empty['interaction']->confirm('Continue?'));
            self::assertTrue($empty['interaction']->confirm('Continue?', true));
        } finally {
            $this->closeContext($empty);
        }

        $eof = $this->makeInteraction([]);

        try {
            self::assertFalse($eof['interaction']->confirm('Continue?', false));
        } finally {
            $this->closeContext($eof);
        }

        $retry = $this->makeInteraction(["maybe\n", "yes\n"]);

        try {
            self::assertTrue($retry['interaction']->confirm('Continue?', false));
            self::assertStringContainsString(
                'Please answer yes or no.',
                $this->streamContents($retry['streams']['stderr']),
            );
        } finally {
            $this->closeContext($retry);
        }
    }

    #[Test]
    public function itChoosesFromListByIndexValueOrDefault(): void
    {
        $byIndex = $this->makeInteraction(["2\n"]);

        try {
            self::assertSame('b', $byIndex['interaction']->choice('Pick', ['a', 'b', 'c']));
        } finally {
            $this->closeContext($byIndex);
        }

        $byValue = $this->makeInteraction(["c\n"]);

        try {
            self::assertSame('c', $byValue['interaction']->choice('Pick', ['a', 'b', 'c']));
        } finally {
            $this->closeContext($byValue);
        }

        $byDefault = $this->makeInteraction(["\n"]);

        try {
            self::assertSame('b', $byDefault['interaction']->choice('Pick', ['a', 'b', 'c'], 'b'));
        } finally {
            $this->closeContext($byDefault);
        }
    }

    #[Test]
    public function itChoosesFromAssocByIndexKeyOrDefault(): void
    {
        $byIndex = $this->makeInteraction(["1\n"]);

        try {
            self::assertSame('redis', $byIndex['interaction']->choice('Driver', ['redis' => 'Redis', 'pg' => 'Postgres']));
        } finally {
            $this->closeContext($byIndex);
        }

        $byKey = $this->makeInteraction(["pg\n"]);

        try {
            self::assertSame('pg', $byKey['interaction']->choice('Driver', ['redis' => 'Redis', 'pg' => 'Postgres']));
        } finally {
            $this->closeContext($byKey);
        }

        $byDefault = $this->makeInteraction(["\n"]);

        try {
            self::assertSame('pg', $byDefault['interaction']->choice('Driver', ['redis' => 'Redis', 'pg' => 'Postgres'], 'pg'));
        } finally {
            $this->closeContext($byDefault);
        }
    }

    #[Test]
    public function itRetriesChoiceOnInvalidInputAndHandlesEof(): void
    {
        $retry = $this->makeInteraction(["invalid\n", "2\n"]);

        try {
            self::assertSame('b', $retry['interaction']->choice('Pick', ['a', 'b']));
            self::assertStringContainsString('not valid', $this->streamContents($retry['streams']['stderr']));
        } finally {
            $this->closeContext($retry);
        }

        $eofDefault = $this->makeInteraction([]);

        try {
            self::assertSame('a', $eofDefault['interaction']->choice('Pick', ['a', 'b'], 'a'));
        } finally {
            $this->closeContext($eofDefault);
        }

        $eofNoDefault = $this->makeInteraction([]);

        try {
            $this->expectException(ConsoleException::class);
            $eofNoDefault['interaction']->choice('Pick', ['a', 'b']);
        } finally {
            $this->closeContext($eofNoDefault);
        }
    }

    #[Test]
    public function itRejectsEmptyChoicesAndInvalidDefault(): void
    {
        $context = $this->makeInteraction([]);

        try {
            try {
                $context['interaction']->choice('Pick', []);
                self::fail('Expected exception');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            $this->expectException(InvalidArgumentException::class);
            $context['interaction']->choice('Pick', ['a', 'b'], 'z');
        } finally {
            $this->closeContext($context);
        }
    }

    #[Test]
    public function itRejectsInvalidInputStream(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Interaction('not-a-stream');
    }
}
