<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Mysql\Internal\ColumnDefinition;
use Renesans\Database\Mysql\Internal\PacketCodec;
use Renesans\Database\Mysql\Internal\Protocol;
use Renesans\Database\Mysql\Internal\ProtocolException;
use Renesans\Database\Mysql\Internal\ResultDecoder;

final class ResultDecoderTest extends TestCase
{
    #[Test]
    public function decodesTextRowWithTypedColumns(): void
    {
        $columns = [
            new ColumnDefinition('id', Protocol::TYPE_LONG, 0, 63),
            new ColumnDefinition('name', Protocol::TYPE_VAR_STRING, 0, 45),
            new ColumnDefinition('price', Protocol::TYPE_NEWDECIMAL, 0, 45),
            new ColumnDefinition('ratio', Protocol::TYPE_DOUBLE, 0, 63),
            new ColumnDefinition('created', Protocol::TYPE_DATETIME, 0, 63),
            new ColumnDefinition('note', Protocol::TYPE_VAR_STRING, 0, 45),
        ];
        $payload = PacketCodec::encodeLenencString('42')
            . PacketCodec::encodeLenencString('apple')
            . PacketCodec::encodeLenencString('12.50')
            . PacketCodec::encodeLenencString('1.25')
            . PacketCodec::encodeLenencString('2026-12-16 10:20:30')
            . "\xFB";

        $row = ResultDecoder::decodeTextRow($payload, $columns);

        self::assertSame(42, $row['id']);
        self::assertSame('apple', $row['name']);
        self::assertSame('12.50', $row['price']);
        self::assertSame(1.25, $row['ratio']);
        self::assertSame('2026-12-16 10:20:30', $row['created']);
        self::assertNull($row['note']);
    }

    #[Test]
    public function decodesBinaryRowWithNullBitmapAndValues(): void
    {
        $columns = [
            new ColumnDefinition('id', Protocol::TYPE_LONG, 0, 63),
            new ColumnDefinition('name', Protocol::TYPE_VAR_STRING, 0, 45),
            new ColumnDefinition('price', Protocol::TYPE_NEWDECIMAL, 0, 45),
            new ColumnDefinition('ratio', Protocol::TYPE_DOUBLE, 0, 63),
            new ColumnDefinition('created', Protocol::TYPE_DATETIME, 0, 63),
            new ColumnDefinition('delta', Protocol::TYPE_TINY, 0, 63),
            new ColumnDefinition('note', Protocol::TYPE_VAR_STRING, 0, 45),
        ];
        $bitmap = "\x00\x01";
        $payload = "\x00" . $bitmap
            . pack('V', 42)
            . PacketCodec::encodeLenencString('apple')
            . PacketCodec::encodeLenencString('12.50')
            . pack('e', 1.25)
            . "\x07" . pack('v', 2026) . "\x0C" . "\x10" . "\x0A" . "\x14" . "\x1E"
            . chr(0xFB);

        $row = ResultDecoder::decodeBinaryRow($payload, $columns);

        self::assertSame(42, $row['id']);
        self::assertSame('apple', $row['name']);
        self::assertSame('12.50', $row['price']);
        self::assertSame(1.25, $row['ratio']);
        self::assertSame('2026-12-16 10:20:30', $row['created']);
        self::assertSame(-5, $row['delta']);
        self::assertNull($row['note']);
    }

    #[Test]
    public function decodesUnsignedAndSignedIntegerColumns(): void
    {
        $unsignedColumns = [
            new ColumnDefinition('tiny', Protocol::TYPE_TINY, Protocol::UNSIGNED_FLAG, 63),
            new ColumnDefinition('short', Protocol::TYPE_SHORT, Protocol::UNSIGNED_FLAG, 63),
            new ColumnDefinition('long', Protocol::TYPE_LONG, Protocol::UNSIGNED_FLAG, 63),
            new ColumnDefinition('big', Protocol::TYPE_LONGLONG, Protocol::UNSIGNED_FLAG, 63),
        ];
        $payload = "\x00\x00"
            . chr(200)
            . pack('v', 60000)
            . pack('V', 4000000000)
            . pack('P', 9000000000000);

        $row = ResultDecoder::decodeBinaryRow($payload, $unsignedColumns);

        self::assertSame(200, $row['tiny']);
        self::assertSame(60000, $row['short']);
        self::assertSame(4000000000, $row['long']);
        self::assertSame(9000000000000, $row['big']);
    }

    #[Test]
    public function decodesBinaryDateAndTimeValues(): void
    {
        $columns = [
            new ColumnDefinition('day', Protocol::TYPE_DATE, 0, 63),
            new ColumnDefinition('moment', Protocol::TYPE_DATETIME, 0, 63),
            new ColumnDefinition('elapsed', Protocol::TYPE_TIME, 0, 63),
            new ColumnDefinition('zero_day', Protocol::TYPE_DATE, 0, 63),
        ];
        $payload = "\x00\x00"
            . "\x04" . pack('v', 2026) . "\x0C" . "\x10"
            . "\x0B" . pack('v', 2026) . "\x0C" . "\x10" . "\x0A" . "\x14" . "\x1E" . pack('V', 123456)
            . "\x0C" . "\x01" . pack('V', 2) . "\x03" . "\x04" . "\x05" . pack('V', 500000)
            . "\x00";

        $row = ResultDecoder::decodeBinaryRow($payload, $columns);

        self::assertSame('2026-12-16', $row['day']);
        self::assertSame('2026-12-16 10:20:30.123456', $row['moment']);
        self::assertSame('-51:04:05.500000', $row['elapsed']);
        self::assertSame('0000-00-00', $row['zero_day']);
    }

    #[Test]
    public function rejectsTruncatedBinaryRow(): void
    {
        $columns = [new ColumnDefinition('id', Protocol::TYPE_LONG, 0, 63)];

        $this->expectException(ProtocolException::class);
        ResultDecoder::decodeBinaryRow("\x00\x00\x01", $columns);
    }

    #[Test]
    public function preservesDuplicateColumnNamesWithStableSuffixes(): void
    {
        $columns = [
            new ColumnDefinition('id', Protocol::TYPE_LONG, 0, 63),
            new ColumnDefinition('id', Protocol::TYPE_LONG, 0, 63),
            new ColumnDefinition('id', Protocol::TYPE_LONG, 0, 63),
        ];
        $payload = PacketCodec::encodeLenencString('1')
            . PacketCodec::encodeLenencString('2')
            . PacketCodec::encodeLenencString('3');

        $row = ResultDecoder::decodeTextRow($payload, $columns);

        self::assertSame(['id' => 1, 'id__2' => 2, 'id__3' => 3], $row);
    }

}
