<?php

declare(strict_types=1);

namespace Renesans\Http\Message\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\Stream;
use RuntimeException;

final class StreamTest extends TestCase
{
    #[Test]
    public function implementsPsrInterface(): void
    {
        self::assertInstanceOf(StreamInterface::class, new Stream());
    }

    #[Test]
    public function stringStreamReadWriteSeekTellEof(): void
    {
        $stream = new Stream('hello');
        self::assertTrue($stream->isReadable());
        self::assertTrue($stream->isWritable());
        self::assertTrue($stream->isSeekable());
        self::assertSame(5, $stream->getSize());
        self::assertSame(0, $stream->tell());
        self::assertFalse($stream->eof());

        self::assertSame('he', $stream->read(2));
        self::assertSame(2, $stream->tell());
        self::assertSame('llo', $stream->getContents());
        self::assertTrue($stream->eof());
        self::assertSame(5, $stream->tell());

        $stream->rewind();
        self::assertSame(0, $stream->tell());
        self::assertSame('hello', $stream->getContents());
    }

    #[Test]
    public function writeUpdatesContentsAndSize(): void
    {
        $stream = new Stream();
        self::assertSame('', (string) $stream);
        self::assertSame(3, $stream->write('abc'));
        $stream->seek(1);
        self::assertSame(2, $stream->write('XY'));
        $stream->rewind();
        self::assertSame('aXY', $stream->getContents());
        self::assertSame(3, $stream->getSize());

        $stream->seek(0, SEEK_END);
        self::assertSame(2, $stream->write('!!'));
        self::assertSame(5, $stream->getSize());
        self::assertSame('aXY!!', (string) $stream);
    }

    #[Test]
    public function constructorRejectsInvalidSource(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->createStream(123);
    }

    #[Test]
    public function fromResource(): void
    {
        $resource = fopen('php://temp', 'r+b');
        self::assertNotFalse($resource);
        fwrite($resource, 'data');
        rewind($resource);

        $stream = new Stream($resource);
        self::assertSame('data', $stream->getContents());
        self::assertSame(4, $stream->getSize());
        self::assertSame($resource, $stream->detach());
        self::assertFalse($stream->isReadable());
        self::assertFalse($stream->isWritable());
        self::assertFalse($stream->isSeekable());
        self::assertNull($stream->getSize());
        self::assertTrue($stream->eof());
        fclose($resource);
    }

    #[Test]
    public function getMetadataReturnsArrayOrValue(): void
    {
        $stream = new Stream('abc');
        $meta = $stream->getMetadata();
        self::assertIsArray($meta);
        self::assertArrayHasKey('mode', $meta);
        self::assertSame('php://temp', $stream->getMetadata('uri'));
        self::assertNull($stream->getMetadata('does-not-exist'));
    }

    #[Test]
    public function closedStreamMetadataAndToString(): void
    {
        $stream = new Stream('abc');
        $stream->close();
        self::assertSame('', (string) $stream);
        self::assertSame([], $stream->getMetadata());
        self::assertNull($stream->getMetadata('uri'));
    }

    #[Test]
    public function readFromClosedStreamThrows(): void
    {
        $stream = new Stream('abc');
        $stream->close();
        $this->expectException(RuntimeException::class);
        $stream->read(1);
    }

    #[Test]
    public function tellOnClosedStreamThrows(): void
    {
        $stream = new Stream('abc');
        $stream->close();
        $this->expectException(RuntimeException::class);
        $stream->tell();
    }

    #[Test]
    public function writeToClosedStreamThrows(): void
    {
        $stream = new Stream('abc');
        $stream->close();
        $this->expectException(RuntimeException::class);
        $stream->write('x');
    }

    #[Test]
    public function seekOnClosedStreamThrows(): void
    {
        $stream = new Stream('abc');
        $stream->close();
        $this->expectException(RuntimeException::class);
        $stream->seek(0);
    }

    #[Test]
    public function readFromWriteOnlyStreamThrows(): void
    {
        $path = sys_get_temp_dir() . '/renesans_stream_' . bin2hex(random_bytes(8)) . '.txt';
        $resource = fopen($path, 'w');
        self::assertNotFalse($resource);
        try {
            $stream = new Stream($resource);
            self::assertFalse($stream->isReadable());
            self::assertTrue($stream->isWritable());
            self::assertSame('', (string) $stream);
            $this->expectException(RuntimeException::class);
            $stream->read(1);
        } finally {
            unset($stream);
            if (is_resource($resource)) {
                fclose($resource);
            }
            @unlink($path);
        }
    }

    #[Test]
    public function getContentsFromWriteOnlyStreamThrows(): void
    {
        $path = sys_get_temp_dir() . '/renesans_stream_' . bin2hex(random_bytes(8)) . '.txt';
        $resource = fopen($path, 'w');
        self::assertNotFalse($resource);
        try {
            $stream = new Stream($resource);
            $this->expectException(RuntimeException::class);
            $stream->getContents();
        } finally {
            unset($stream);
            if (is_resource($resource)) {
                fclose($resource);
            }
            @unlink($path);
        }
    }

    #[Test]
    public function writeToReadOnlyStreamThrows(): void
    {
        $resource = fopen('php://temp', 'r');
        self::assertNotFalse($resource);
        $stream = new Stream($resource);
        self::assertFalse($stream->isWritable());
        $this->expectException(RuntimeException::class);
        $stream->write('x');
    }

    #[Test]
    public function readNegativeLengthThrows(): void
    {
        $stream = new Stream('abc');
        $this->expectException(InvalidArgumentException::class);
        $stream->read(-1);
    }

    #[Test]
    public function readNegativeLengthOnDetachedStreamReportsDetached(): void
    {
        $stream = new Stream('abc');
        $stream->detach();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Stream is detached');
        $stream->read(-1);
    }

    #[Test]
    public function stringStreamGetContentsReturnsRemainderAfterPartialRead(): void
    {
        $stream = new Stream('abcdef');
        self::assertSame('ab', $stream->read(2));
        self::assertSame('cdef', $stream->getContents());
        self::assertTrue($stream->eof());
        self::assertSame(6, $stream->tell());
        self::assertSame('', $stream->getContents());
    }

    #[Test]
    public function readZeroLengthReturnsEmpty(): void
    {
        $stream = new Stream('abc');
        self::assertSame('', $stream->read(0));
    }

    #[Test]
    public function nonSeekableSocketBehavior(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$left, $right] = $pair;

        $stream = new Stream($left);
        self::assertFalse($stream->isSeekable());
        self::assertTrue($stream->isReadable());
        self::assertTrue($stream->isWritable());
        self::assertNull($stream->getSize());

        fwrite($right, 'ping');
        self::assertSame('ping', $stream->read(4));

        stream_set_blocking($left, false);
        self::assertSame('', $stream->read(10), 'Non-blocking empty read must not throw');

        try {
            $stream->seek(0);
            self::fail('Expected RuntimeException on non-seekable seek');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $stream->close();
        fclose($right);
    }

    #[Test]
    public function __toStringRewindsAndNeverThrows(): void
    {
        $stream = new Stream('content');
        $stream->read(3);
        $first = (string) $stream;
        $second = (string) $stream;
        self::assertSame($first, $second);
        self::assertSame('content', $second);
    }

    #[Test]
    public function __toStringOnClosedStreamReturnsEmptyWithoutThrowing(): void
    {
        $stream = new Stream('content');
        $stream->close();
        self::assertSame('', $stream->__toString());
    }

    #[Test]
    public function detachOnClosedStreamReturnsNull(): void
    {
        $stream = new Stream('content');
        $stream->close();
        self::assertNull($stream->detach());
    }

    #[Test]
    public function doubleCloseIsSafe(): void
    {
        $stream = new Stream('content');
        $stream->close();
        $stream->close();
        self::assertSame('', (string) $stream);
    }

    private function createStream(mixed $source): Stream
    {
        return new Stream($source);
    }
}
