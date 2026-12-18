<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Mysql\Internal\PacketCodec;
use Renesans\Database\Mysql\Internal\Protocol;
use Renesans\Database\Mysql\Internal\ValueEncoder;

final class ValueEncoderTest extends TestCase
{
    #[Test]
    public function encodesSupportedParameterTypes(): void
    {
        $encoded = ValueEncoder::encodeParams([42, 'hi', null, true, 1.5]);

        self::assertSame("\x04", $encoded['nullBitmap']);

        $expectedTypes = pack('v', Protocol::TYPE_LONGLONG)
            . pack('v', Protocol::TYPE_VAR_STRING)
            . pack('v', Protocol::TYPE_VAR_STRING)
            . pack('v', Protocol::TYPE_TINY)
            . pack('v', Protocol::TYPE_DOUBLE);
        self::assertSame($expectedTypes, $encoded['types']);

        $expectedValues = pack('P', 42)
            . PacketCodec::encodeLenencString('hi')
            . "\x01"
            . pack('e', 1.5);
        self::assertSame($expectedValues, $encoded['values']);
    }

    #[Test]
    public function encodesNullBitmapForManyParameters(): void
    {
        $params = array_fill(0, 10, null);
        $params[1] = 'one';
        $params[8] = 'eight';
        $encoded = ValueEncoder::encodeParams($params);

        self::assertSame(2, strlen($encoded['nullBitmap']));
        self::assertSame(0b11111101, ord($encoded['nullBitmap'][0]));
        self::assertSame(0b00000010, ord($encoded['nullBitmap'][1]));
        self::assertSame(
            PacketCodec::encodeLenencString('one') . PacketCodec::encodeLenencString('eight'),
            $encoded['values'],
        );
    }

    #[Test]
    public function encodesEmptyParameterList(): void
    {
        $encoded = ValueEncoder::encodeParams([]);

        self::assertSame('', $encoded['nullBitmap']);
        self::assertSame('', $encoded['types']);
        self::assertSame('', $encoded['values']);
    }

    #[Test]
    public function rejectsUnsupportedParameterType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ValueEncoder::encodeParams([new \stdClass()]);
    }
}
