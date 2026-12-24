<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\TwoFactor\RecoveryCodeOptions;
use Renesans\TwoFactor\Tests\Support\TwoFactorTestSupport;
use Renesans\TwoFactor\TotpAlgorithm;
use Renesans\TwoFactor\TwoFactorOptions;

final class TwoFactorOptionsTest extends TestCase
{
    use TwoFactorTestSupport;

    #[Test]
    public function defaultsAreValid(): void
    {
        $options = new TwoFactorOptions();

        self::assertSame('Renesans', $options->issuer);
        self::assertSame(6, $options->digits);
        self::assertSame(30, $options->period);
        self::assertSame(TotpAlgorithm::Sha1, $options->algorithm);
        self::assertSame(1, $options->window);
        self::assertSame(10, $options->recoveryCount);
        self::assertSame(10, $options->recoveryLength);
        self::assertSame(2, $options->recoverySegments);
        self::assertSame(300, $options->challengeTtl);
        self::assertSame(5, $options->maxAttempts);
        self::assertSame(20, $options->secretBytes);
        self::assertNull($options->clock);
        self::assertFalse($options->allowInMemoryReplayProtection);
        self::assertEquals(new RecoveryCodeOptions(10, 10, 2), $options->recoveryOptions());
        self::assertEqualsWithDelta(time(), $options->now(), 2);
    }

    #[Test]
    public function usesClockWhenProvided(): void
    {
        $now = 12345;
        $options = new TwoFactorOptions(clock: $this->clock($now));

        self::assertSame(12345, $options->now());
        $now = 54321;
        self::assertSame(54321, $options->now());
    }

    #[Test]
    public function rejectsInvalidValues(): void
    {
        $operations = [
            static fn () => new TwoFactorOptions(issuer: ''),
            static fn () => new TwoFactorOptions(issuer: '   '),
            static fn () => new TwoFactorOptions(digits: 5),
            static fn () => new TwoFactorOptions(digits: 9),
            static fn () => new TwoFactorOptions(period: 0),
            static fn () => new TwoFactorOptions(period: -1),
            static fn () => new TwoFactorOptions(window: -1),
            static fn () => new TwoFactorOptions(recoveryCount: 0),
            static fn () => new TwoFactorOptions(recoveryCount: 101),
            static fn () => new TwoFactorOptions(recoveryLength: 3),
            static fn () => new TwoFactorOptions(recoveryLength: 129),
            static fn () => new TwoFactorOptions(recoverySegments: 0),
            static fn () => new TwoFactorOptions(recoverySegments: 3),
            static fn () => new TwoFactorOptions(challengeTtl: 0),
            static fn () => new TwoFactorOptions(challengeTtl: -10),
            static fn () => new TwoFactorOptions(maxAttempts: 0),
            static fn () => new TwoFactorOptions(maxAttempts: -1),
            static fn () => new TwoFactorOptions(secretBytes: 15),
            static fn () => new TwoFactorOptions(secretBytes: 1025),
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function supportsCustomConfiguration(): void
    {
        $options = new TwoFactorOptions(
            issuer: 'Acme',
            digits: 8,
            period: 60,
            algorithm: TotpAlgorithm::Sha512,
            window: 2,
            recoveryCount: 5,
            recoveryLength: 12,
            recoverySegments: 3,
            challengeTtl: 600,
            maxAttempts: 3,
            secretBytes: 32,
            allowInMemoryReplayProtection: true,
        );

        self::assertSame('Acme', $options->issuer);
        self::assertSame(8, $options->digits);
        self::assertSame(60, $options->period);
        self::assertSame(TotpAlgorithm::Sha512, $options->algorithm);
        self::assertSame(2, $options->window);
        self::assertSame(5, $options->recoveryCount);
        self::assertSame(12, $options->recoveryLength);
        self::assertSame(3, $options->recoverySegments);
        self::assertSame(600, $options->challengeTtl);
        self::assertSame(3, $options->maxAttempts);
        self::assertSame(32, $options->secretBytes);
        self::assertTrue($options->allowInMemoryReplayProtection);
    }
}
