<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\TwoFactor\Base32;

final class Base32Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function rfc4648Vectors(): array
    {
        return [
            'empty' => ['', ''],
            'f' => ['f', 'MY'],
            'fo' => ['fo', 'MZXQ'],
            'foo' => ['foo', 'MZXW6'],
            'foob' => ['foob', 'MZXW6YQ'],
            'fooba' => ['fooba', 'MZXW6YTB'],
            'foobar' => ['foobar', 'MZXW6YTBOI'],
        ];
    }

    #[Test]
    #[DataProvider('rfc4648Vectors')]
    public function encodesRfc4648Vectors(string $plain, string $encoded): void
    {
        self::assertSame($encoded, Base32::encode($plain));
    }

    #[Test]
    #[DataProvider('rfc4648Vectors')]
    public function decodesRfc4648Vectors(string $plain, string $encoded): void
    {
        self::assertSame($plain, Base32::decode($encoded));
    }

    #[Test]
    public function decodesPaddedLowercaseAndWhitespace(): void
    {
        self::assertSame('foobar', Base32::decode('mzxw6ytboi======'));
        self::assertSame('foo', Base32::decode("  mz\nxw\t6=== "));
        self::assertSame('foob', Base32::decode('MZXW 6YQ=='));
    }

    #[Test]
    public function encodesAndDecodesRfc6238Secret(): void
    {
        $secret = '12345678901234567890';
        $encoded = Base32::encode($secret);

        self::assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $encoded);
        self::assertSame($secret, Base32::decode($encoded));
        self::assertSame($secret, Base32::decode(strtolower($encoded)));
    }

    #[Test]
    public function roundTripsBinaryData(): void
    {
        $binary = "\x00\x01\x02\xFE\xFFrandom-bytes\x7F";

        self::assertSame($binary, Base32::decode(Base32::encode($binary)));
    }

    #[Test]
    public function rejectsInvalidCharacters(): void
    {
        foreach (['MZ1W6', 'MZ0W6', 'MZ8W6', 'MZ9W6', 'MZ-W6', 'MZ!W6'] as $value) {
            try {
                Base32::decode($value);
                self::fail('Expected InvalidArgumentException for ' . $value);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rejectsPaddingInTheMiddle(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Base32::decode('MZ=W6');
    }

    #[Test]
    public function rejectsInvalidLength(): void
    {
        foreach (['A', 'ABC', 'ABCDEF'] as $value) {
            try {
                Base32::decode($value);
                self::fail('Expected InvalidArgumentException for ' . $value);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rejectsNonZeroPaddingBits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Base32::decode('MB');
    }

    #[Test]
    public function roundTripsAllRemainderLengths(): void
    {
        for ($length = 0; $length <= 21; $length++) {
            $bytes = '';

            for ($i = 0; $i < $length; $i++) {
                $bytes .= chr(($i * 37 + 11) & 0xFF);
            }

            self::assertSame($bytes, Base32::decode(Base32::encode($bytes)));
        }
    }

    #[Test]
    public function decodesFastPathWithWhitespaceInsidePadding(): void
    {
        self::assertSame('f', Base32::decode("MY \t=\n="));
        self::assertSame('foobar', Base32::decode("mzxw6y tb oi=\n="));
    }

    #[Test]
    public function rejectsNonZeroPaddingBitsForEveryRemainder(): void
    {
        foreach (['MZXW', 'MZXW6YB', 'MZXW7'] as $value) {
            try {
                Base32::decode($value);
                self::fail('Expected InvalidArgumentException for ' . $value);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rejectsPaddingMixedWithInvalidCharacters(): void
    {
        foreach (['MY=A', '=MY', 'MY=!'] as $value) {
            try {
                Base32::decode($value);
                self::fail('Expected InvalidArgumentException for ' . $value);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
