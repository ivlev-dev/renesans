<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\TwoFactor\Hotp;
use Renesans\TwoFactor\TotpAlgorithm;

final class HotpTest extends TestCase
{
    private const string SECRET = '12345678901234567890';

    /**
     * @var list<string>
     */
    private const array RFC4226_CODES = [
        '755224',
        '287082',
        '359152',
        '969429',
        '338314',
        '254676',
        '287922',
        '162583',
        '399871',
        '520489',
    ];

    #[Test]
    public function matchesRfc4226Vectors(): void
    {
        $hotp = new Hotp();

        foreach (self::RFC4226_CODES as $counter => $expected) {
            self::assertSame($expected, $hotp->code(self::SECRET, $counter));
            self::assertTrue($hotp->verify(self::SECRET, $expected, $counter, 0, $matched));
            self::assertSame($counter, $matched);
        }
    }

    #[Test]
    public function supportsDigitsOverrideAndEightDigits(): void
    {
        $hotp = new Hotp();

        $six = $hotp->code(self::SECRET, 1);
        $eight = $hotp->code(self::SECRET, 1, 8);
        $seven = $hotp->code(self::SECRET, 1, 7);

        self::assertSame('287082', $six);
        self::assertSame(8, strlen($eight));
        self::assertStringEndsWith($six, $eight);
        self::assertSame(7, strlen($seven));
        self::assertSame($eight, (new Hotp(TotpAlgorithm::Sha1, 8))->code(self::SECRET, 1));
    }

    #[Test]
    public function verifySupportsWindowAndWhitespace(): void
    {
        $hotp = new Hotp();
        $code = self::RFC4226_CODES[5];

        self::assertTrue($hotp->verify(self::SECRET, ' ' . substr($code, 0, 3) . ' ' . substr($code, 3), 5));
        self::assertTrue($hotp->verify(self::SECRET, $code, 4, 1, $matched));
        self::assertSame(5, $matched);
        self::assertTrue($hotp->verify(self::SECRET, $code, 6, 1, $matched));
        self::assertSame(5, $matched);
        self::assertFalse($hotp->verify(self::SECRET, $code, 4, 0));
        self::assertFalse($hotp->verify(self::SECRET, $code, 6, 0));
        self::assertTrue($hotp->verify(self::SECRET, self::RFC4226_CODES[0], 0, 1));
    }

    #[Test]
    public function verifyRejectsInvalidCodes(): void
    {
        $hotp = new Hotp();

        foreach (['', '28708', '2870820', 'abcdef', '28708a', '287 08'] as $code) {
            self::assertFalse($hotp->verify(self::SECRET, $code, 1));
        }
    }

    #[Test]
    public function resyncFindsCounterWithinLookahead(): void
    {
        $hotp = new Hotp();
        $code = $hotp->code(self::SECRET, 4);

        self::assertSame(4, $hotp->resync(self::SECRET, $code, 0, 10, $matched));
        self::assertSame(4, $matched);
        self::assertSame(4, $hotp->resync(self::SECRET, $code, 4, 0));
        self::assertNull($hotp->resync(self::SECRET, $code, 0, 3));
        self::assertNull($hotp->resync(self::SECRET, '000000', 0, 10));
        self::assertNull($hotp->resync(self::SECRET, 'abcdef', 0, 10));
    }

    #[Test]
    public function rejectsInvalidConfigurationAndArguments(): void
    {
        foreach ([5, 9] as $digits) {
            try {
                new Hotp(TotpAlgorithm::Sha1, $digits);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $hotp = new Hotp();

        try {
            $hotp->code('', 0);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $hotp->code(self::SECRET, -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $hotp->code(self::SECRET, 0, 5);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $hotp->verify(self::SECRET, '755224', -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $hotp->verify(self::SECRET, '755224', 0, -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $hotp->resync(self::SECRET, '755224', -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $hotp->resync(self::SECRET, '755224', 0, -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function accessorsReturnConfiguration(): void
    {
        $hotp = new Hotp(TotpAlgorithm::Sha256, 8);

        self::assertSame(TotpAlgorithm::Sha256, $hotp->algorithm());
        self::assertSame(8, $hotp->digits());
    }
}
