<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Console\Output;

final class OutputFormattingTest extends TestCase
{
    #[Test]
    public function itFormatsNamedTagsWhenDecorated(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], true);
            $output->write('<info>a</info><comment>b</comment><question>c</question><error>d</error>');

            self::assertSame(
                "\033[32ma\033[0m\033[33mb\033[0m\033[36mc\033[0m\033[37;41md\033[0m",
                $this->streamContents($streams['stdout']),
            );
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itFormatsColorsBackgroundsAndOptions(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], true);

            self::assertSame(
                "\033[31m\033[44m\033[1mX\033[0m\033[31m\033[44m\033[0m",
                $output->formatTags('<fg=red><bg=blue><options=bold>X</>'),
            );
            self::assertSame("\033[4mY\033[0m", $output->formatTags('<options=underscore>Y</options=underscore>'));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itSupportsNestedTagsWithClosingShorthand(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], true);

            self::assertSame(
                "\033[32ma\033[31mb\033[0m\033[32mc\033[0m",
                $output->formatTags('<info>a<fg=red>b</>c</info>'),
            );
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itKeepsUnknownAndMalformedTagsAsText(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], true);

            self::assertSame('<unknown>x</unknown> <fg=purple>y</>', $output->formatTags('<unknown>x</unknown> <fg=purple>y</>'));
            self::assertSame('a < b', $output->formatTags('a < b'));
            self::assertSame('</info>', $output->formatTags('</info>'));
            self::assertSame('<info>', $output->formatTags('\\<info>'));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itStripsTagsWhenNotDecorated(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $output->writeln('<info>hello</info> <comment>world</comment>');
            $output->writelnError('<error>bad</error>');

            self::assertSame('hello world' . PHP_EOL, $this->streamContents($streams['stdout']));
            self::assertSame('bad' . PHP_EOL, $this->streamContents($streams['stderr']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itDetectsNonTtyStreamAsNotDecorated(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr']);

            self::assertFalse($output->isDecorated());
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itTogglesDecorationManually(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $output->setDecorated(true);
            self::assertTrue($output->isDecorated());
            $output->setDecorated(false);
            self::assertFalse($output->isDecorated());
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itSuppressesStdoutInQuietModeButKeepsUndecoratedErrors(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], true);
            $output->setQuiet(true);
            $output->writeln('<info>hidden</info>');
            $output->writelnError('<error>visible</error>');

            self::assertTrue($output->isQuiet());
            self::assertSame('', $this->streamContents($streams['stdout']));
            self::assertSame('visible' . PHP_EOL, $this->streamContents($streams['stderr']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itManagesVerbosityLevels(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            self::assertSame(Output::VERBOSITY_NORMAL, $output->getVerbosity());
            self::assertSame(0, Output::VERBOSITY_QUIET);
            self::assertSame(1, Output::VERBOSITY_NORMAL);
            self::assertSame(2, Output::VERBOSITY_VERBOSE);
            self::assertSame(3, Output::VERBOSITY_VERY_VERBOSE);
            self::assertSame(4, Output::VERBOSITY_DEBUG);

            $output->setVerbosity(Output::VERBOSITY_DEBUG);
            self::assertSame(Output::VERBOSITY_DEBUG, $output->getVerbosity());
            self::assertFalse($output->isQuiet());

            $output->setVerbosity(Output::VERBOSITY_QUIET);
            self::assertTrue($output->isQuiet());

            $output->setVerbosity(Output::VERBOSITY_NORMAL);
            self::assertFalse($output->isQuiet());

            $output->setQuiet(true);
            self::assertSame(Output::VERBOSITY_QUIET, $output->getVerbosity());
            $output->setQuiet(false);
            self::assertSame(Output::VERBOSITY_NORMAL, $output->getVerbosity());
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itRejectsInvalidVerbosity(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $this->expectException(InvalidArgumentException::class);
            $output->setVerbosity(5);
        } finally {
            $this->closeStreams($streams);
        }
    }
}
