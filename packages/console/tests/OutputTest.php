<?php

declare(strict_types=1);

namespace Renesans\Console\Tests;

require_once __DIR__ . '/TestCase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Console\Output;

final class OutputTest extends TestCase
{
    #[Test]
    public function itWritesToStdoutAndStderrSeparately(): void
    {
        $streams = $this->makeStreams();
        $output = new Output($streams['stdout'], $streams['stderr']);

        try {
            $output->write('hello');
            $output->writeln(' world');
            $output->writeError('error');
            $output->writelnError(' message');

            self::assertSame('hello world' . PHP_EOL, $this->streamContents($streams['stdout']));
            self::assertSame('error message' . PHP_EOL, $this->streamContents($streams['stderr']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itWritesEmptyLines(): void
    {
        $streams = $this->makeStreams();
        $output = new Output($streams['stdout'], $streams['stderr']);

        try {
            $output->writeln();
            $output->writelnError();

            self::assertSame(PHP_EOL, $this->streamContents($streams['stdout']));
            self::assertSame(PHP_EOL, $this->streamContents($streams['stderr']));
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itRejectsInvalidStdout(): void
    {
        $streams = $this->makeStreams();

        try {
            $this->expectException(InvalidArgumentException::class);
            new Output('not-a-resource', $streams['stderr']);
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itRejectsInvalidStderr(): void
    {
        $streams = $this->makeStreams();

        try {
            $this->expectException(InvalidArgumentException::class);
            new Output($streams['stdout'], new \stdClass());
        } finally {
            $this->closeStreams($streams);
        }
    }

    #[Test]
    public function itRejectsClosedResource(): void
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fclose($stream);

        $this->expectException(InvalidArgumentException::class);
        new Output($stream);
    }
}
