<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Hpack\HpackHuffman;

final class HpackHuffmanTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function knownVectors(): iterable
    {
        yield 'www.example.com' => ['www.example.com', 'f1e3c2e5f23a6ba0ab90f4ff'];
        yield 'no-cache' => ['no-cache', 'a8eb10649cbf'];
        yield 'custom-key' => ['custom-key', '25a849e95ba97d7f'];
        yield 'custom-value' => ['custom-value', '25a849e95bb8e8b4bf'];
        yield '302' => ['302', '6402'];
        yield 'private' => ['private', 'aec3771a4b'];
        yield '307' => ['307', '640eff'];
        yield 'gzip' => ['gzip', '9bd9ab'];
        yield 'empty' => ['', ''];
    }

    #[Test]
    #[DataProvider('knownVectors')]
    public function encodesKnownStrings(string $raw, string $expectedHex): void
    {
        self::assertSame($expectedHex, bin2hex(HpackHuffman::encode($raw)));
    }

    #[Test]
    #[DataProvider('knownVectors')]
    public function decodesKnownStrings(string $raw, string $expectedHex): void
    {
        $encoded = hex2bin($expectedHex);
        self::assertIsString($encoded);
        self::assertSame($raw, HpackHuffman::decode($encoded));
    }

    #[Test]
    public function roundTripsAllByteValues(): void
    {
        $all = '';
        for ($i = 0; $i < 256; $i++) {
            $all .= chr($i);
        }
        self::assertSame($all, HpackHuffman::decode(HpackHuffman::encode($all)));
        for ($i = 0; $i < 256; $i++) {
            $char = chr($i);
            self::assertSame($char, HpackHuffman::decode(HpackHuffman::encode($char)));
        }
    }

    #[Test]
    public function roundTripsRandomAsciiAndUtf8Strings(): void
    {
        mt_srand(12345);
        $samples = [
            'GET', '/index.html?foo=bar&baz=1', 'Mozilla/5.0 (X11; Linux x86_64)',
            'Привет, мир!', 'こんにちは世界', 'emoji: 🚀🔥', "\x00\x01\x02\xff\xfe", str_repeat('abc', 1000),
        ];
        for ($i = 0; $i < 500; $i++) {
            $length = mt_rand(0, 200);
            $value = '';
            for ($j = 0; $j < $length; $j++) {
                $value .= chr(mt_rand(0, 255));
            }
            $samples[] = $value;
        }
        foreach ($samples as $sample) {
            $encoded = HpackHuffman::encode($sample);
            self::assertSame($sample, HpackHuffman::decode($encoded));
        }
    }

    #[Test]
    public function encodedOutputIsNeverLongerThanTenBitsPerBytePlusPadding(): void
    {
        $value = str_repeat('abcdefghij', 100);
        $encoded = HpackHuffman::encode($value);
        self::assertLessThanOrEqual((int) ceil(strlen($value) * 10 / 8), strlen($encoded));
    }

    #[Test]
    public function rejectsNonAllOnesPadding(): void
    {
        $encoded = HpackHuffman::encode('a');
        $last = strlen($encoded) - 1;
        $encoded[$last] = chr(ord($encoded[$last]) & 0xFE);
        $this->expectException(CompressionException::class);
        HpackHuffman::decode($encoded);
    }

    #[Test]
    public function rejectsPaddingLongerThanSevenBits(): void
    {
        $this->expectException(CompressionException::class);
        HpackHuffman::decode("\xff");
    }

    #[Test]
    public function rejectsEosSymbolInStream(): void
    {
        $this->expectException(CompressionException::class);
        HpackHuffman::decode(str_repeat("\xff", 4));
    }

    #[Test]
    public function rejectsEosSymbolAfterValidData(): void
    {
        $encoded = HpackHuffman::encode('www.example.com');
        $this->expectException(CompressionException::class);
        HpackHuffman::decode($encoded . str_repeat("\xff", 4));
    }

    #[Test]
    public function decodesEmptyInputAsEmptyString(): void
    {
        self::assertSame('', HpackHuffman::decode(''));
    }

    #[Test]
    public function decodesLongInputsAndInputsWithManyPaddingLengths(): void
    {
        $raw = str_repeat("The quick brown fox jumps over the lazy dog.\0\xff", 200);
        self::assertSame($raw, HpackHuffman::decode(HpackHuffman::encode($raw)));

        for ($i = 0; $i < 256; $i++) {
            $value = chr($i);
            self::assertSame($value, HpackHuffman::decode(HpackHuffman::encode($value)));
        }

        $mixed = '';
        for ($i = 0; $i < 256; $i++) {
            $mixed .= str_repeat(chr($i), 3);
        }
        self::assertSame($mixed, HpackHuffman::decode(HpackHuffman::encode($mixed)));
    }

    #[Test]
    public function rejectsRepeatedInvalidPaddingAndEosInputs(): void
    {
        foreach (["\xff", str_repeat("\xff", 3), "\x00", "\xfe"] as $invalid) {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                try {
                    HpackHuffman::decode($invalid);
                    self::fail('Expected CompressionException for invalid input');
                } catch (CompressionException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    #[Test]
    public function fuzzRoundTripsDeterministicRandomInputs(): void
    {
        mt_srand(7541);
        for ($sample = 0; $sample < 400; $sample++) {
            $length = mt_rand(0, 400);
            $value = '';
            for ($j = 0; $j < $length; $j++) {
                $value .= chr(mt_rand(0, 255));
            }
            $encoded = HpackHuffman::encode($value);
            self::assertSame($value, HpackHuffman::decode($encoded), 'sample ' . $sample);
        }
    }

    #[Test]
    public function keepsDecodedCacheBoundedByEntriesAndBytes(): void
    {
        for ($i = 0; $i < 1500; $i++) {
            $raw = sprintf('%08d', $i) . str_repeat(chr(65 + ($i % 26)), 300);
            self::assertSame($raw, HpackHuffman::decode(HpackHuffman::encode($raw)));
        }

        $stats = \Closure::bind(
            static fn (): array => [count(self::$decodeCache), self::$decodeCacheBytes],
            null,
            HpackHuffman::class,
        );
        self::assertIsCallable($stats);
        $result = $stats();
        self::assertIsArray($result);
        self::assertLessThanOrEqual(1024, $result[0]);
        self::assertLessThanOrEqual(524288, $result[1]);
        self::assertGreaterThan(0, $result[0]);
    }
}
