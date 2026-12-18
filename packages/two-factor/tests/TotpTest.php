<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\TwoFactor\Tests\Support\TwoFactorTestSupport;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpAlgorithm;
use Renesans\TwoFactor\TotpGenerator;

final class TotpTest extends TestCase
{
    use TwoFactorTestSupport;

    /**
     * @return array<string, array{TotpAlgorithm, string, int, string}>
     */
    public static function rfc6238Vectors(): array
    {
        $sha1 = '12345678901234567890';
        $sha256 = '12345678901234567890123456789012';
        $sha512 = '1234567890123456789012345678901234567890123456789012345678901234';

        return [
            'sha1 59' => [TotpAlgorithm::Sha1, $sha1, 59, '94287082'],
            'sha256 59' => [TotpAlgorithm::Sha256, $sha256, 59, '46119246'],
            'sha512 59' => [TotpAlgorithm::Sha512, $sha512, 59, '90693936'],
            'sha1 1111111109' => [TotpAlgorithm::Sha1, $sha1, 1111111109, '07081804'],
            'sha256 1111111109' => [TotpAlgorithm::Sha256, $sha256, 1111111109, '68084774'],
            'sha512 1111111109' => [TotpAlgorithm::Sha512, $sha512, 1111111109, '25091201'],
            'sha1 1111111111' => [TotpAlgorithm::Sha1, $sha1, 1111111111, '14050471'],
            'sha256 1111111111' => [TotpAlgorithm::Sha256, $sha256, 1111111111, '67062674'],
            'sha512 1111111111' => [TotpAlgorithm::Sha512, $sha512, 1111111111, '99943326'],
            'sha1 1234567890' => [TotpAlgorithm::Sha1, $sha1, 1234567890, '89005924'],
            'sha256 1234567890' => [TotpAlgorithm::Sha256, $sha256, 1234567890, '91819424'],
            'sha512 1234567890' => [TotpAlgorithm::Sha512, $sha512, 1234567890, '93441116'],
            'sha1 2000000000' => [TotpAlgorithm::Sha1, $sha1, 2000000000, '69279037'],
            'sha256 2000000000' => [TotpAlgorithm::Sha256, $sha256, 2000000000, '90698825'],
            'sha512 2000000000' => [TotpAlgorithm::Sha512, $sha512, 2000000000, '38618901'],
            'sha1 20000000000' => [TotpAlgorithm::Sha1, $sha1, 20000000000, '65353130'],
            'sha256 20000000000' => [TotpAlgorithm::Sha256, $sha256, 20000000000, '77737706'],
            'sha512 20000000000' => [TotpAlgorithm::Sha512, $sha512, 20000000000, '47863826'],
        ];
    }

    #[Test]
    #[DataProvider('rfc6238Vectors')]
    public function matchesRfc6238Vectors(TotpAlgorithm $algorithm, string $secret, int $timestamp, string $expected): void
    {
        $totp = new Totp($algorithm, 8);

        self::assertSame($expected, $totp->codeAt($secret, $timestamp));
        self::assertTrue($totp->verify($secret, $expected, $timestamp, 1, $matchedStep));
        self::assertSame(intdiv($timestamp, 30), $matchedStep);
    }

    #[Test]
    public function defaultsAndAccessors(): void
    {
        $totp = new Totp();

        self::assertSame(TotpAlgorithm::Sha1, $totp->algorithm());
        self::assertSame(6, $totp->digits());
        self::assertSame(30, $totp->period());
        self::assertSame(TotpAlgorithm::Sha1->hmacAlgorithm(), 'sha1');
        self::assertSame(TotpAlgorithm::Sha256->hmacAlgorithm(), 'sha256');
        self::assertSame(TotpAlgorithm::Sha512->hmacAlgorithm(), 'sha512');
        self::assertSame('SHA256', TotpAlgorithm::Sha256->uriName());
    }

    #[Test]
    public function generatesSecretOfRequestedLength(): void
    {
        $totp = new Totp();

        $default = $totp->generateSecret();
        $long = $totp->generateSecret(32);

        self::assertSame(20, strlen($default));
        self::assertSame(32, strlen($long));
        self::assertNotSame($default, $totp->generateSecret());
        self::assertNotSame($long, $totp->generateSecret(32));
    }

    #[Test]
    public function rejectsInvalidSecretSize(): void
    {
        $totp = new Totp();

        foreach ([0, 15, 1025] as $bytes) {
            try {
                $totp->generateSecret($bytes);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function computesTimeStep(): void
    {
        $totp = new Totp();

        self::assertSame(0, $totp->timeStep(0));
        self::assertSame(0, $totp->timeStep(29));
        self::assertSame(1, $totp->timeStep(30));
        self::assertSame(1, $totp->timeStep(59));
        self::assertSame(2, $totp->timeStep(60));
        self::assertSame(1, (new Totp(period: 60))->timeStep(119));
    }

    #[Test]
    public function supportsSevenDigits(): void
    {
        $totp = new Totp(TotpAlgorithm::Sha1, 7);
        $code = $totp->codeAt('12345678901234567890', 59);

        self::assertSame(7, strlen($code));
        self::assertTrue($totp->verify('12345678901234567890', $code, 59));
    }

    #[Test]
    public function verifySupportsWindowAndWhitespace(): void
    {
        $secret = '12345678901234567890';
        $totp = new Totp(TotpAlgorithm::Sha1, 8, 30);
        $timestamp = 1111111109;
        $code = $totp->codeAt($secret, $timestamp);
        $step = $totp->timeStep($timestamp);

        self::assertTrue($totp->verify($secret, ' ' . substr($code, 0, 4) . ' ' . substr($code, 4), $timestamp + 30, 1, $matched));
        self::assertSame($step, $matched);
        self::assertFalse($totp->verify($secret, $code, $timestamp + 30, 0));
        self::assertFalse($totp->verify($secret, $code, $timestamp + 60, 1));
        self::assertTrue($totp->verify($secret, $code, $timestamp - 30, 1, $earlier));
        self::assertSame($step, $earlier);
        self::assertFalse($totp->verify($secret, $code, $timestamp - 30, 0));
    }

    #[Test]
    public function verifyRejectsInvalidCodes(): void
    {
        $secret = '12345678901234567890';
        $totp = new Totp();

        foreach (['', '12345', '1234567', 'abcdef', '12345a', '12 34', '12-3456', '   '] as $code) {
            self::assertFalse($totp->verify($secret, $code, 59));
        }
    }

    #[Test]
    public function verifyNormalizesMixedWhitespace(): void
    {
        $secret = '12345678901234567890';
        $totp = new Totp(TotpAlgorithm::Sha1, 6, 30);

        self::assertTrue($totp->verify($secret, " 287\t08\n2 ", 59));
        self::assertFalse($totp->verify($secret, "287\r08\v3", 59));
    }

    #[Test]
    public function verifyRejectsEmptySecretAfterValidCodeNormalization(): void
    {
        $totp = new Totp();

        $this->expectException(InvalidArgumentException::class);
        $totp->verify('', '287082', 59);
    }

    #[Test]
    public function codeAtAndVerifyUseClock(): void
    {
        $now = 59;
        $clock = $this->clock($now);
        $totp = new Totp(TotpAlgorithm::Sha1, 8, clock: $clock);
        $secret = '12345678901234567890';

        self::assertSame('94287082', $totp->codeAt($secret));
        self::assertTrue($totp->verify($secret, '94287082'));
        $now = 1111111109;
        self::assertSame('07081804', $totp->codeAt($secret));
    }

    #[Test]
    public function codeHandlesLeadingZeros(): void
    {
        $totp = new Totp(TotpAlgorithm::Sha1, 8);
        $code = $totp->codeAt('12345678901234567890', 1111111109);

        self::assertSame('07081804', $code);
        self::assertStringStartsWith('0', $code);
        self::assertTrue($totp->verify('12345678901234567890', $code, 1111111109));
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        foreach ([[5, 30], [9, 30], [6, 0], [6, -30]] as [$digits, $period]) {
            try {
                new Totp(TotpAlgorithm::Sha1, $digits, $period);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rejectsInvalidInputs(): void
    {
        $totp = new Totp();
        $secret = '12345678901234567890';

        try {
            $totp->code('', 1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $totp->code($secret, -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $totp->timeStep(-1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $totp->verify($secret, '123456', 59, -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $totp->codeAt($secret, -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function generatorAliasWorks(): void
    {
        $generator = new TotpGenerator();

        self::assertInstanceOf(Totp::class, $generator);
        self::assertSame('287082', $generator->codeAt('12345678901234567890', 59));
    }
}
