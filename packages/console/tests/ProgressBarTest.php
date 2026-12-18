<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Console\Output;
use Renesans\Console\ProgressBar;

final class ProgressBarTest extends TestCase
{
    #[Test]
    public function itRendersProgressInDecoratedMode(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], true);
            $bar = new ProgressBar($output, 4);
            $bar->start();
            $bar->advance(2);

            self::assertSame(2, $bar->getProgress());
            self::assertSame(4, $bar->getMax());
            self::assertSame(
                "\r[>         ] 0%\r[=====>    ] 50%",
                $this->streamContents($streams['stdout']),
            );

            $bar->finish();

            self::assertSame(
                "\r[>         ] 0%\r[=====>    ] 50%\r[==========] 100%" . PHP_EOL,
                $this->streamContents($streams['stdout']),
            );
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itSupportsSetProgressAndClampsToMax(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], true);
            $bar = new ProgressBar($output);
            $bar->start(8);
            $bar->setProgress(4);
            self::assertSame(4, $bar->getProgress());
            $bar->setProgress(100);
            self::assertSame(8, $bar->getProgress());
            $bar->finish();
            $bar->finish();

            self::assertSame(
                "\r[>         ] 0%\r[=====>    ] 50%\r[==========] 100%\r[==========] 100%" . PHP_EOL,
                $this->streamContents($streams['stdout']),
            );
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itOnlyOutputsFinalStateWhenNotDecorated(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $bar = new ProgressBar($output, 4);
            $bar->start();
            $bar->advance();
            $bar->advance();

            self::assertSame('', $this->streamContents($streams['stdout']));

            $bar->finish();

            self::assertSame('[==========] 100%' . PHP_EOL, $this->streamContents($streams['stdout']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itOutputsNothingInQuietMode(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], true);
            $output->setQuiet(true);
            $bar = new ProgressBar($output, 2);
            $bar->start();
            $bar->advance();
            $bar->finish();

            self::assertSame('', $this->streamContents($streams['stdout']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itAvoidsDivisionByZeroWithZeroMax(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], true);
            $bar = new ProgressBar($output, 0);
            $bar->start();
            $bar->finish();

            self::assertSame(
                "\r[>         ] 0%\r[==========] 100%" . PHP_EOL,
                $this->streamContents($streams['stdout']),
            );
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itRejectsNegativeMax(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $this->expectException(InvalidArgumentException::class);
            new ProgressBar($output, -1);
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itRejectsNegativeStepAndProgress(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $bar = new ProgressBar($output, 10);
            $this->expectException(InvalidArgumentException::class);
            $bar->advance(-1);
        } finally {
            $this->closeStreams($streams);
        }
    }
}
