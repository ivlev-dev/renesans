<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\Internal\ConnectionReader;
use Renesans\Http\Internal\EmptyStream;
use Renesans\Http\Internal\HttpException;
use Renesans\Server\Connection;
use Renesans\Server\ServerOptions;

final class ConnectionReaderTest extends TestCase
{
    /**
     * @param callable(ConnectionReader): void $callback
     */
    private function withReader(string $data, callable $callback): void
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);

        if ($pair === false) {
            $this->fail('Unable to create socket pair');
        }

        $loop = new EventLoop();
        $connection = new Connection(1, $pair[0], '127.0.0.1:1', '127.0.0.1:2', new ServerOptions(), $loop);

        try {
            \fwrite($pair[1], $data);
            \stream_socket_shutdown($pair[1], \STREAM_SHUT_WR);

            $callback(new ConnectionReader($connection, 8192));
        } finally {
            $connection->close();

            if (\is_resource($pair[1])) {
                \fclose($pair[1]);
            }
        }
    }

    #[Test]
    public function sequentialReadsReuseBufferWithoutLosingRemainder(): void
    {
        $this->withReader("first\r\nsecond\r\n\r\nBODYLINE\r\nTAIL", static function (ConnectionReader $reader): void {
            self::assertSame('first', $reader->readLine(64, 400));
            self::assertSame('second', $reader->readHeaderBlock(1024, 431));
            self::assertSame('BODYLINE', $reader->readLine(64, 400));
            self::assertSame('TAIL', $reader->readUpTo(4));
            self::assertSame('', $reader->readUpTo(10));
            self::assertSame(0, $reader->bufferedLength());
        });
    }

    #[Test]
    public function headerLinesAreParsedAcrossBufferAndLimitsApply(): void
    {
        $this->withReader("A: 1\r\nB: 2\r\n\r\nrest", static function (ConnectionReader $reader): void {
            self::assertSame(['A: 1', 'B: 2'], $reader->readHeaderLines(64, 1024, 10, 431));
            self::assertSame('rest', $reader->readUpTo(4));
        });

        $this->withReader("A: 1\r\nB: 2\r\n\r\n", static function (ConnectionReader $reader): void {
            try {
                $reader->readHeaderLines(64, 1024, 1, 431);
                self::fail('Expected HttpException');
            } catch (HttpException $exception) {
                self::assertSame(431, $exception->getStatusCode());
            }
        });
    }

    #[Test]
    public function exactIntoAndPrefixReadsConsumeExpectedBytes(): void
    {
        $this->withReader("abcdef", static function (ConnectionReader $reader): void {
            self::assertSame('abcd', $reader->readExact(4));
            self::assertSame('ef', $reader->readExact(2));

            try {
                $reader->readExact(1);
                self::fail('Expected HttpException');
            } catch (HttpException $exception) {
                self::assertSame(400, $exception->getStatusCode());
            }
        });

        $this->withReader("hello-world", static function (ConnectionReader $reader): void {
            $target = \fopen('php://memory', 'r+b');

            if ($target === false) {
                self::fail('Unable to open memory stream');
            }

            try {
                $reader->readInto(5, $target);
                \rewind($target);
                self::assertSame('hello', \stream_get_contents($target));
                self::assertSame('-world', $reader->readUpTo(10));
            } finally {
                \fclose($target);
            }
        });

        $this->withReader("PRI * HTTP/2.0\r\n\r\n", static function (ConnectionReader $reader): void {
            self::assertTrue($reader->peekPrefix('PRI * HTTP/2.0'));
            self::assertSame("PRI * HTTP/2.0\r\n\r\n", $reader->takeBuffered());
            self::assertSame(0, $reader->bufferedLength());
        });

        $this->withReader("GET / HTTP/1.1\r\n", static function (ConnectionReader $reader): void {
            self::assertFalse($reader->peekPrefix('PRI * HTTP/2.0'));
            self::assertSame('GET / HTTP/1.1', $reader->readLine(64, 400));
        });
    }

    #[Test]
    public function headerBlockEmptyAndOversizedCases(): void
    {
        $this->withReader("\r\nGET", static function (ConnectionReader $reader): void {
            self::assertSame('', $reader->readHeaderBlock(64, 431));
            self::assertSame('GET', $reader->readLine(16, 414));
        });

        $this->withReader("X: 1234567890\r\n\r\n", static function (ConnectionReader $reader): void {
            try {
                $reader->readHeaderBlock(8, 431);
                self::fail('Expected HttpException');
            } catch (HttpException $exception) {
                self::assertSame(431, $exception->getStatusCode());
            }
        });
    }

    #[Test]
    public function emptyStreamImplementsResponsivePsrStreamSurface(): void
    {
        $stream = new EmptyStream();

        self::assertSame('', (string) $stream);
        self::assertSame(0, $stream->getSize());
        self::assertSame(0, $stream->tell());
        self::assertTrue($stream->eof());
        self::assertTrue($stream->isSeekable());
        self::assertTrue($stream->isReadable());
        self::assertTrue($stream->isWritable());
        self::assertSame('', $stream->read(10));
        self::assertSame('', $stream->getContents());
        self::assertSame(3, $stream->write('abc'));
        self::assertSame(3, $stream->tell());
        $stream->rewind();
        self::assertSame(0, $stream->tell());
        $stream->seek(5);
        self::assertSame(5, $stream->tell());
        $stream->seek(-5, \SEEK_CUR);
        self::assertSame(0, $stream->tell());
        self::assertNull($stream->detach());
        self::assertSame('php://temp', $stream->getMetadata('uri'));
        self::assertIsArray($stream->getMetadata());

        try {
            $stream->seek(-1);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException) {
        }

        try {
            $stream->seek(0, 99);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException) {
        }

        $stream->close();
        self::assertSame(0, $stream->tell());
    }
}
