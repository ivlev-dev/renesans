<?php

declare(strict_types=1);

namespace Renesans\Logger\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Renesans\Logger\Exception\LoggerException;
use Renesans\Logger\LineFormatter;
use Renesans\Logger\LogRecord;
use Renesans\Logger\StreamHandler;

final class StreamHandlerTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->files = [];
    }

    private function tempFile(): string
    {
        $path = sys_get_temp_dir() . '/renesans-logger-' . bin2hex(random_bytes(8)) . '.log';
        $this->files[] = $path;

        return $path;
    }

    private function record(string $level, string $message = 'msg', string $channel = 'app'): LogRecord
    {
        return new LogRecord(
            $channel,
            $level,
            $message,
            [],
            new DateTimeImmutable('2026-01-02 03:04:05'),
        );
    }

    #[Test]
    public function itFiltersLevelsBelowMinLevel(): void
    {
        $path = $this->tempFile();
        $handler = new StreamHandler($path, new LineFormatter('{level}:{message}'), 'warning');
        $handler->handle($this->record('debug'));
        $handler->handle($this->record('info'));
        $handler->handle($this->record('notice'));
        $handler->handle($this->record('warning'));
        $handler->handle($this->record('error'));
        $handler->handle($this->record('critical'));
        $handler->handle($this->record('alert'));
        $handler->handle($this->record('emergency'));
        $handler->close();

        self::assertSame(
            "WARNING:msg\nERROR:msg\nCRITICAL:msg\nALERT:msg\nEMERGENCY:msg\n",
            file_get_contents($path),
        );
        self::assertSame('warning', $handler->getMinLevel());
        self::assertInstanceOf(LineFormatter::class, $handler->getFormatter());
    }

    #[Test]
    public function itAcceptsAllPsrLevelsAsMinLevel(): void
    {
        $levels = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];
        $stream = fopen('php://memory', 'r+');

        foreach ($levels as $level) {
            $handler = new StreamHandler($stream, null, strtoupper($level));
            self::assertSame($level, $handler->getMinLevel());
            $handler->close();
        }

        self::assertTrue(is_resource($stream));
        fclose($stream);
    }

    #[Test]
    public function itRejectsInvalidMinLevel(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new StreamHandler('php://memory', null, 'trace');
    }

    #[Test]
    public function itWritesToExternalResourceAndDoesNotCloseIt(): void
    {
        $stream = fopen('php://memory', 'r+');
        $handler = new StreamHandler($stream, new LineFormatter('{level}:{message}'));
        $handler->handle($this->record('info', 'hello'));
        $handler->close();
        $handler->close();

        self::assertTrue(is_resource($stream));
        rewind($stream);
        self::assertSame("INFO:hello\n", stream_get_contents($stream));
        fclose($stream);
    }

    #[Test]
    public function itLazilyOpensFileAndAppendsMultipleRecords(): void
    {
        $path = $this->tempFile();
        $handler = new StreamHandler($path, new LineFormatter('{level}:{message}'));

        self::assertFileDoesNotExist($path);

        $handler->handle($this->record('info', 'first'));
        $handler->handle($this->record('error', 'second'));
        $handler->close();
        $handler->close();

        $second = new StreamHandler($path, new LineFormatter('{level}:{message}'));
        $second->handle($this->record('warning', 'third'));
        $second->close();

        self::assertSame("INFO:first\nERROR:second\nWARNING:third\n", file_get_contents($path));
        self::assertFalse($this->handlerHasOpenStream($handler));
    }

    #[Test]
    public function itMapsStderrAndStdoutWithoutClosingThem(): void
    {
        $stderr = new StreamHandler('stderr');
        self::assertSame(STDERR, $this->handlerStream($stderr));
        $stderr->close();
        $stderr->close();
        self::assertTrue(is_resource(STDERR));

        $stdout = new StreamHandler('stdout');
        self::assertSame(STDOUT, $this->handlerStream($stdout));
        $stdout->close();
        $stdout->close();
        self::assertTrue(is_resource(STDOUT));
    }

    #[Test]
    public function itRejectsInvalidStreams(): void
    {
        foreach ([123, '', [], null, true] as $stream) {
            try {
                new StreamHandler($stream);
                self::fail('Expected LoggerException');
            } catch (LoggerException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itThrowsWhenFileCannotBeOpened(): void
    {
        $path = sys_get_temp_dir() . '/renesans-missing-' . bin2hex(random_bytes(8)) . '/app.log';
        $handler = new StreamHandler($path);

        try {
            $handler->handle($this->record('info'));
            self::fail('Expected LoggerException');
        } catch (LoggerException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itThrowsWhenWriteFails(): void
    {
        $path = $this->tempFile();
        file_put_contents($path, '');
        $stream = fopen($path, 'r');
        self::assertIsResource($stream);
        $handler = new StreamHandler($stream);

        try {
            $handler->handle($this->record('info'));
            self::fail('Expected LoggerException');
        } catch (LoggerException) {
            self::addToAssertionCount(1);
        } finally {
            $handler->close();
            fclose($stream);
        }
    }

    #[Test]
    public function itThrowsWhenUsedAfterClose(): void
    {
        $handler = new StreamHandler($this->tempFile());
        $handler->close();

        $this->expectException(LoggerException::class);
        $handler->handle($this->record('info'));
    }

    private function handlerStream(StreamHandler $handler): mixed
    {
        $property = new ReflectionProperty(StreamHandler::class, 'stream');

        return $property->getValue($handler);
    }

    private function handlerHasOpenStream(StreamHandler $handler): bool
    {
        return is_resource($this->handlerStream($handler));
    }
}
