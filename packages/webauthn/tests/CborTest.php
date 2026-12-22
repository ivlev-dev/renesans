<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebAuthn\CborByteString;
use Renesans\WebAuthn\CborDecoder;
use Renesans\WebAuthn\CborEncoder;
use Renesans\WebAuthn\CborException;
use Renesans\WebAuthn\CborMap;
use Renesans\WebAuthn\CborTaggedValue;
use Renesans\WebAuthn\InvalidCborException;
use stdClass;

final class CborTest extends TestCase
{
    private CborEncoder $encoder;

    private CborDecoder $decoder;

    protected function setUp(): void
    {
        $this->encoder = new CborEncoder();
        $this->decoder = new CborDecoder();
    }

    #[Test]
    public function integersRoundTripWithMinimalEncoding(): void
    {
        $cases = [
            0 => '00',
            23 => '17',
            24 => '1818',
            255 => '18ff',
            256 => '190100',
            65535 => '19ffff',
            65536 => '1a00010000',
            4294967295 => '1affffffff',
            4294967296 => '1b0000000100000000',
            PHP_INT_MAX => '1b7fffffffffffffff',
            -1 => '20',
            -24 => '37',
            -25 => '3818',
            -256 => '38ff',
            -257 => '390100',
            -1000 => '3903e7',
            -4294967296 => '3affffffff',
            -4294967297 => '3b0000000100000000',
            PHP_INT_MIN => '3b7fffffffffffffff',
        ];

        foreach ($cases as $value => $hex) {
            $encoded = $this->encoder->encode($value);
            self::assertSame($hex, bin2hex($encoded));
            self::assertSame($value, $this->decoder->decode($encoded));
        }
    }

    #[Test]
    public function decodesIntegersFromExtendedWidths(): void
    {
        self::assertSame(1, $this->decoder->decode("\x18\x01"));
        self::assertSame(1, $this->decoder->decode("\x19\x00\x01"));
        self::assertSame(1, $this->decoder->decode("\x1a\x00\x00\x00\x01"));
        self::assertSame(1, $this->decoder->decode("\x1b\x00\x00\x00\x00\x00\x00\x00\x01"));
        self::assertSame(-2, $this->decoder->decode("\x38\x01"));
    }

    #[Test]
    public function encodesAndDecodesTextByteStringsArraysAndMaps(): void
    {
        self::assertSame('6568656c6c6f', bin2hex($this->encoder->encode('hello')));
        self::assertSame('hello', $this->decoder->decode($this->encoder->encode('hello')));
        self::assertSame('привет', $this->decoder->decode($this->encoder->encode('привет')));

        $binary = new CborByteString("\x00\x01\xff");
        self::assertSame('430001ff', bin2hex($this->encoder->encode($binary)));
        self::assertSame("\x00\x01\xff", $this->decoder->decode("\x43\x00\x01\xff"));

        $list = [1, 'two', true, false, null, new CborByteString("\x00\xff"), [3, 4]];
        self::assertSame([1, 'two', true, false, null, "\x00\xff", [3, 4]], $this->decoder->decode($this->encoder->encode($list)));

        $map = [-1 => 1, 3 => 'x', 'name' => 'value', 'nested' => [1, 2]];
        self::assertSame($map, $this->decoder->decode($this->encoder->encode($map)));
        self::assertSame($map, $this->decoder->decode($this->encoder->encode(new CborMap($map))));
        self::assertSame([], $this->decoder->decode($this->encoder->encode(new CborMap([]))));
        self::assertSame('a0', bin2hex($this->encoder->encode(new CborMap([]))));
    }

    #[Test]
    public function tagsAreIgnoredOrPreservedOnRequest(): void
    {
        self::assertSame(1, $this->decoder->decode("\xd8\x64\x01"));

        $preserving = new CborDecoder(preserveTags: true);
        $value = $preserving->decode("\xd8\x64\x01");
        self::assertInstanceOf(CborTaggedValue::class, $value);
        self::assertSame(100, $value->tag);
        self::assertSame(1, $value->value);

        $nested = $preserving->decode("\xc1\xd8\x64\x01");
        self::assertInstanceOf(CborTaggedValue::class, $nested);
        self::assertSame(1, $nested->tag);
        self::assertInstanceOf(CborTaggedValue::class, $nested->value);
        self::assertSame(100, $nested->value->tag);

        self::assertSame('d86401', bin2hex($this->encoder->encode(new CborTaggedValue(100, 1))));
    }

    #[Test]
    public function simpleValuesAndFloatsAreSupported(): void
    {
        self::assertFalse($this->decoder->decode("\xf4"));
        self::assertTrue($this->decoder->decode("\xf5"));
        self::assertNull($this->decoder->decode("\xf6"));
        self::assertNull($this->decoder->decode("\xf7"));
        self::assertFalse($this->decoder->decode("\xf8\x14"));
        self::assertTrue($this->decoder->decode("\xf8\x15"));
        self::assertNull($this->decoder->decode("\xf8\x16"));
        self::assertSame('f4', bin2hex($this->encoder->encode(false)));
        self::assertSame('f5', bin2hex($this->encoder->encode(true)));
        self::assertSame('f6', bin2hex($this->encoder->encode(null)));

        self::assertSame(0.0, $this->decoder->decode("\xf9\x00\x00"));
        self::assertSame(1.0, $this->decoder->decode("\xf9\x3c\x00"));
        self::assertSame(1.5, $this->decoder->decode("\xf9\x3e\x00"));
        self::assertSame(-1.5, $this->decoder->decode("\xf9\xbe\x00"));
        self::assertSame(2.0 ** -24, $this->decoder->decode("\xf9\x00\x01"));
        self::assertSame(65504.0, $this->decoder->decode("\xf9\x7b\xff"));
        self::assertSame(1.5, $this->decoder->decode("\xfa\x3f\xc0\x00\x00"));
        self::assertSame(-2.25, $this->decoder->decode("\xfa\xc0\x10\x00\x00"));
        self::assertSame(1.5, $this->decoder->decode("\xfb\x3f\xf8\x00\x00\x00\x00\x00\x00"));
        self::assertSame('fb3ff8000000000000', bin2hex($this->encoder->encode(1.5)));
    }

    #[Test]
    public function indefiniteLengthContainersAndStringsAreDecoded(): void
    {
        self::assertSame([1, ['a' => 1]], $this->decoder->decode("\x9f\x01\xbf\x61a\x01\xff\xff"));
        self::assertSame(['a' => 1, 'b' => [2, 3]], $this->decoder->decode("\xbf\x61a\x01\x61b\x82\x02\x03\xff"));
        self::assertSame('hello', $this->decoder->decode("\x7f\x62he\x63llo\xff"));
        self::assertSame("\x01\x02\x03", $this->decoder->decode("\x5f\x41\x01\x42\x02\x03\xff"));
        self::assertSame('', $this->decoder->decode("\x7f\xff"));
        self::assertSame([], $this->decoder->decode("\x9f\xff"));
        self::assertSame([], $this->decoder->decode("\xbf\xff"));
    }

    #[Test]
    public function decodeAtReadsOneItemAndReportsTheOffset(): void
    {
        $data = "\x01\x82\x02\x03\xff";
        $decoded = $this->decoder->decodeAt($data, 1);

        self::assertSame([2, 3], $decoded['value']);
        self::assertSame(4, $decoded['offset']);
    }

    #[Test]
    public function depthAndSizeLimitsAreEnforced(): void
    {
        $decoder = new CborDecoder(maxDepth: 2);

        self::assertSame([[0]], $decoder->decode("\x81\x81\x00"));
        $this->expectException(InvalidCborException::class);
        $decoder->decode("\x81\x81\x81\x00");
    }

    #[Test]
    public function maxBytesLimitIsEnforced(): void
    {
        $decoder = new CborDecoder(maxBytes: 3);
        self::assertSame(256, $decoder->decode("\x19\x01\x00"));

        $this->expectException(InvalidCborException::class);
        $decoder->decode("\x19\x01\x00\x00");
    }

    #[Test]
    public function invalidConstructorLimitsAreRejected(): void
    {
        try {
            new CborDecoder(maxDepth: 0);
            self::fail('Expected CborException for zero maxDepth.');
        } catch (CborException $exception) {
            self::assertStringContainsString('maxDepth', $exception->getMessage());
        }

        $this->expectException(CborException::class);
        new CborDecoder(maxBytes: 0);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCborProvider(): array
    {
        return [
            'empty' => [''],
            'truncated uint8' => ["\x18"],
            'truncated uint16' => ["\x19\x01"],
            'reserved additional info' => ["\x1c"],
            'indefinite integer' => ["\x1f"],
            'unexpected break' => ["\xff"],
            'invalid utf8 text' => ["\x61\xff"],
            'truncated indefinite array' => ["\x9f\x01"],
            'truncated indefinite map' => ["\xbf\x61a\x01"],
            'truncated map value' => ["\xa1\x61a"],
            'trailing bytes' => ["\xa1\x01\x02\x03"],
            'duplicate map key' => ["\xa2\x61a\x01\x61a\x02"],
            'int and string key collision' => ["\xa2\x01\x01\x61\x31\x02"],
            'wrong chunk major type' => ["\x5f\x61a\xff"],
            'nested indefinite chunk' => ["\x7f\x7f\xff\xff"],
            'huge array length' => ["\x9a\x7f\xff\xff\xff"],
            'huge map length' => ["\xba\x7f\xff\xff\xff"],
            'huge byte string length' => ["\x5a\xff\xff\xff\xff"],
            'array map key' => ["\xa1\x80\x01"],
            'bool map key' => ["\xa1\xf5\x01"],
            'unsupported simple value' => ["\xf8\x10"],
            'reserved simple value' => ["\xf3"],
            'non-finite half float' => ["\xf9\x7c\x00"],
            'non-finite single float' => ["\xfa\x7f\x80\x00\x00"],
            'non-finite double float' => ["\xfb\x7f\xf0\x00\x00\x00\x00\x00\x00"],
            'uint64 overflow' => ["\x1b\x80\x00\x00\x00\x00\x00\x00\x00"],
            'negative overflow' => ["\x3b\x80\x00\x00\x00\x00\x00\x00\x00"],
            'truncated tag' => ["\xc0"],
            'indefinite tag' => ["\xdf\x01"],
            'truncated half float' => ["\xf9\x3c"],
            'truncated array item' => ["\x82\x01"],
            'truncated map item' => ["\xa1\x61a"],
            'truncated indefinite text' => ["\x7f\x62he"],
            'invalid text chunk type' => ["\x7f\x41a\xff"],
        ];
    }

    #[Test]
    #[DataProvider('invalidCborProvider')]
    public function malformedCborIsRejected(string $cbor): void
    {
        try {
            $this->decoder->decode($cbor);
            self::fail('Malformed CBOR was accepted.');
        } catch (InvalidCborException $exception) {
            self::assertInstanceOf(CborException::class, $exception);
            self::assertNotSame('', $exception->getMessage());
        }
    }

    #[Test]
    public function asciiControlAndNonAsciiTextStringsValidateUtf8(): void
    {
        $control = "\x00\x1f\x7f";
        self::assertSame($control, $this->decoder->decode($this->encoder->encode($control)));
        self::assertSame("\u{043f}\u{0440}\u{0438}\u{0432}\u{0435}\u{0442}", $this->decoder->decode($this->encoder->encode("\u{043f}\u{0440}\u{0438}\u{0432}\u{0435}\u{0442}")));

        foreach (["\x62\xc3\x28", "\x63\xe2\x28\xa1"] as $invalid) {
            try {
                $this->decoder->decode($invalid);
                self::fail('Invalid UTF-8 text was accepted.');
            } catch (InvalidCborException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            $this->encoder->encode("\xc3\x28");
            self::fail('Invalid non-ASCII UTF-8 text was encoded.');
        } catch (CborException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function encoderRejectsUnsupportedValues(): void
    {
        foreach ([INF, -INF, NAN] as $float) {
            try {
                $this->encoder->encode($float);
                self::fail('Non-finite float was encoded.');
            } catch (CborException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            $this->encoder->encode("\xff");
            self::fail('Invalid UTF-8 text was encoded.');
        } catch (CborException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->encoder->encode(new CborTaggedValue(-1, 0));
            self::fail('Negative tag was encoded.');
        } catch (CborException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(CborException::class);
        $this->encoder->encode(new stdClass());
    }
}
