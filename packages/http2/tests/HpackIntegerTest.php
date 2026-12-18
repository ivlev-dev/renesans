<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Hpack\HpackInteger;

final class HpackIntegerTest extends TestCase
{
    /**
     * @return iterable<string, array{0: int, 1: int, 2: string, 3: int}>
     */
    public static function encodeCases(): iterable
    {
        yield 'prefix5 zero' => [0, 5, '00', 0];
        yield 'prefix5 one' => [1, 5, '01', 0];
        yield 'prefix5 max-1' => [30, 5, '1e', 0];
        yield 'prefix5 max' => [31, 5, '1f00', 0];
        yield 'prefix5 1337' => [1337, 5, '1f9a0a', 0];
        yield 'prefix5 with high bits' => [10, 5, '8a', 0x80];
        yield 'prefix5 with high bits multiline' => [1337, 5, 'bf9a0a', 0xA0];
        yield 'prefix6 zero' => [0, 6, '00', 0];
        yield 'prefix6 max-1' => [62, 6, '3e', 0];
        yield 'prefix6 max' => [63, 6, '3f00', 0];
        yield 'prefix6 1337' => [1337, 6, '3ffa09', 0];
        yield 'prefix7 zero' => [0, 7, '00', 0];
        yield 'prefix7 127' => [127, 7, '7f00', 0];
        yield 'prefix7 1337' => [1337, 7, '7fba09', 0];
        yield 'prefix7 1<<20' => [1 << 20, 7, '7f81ff3f', 0];
        yield 'prefix8 zero' => [0, 8, '00', 0];
        yield 'prefix8 max-1' => [254, 8, 'fe', 0];
        yield 'prefix8 max' => [255, 8, 'ff00', 0];
        yield 'prefix8 1337' => [1337, 8, 'ffba08', 0];
        yield 'prefix8 large' => [PHP_INT_MAX >> 8, 8, 'ff80feffffffffff3f', 0];
    }

    #[Test]
    #[DataProvider('encodeCases')]
    public function encodesKnownValues(int $value, int $prefixBits, string $expectedHex, int $prefix): void
    {
        self::assertSame($expectedHex, bin2hex(HpackInteger::encode($value, $prefixBits, $prefix)));
    }

    #[Test]
    #[DataProvider('encodeCases')]
    public function decodesKnownValues(int $value, int $prefixBits, string $expectedHex, int $prefix): void
    {
        $data = hex2bin($expectedHex);
        self::assertIsString($data);
        $offset = 0;
        self::assertSame($value, HpackInteger::decode($data, $offset, $prefixBits));
        self::assertSame(strlen($data), $offset);
    }

    #[Test]
    public function encodesKnownHeaderPrefixes(): void
    {
        self::assertSame("\x82", HpackInteger::encode(2, 7, 0x80));
        self::assertSame("\xbe", HpackInteger::encode(62, 7, 0x80));
        self::assertSame("\x48", HpackInteger::encode(8, 6, 0x40));
        self::assertSame("\x20", HpackInteger::encode(0, 5, 0x20));
        self::assertSame("\x3f\xe1\x1f", HpackInteger::encode(4096, 5, 0x20));
    }

    #[Test]
    public function decodesFromOffsetAndAdvancesIt(): void
    {
        $data = "\xaa\x82\x1f\x01\xbb";
        $offset = 1;
        self::assertSame(2, HpackInteger::decode($data, $offset, 7));
        self::assertSame(2, $offset);
        self::assertSame(16, HpackInteger::decode($data, $offset, 4));
        self::assertSame(4, $offset);
        $offset = 0;
        self::assertSame(10, HpackInteger::decode($data, $offset, 4));
    }

    #[Test]
    public function roundTripsAcrossPrefixesAndValues(): void
    {
        $values = [0, 1, 2, 30, 31, 32, 63, 64, 127, 128, 1337, 255, 256, 16383, 16384, 65535, 1 << 24, 1 << 40];
        foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $prefixBits) {
            foreach ($values as $value) {
                $encoded = HpackInteger::encode($value, $prefixBits);
                $offset = 0;
                $decoded = HpackInteger::decode($encoded, $offset, $prefixBits);
                self::assertSame($value, $decoded, "prefix {$prefixBits}, value {$value}");
                self::assertSame(strlen($encoded), $offset);
            }
        }
    }

    #[Test]
    public function rejectsNegativeValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HpackInteger::encode(-1, 5);
    }

    #[Test]
    public function rejectsZeroPrefixBits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HpackInteger::encode(1, 0);
    }

    #[Test]
    public function rejectsNinePrefixBitsOnDecode(): void
    {
        $offset = 0;
        $this->expectException(InvalidArgumentException::class);
        HpackInteger::decode("\x00", $offset, 9);
    }

    #[Test]
    public function rejectsTruncatedData(): void
    {
        $offset = 0;
        $this->expectException(CompressionException::class);
        HpackInteger::decode("\x1f", $offset, 5);
    }

    #[Test]
    public function rejectsEmptyData(): void
    {
        $offset = 0;
        $this->expectException(CompressionException::class);
        HpackInteger::decode('', $offset, 5);
    }

    #[Test]
    public function rejectsIntegerOverflow(): void
    {
        $offset = 0;
        $this->expectException(CompressionException::class);
        HpackInteger::decode("\xff" . str_repeat("\xff", 12) . "\x00", $offset, 8);
    }
}
