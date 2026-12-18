<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Console\Output;
use Renesans\Console\Table;

final class TableTest extends TestCase
{
    #[Test]
    public function itRendersHeadersAndRowsWithBorders(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $table = new Table(['Name', 'Age'], [['Alice', '30'], ['Bob', '7']]);
            $table->render($output);

            $expected = implode(PHP_EOL, [
                '+-------+-----+',
                '| Name  | Age |',
                '+-------+-----+',
                '| Alice | 30  |',
                '| Bob   | 7   |',
                '+-------+-----+',
                '',
            ]);
            self::assertSame($expected, $this->streamContents($streams['stdout']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itFillsMissingCellsAndHandlesSetters(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $table = new Table();
            $table->setHeaders(['A', 'B', 'C'])->addRow(['x'])->setRows([['1', '2']]);
            $table->addRow([]);
            $table->render($output);

            $expected = implode(PHP_EOL, [
                '+---+---+---+',
                '| A | B | C |',
                '+---+---+---+',
                '| 1 | 2 |   |',
                '|   |   |   |',
                '+---+---+---+',
                '',
            ]);
            self::assertSame($expected, $this->streamContents($streams['stdout']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itRendersWithoutHeaders(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $table = new Table([], [['one', 'two']]);
            $table->render($output);

            $expected = implode(PHP_EOL, [
                '+-----+-----+',
                '| one | two |',
                '+-----+-----+',
                '',
            ]);
            self::assertSame($expected, $this->streamContents($streams['stdout']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itRendersNothingForEmptyTable(): void
    {
        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            (new Table())->render($output);

            self::assertSame('', $this->streamContents($streams['stdout']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itAccountsForMultibyteWidthWhenMbstringAvailable(): void
    {
        if (!function_exists('mb_strwidth')) {
            self::markTestSkipped('mbstring is not available');
        }

        $streams = $this->makeStreams();

        try {
            $output = new Output($streams['stdout'], $streams['stderr'], false);
            $table = new Table(['Имя'], [['Аня']]);
            $table->render($output);

            $expected = implode(PHP_EOL, [
                '+-----+',
                '| Имя |',
                '+-----+',
                '| Аня |',
                '+-----+',
                '',
            ]);
            self::assertSame($expected, $this->streamContents($streams['stdout']));
        } finally {
            $this->closeStreams($streams);
        }
    }
}
