<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\TlsReader;

final class TlsReaderTest extends TestCase
{
    #[Test]
    public function readsIntegersVectorsAndTracksOffset(): void
    {
        $data = "\x05"
            . "\x01\x02\x03\x04\x05"
            . "\x01\x23"
            . "\x00\x00\x00\x2a"
            . "\x01a"
            . "\x00\x02bc"
            . "\x00\x00\x03def"
            . "\x01\x02\x03"
            . "\x04\x05\x06\x07";
        $reader = new TlsReader($data);

        self::assertSame(31, $reader->remaining());
        self::assertSame(0, $reader->offset());
        self::assertSame(5, $reader->readUint8());
        self::assertSame("\x01\x02\x03\x04\x05", $reader->read(5));
        self::assertSame(0x0123, $reader->readUint16());
        self::assertSame(42, $reader->readUint32());
        self::assertSame('a', $reader->readVector8());
        self::assertSame('bc', $reader->readVector16());
        self::assertSame('def', $reader->readVector24());
        self::assertSame(0x010203, $reader->readUint24());
        self::assertSame(0x04050607, $reader->readUint32());
        self::assertSame(0, $reader->remaining());
        self::assertSame(31, $reader->offset());

        $reader->assertEnd();
    }

    #[Test]
    public function rejectsOutOfRangeReadLengths(): void
    {
        $reader = new TlsReader('abc');

        $this->assertTruncated(fn () => $reader->read(-1));
        $this->assertTruncated(fn () => $reader->read(4));
        self::assertSame(0, $reader->offset());
    }

    #[Test]
    public function rejectsTruncatedIntegerFields(): void
    {
        $this->assertTruncated(fn () => (new TlsReader(''))->readUint8());
        $this->assertTruncated(fn () => (new TlsReader("\x01"))->readUint16());
        $this->assertTruncated(fn () => (new TlsReader("\x01\x02"))->readUint24());
        $this->assertTruncated(fn () => (new TlsReader("\x01\x02\x03"))->readUint32());
    }

    #[Test]
    public function rejectsTruncatedVectors(): void
    {
        $this->assertTruncated(fn () => (new TlsReader("\x02a"))->readVector8());
        $this->assertTruncated(fn () => (new TlsReader("\x00\x02a"))->readVector16());
        $this->assertTruncated(fn () => (new TlsReader("\x00\x00\x02a"))->readVector24());
    }

    #[Test]
    public function rejectsTrailingBytes(): void
    {
        $reader = new TlsReader("\x01\x02");

        try {
            $reader->assertEnd();
            self::fail('Ожидалось исключение о хвостовых байтах TLS-структуры');
        } catch (QuicException $exception) {
            self::assertSame('Trailing TLS structure bytes', $exception->getMessage());
        }
    }

    private function assertTruncated(\Closure $operation): void
    {
        try {
            $operation();
            self::fail('Ожидалось исключение о truncated TLS-структуре');
        } catch (QuicException $exception) {
            self::assertSame('Truncated TLS structure', $exception->getMessage());
        }
    }
}
