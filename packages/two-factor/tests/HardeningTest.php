<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\TwoFactor\InMemoryRecoveryCodeStore;
use Renesans\TwoFactor\InMemoryTimeStepStore;
use Renesans\TwoFactor\InMemoryTwoFactorStore;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RecoveryCodeOptions;
use Renesans\TwoFactor\TooManyAttemptsException;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpManager;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;

final class HardeningTest extends TestCase
{
    private function hasher(): PasswordHasher
    {
        return new PasswordHasher(new PasswordHasherOptions(
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            bcryptCost: 4,
        ));
    }

    #[Test]
    public function recoveryCodesUseFastHashesAndStillVerifyLegacyArgon2(): void
    {
        $hasher = $this->hasher();
        $manager = new RecoveryCodeManager($hasher, new RecoveryCodeOptions(count: 3, length: 10, segments: 2));
        $result = $manager->generate();
        self::assertStringStartsWith('r1$', $result->hashedCodes[0]);
        self::assertSame(2, $manager->verify($result->plainCodes[2], $result->hashedCodes));
        self::assertNull($manager->verify('WRONG-CODE', $result->hashedCodes));

        $legacy = $hasher->hash('LEGACY1234');
        self::assertStringStartsWith('$argon2id$', $legacy);
        self::assertSame(0, $manager->verify('legacy-1234', [$legacy]));
        self::assertNull($manager->verify('LEGACY0000', [$legacy]));
    }

    #[Test]
    public function recoveryCodePepperIsUsedConsistentlyAcrossManagers(): void
    {
        $hasher = $this->hasher();
        $options = new RecoveryCodeOptions(count: 1, length: 8, segments: 1, pepper: 'app-pepper');
        $generator = new RecoveryCodeManager($hasher, $options);
        $verifier = new RecoveryCodeManager($hasher, $options);
        $result = $generator->generate();
        self::assertSame(0, $verifier->verify($result->plainCodes[0], $result->hashedCodes));

        $wrongPepper = new RecoveryCodeManager($hasher, new RecoveryCodeOptions(count: 1, length: 8, segments: 1, pepper: 'other'));
        self::assertNull($wrongPepper->verify($result->plainCodes[0], $result->hashedCodes));
    }

    #[Test]
    public function managerThrottlesRepeatedVerificationFailuresPerUser(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $options = new TwoFactorOptions(
            clock: $clock,
            maxVerificationAttempts: 2,
            verificationDecaySeconds: 60,
            maxEnrollmentAttempts: 2,
            enrollmentDecaySeconds: 60,
        );
        $hasher = $this->hasher();
        $store = new InMemoryTwoFactorStore();
        $recoveryCodes = new RecoveryCodeManager($hasher, $options->recoveryOptions());
        $recoveryStore = new InMemoryRecoveryCodeStore($recoveryCodes);
        $totp = new Totp(clock: $clock);
        $totpManager = new TotpManager($totp, new InMemoryTimeStepStore($clock), $clock, $options->window);
        $manager = new TwoFactorManager($options, $store, $recoveryStore, $totpManager, $recoveryCodes);
        $enrollment = $manager->beginEnrollment('user-1', 'alice@example.com');
        self::assertTrue($manager->confirmEnrollment('user-1', $totpManager->code($enrollment->secret, $now)));

        $wrong = $totp->codeAt($enrollment->secret, $now + 90);
        self::assertFalse($manager->verify('user-1', $wrong));
        self::assertFalse($manager->verify('user-1', $wrong));

        try {
            $manager->verify('user-1', $wrong);
            self::fail('Expected throttling exception');
        } catch (TooManyAttemptsException) {
            $this->addToAssertionCount(1);
        }

        $now += 61;
        self::assertTrue($manager->verify('user-1', $totpManager->code($enrollment->secret, $now)));
    }

    #[Test]
    public function managerThrottlesEnrollmentConfirmationAttempts(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $options = new TwoFactorOptions(
            clock: $clock,
            maxEnrollmentAttempts: 1,
            enrollmentDecaySeconds: 60,
        );
        $hasher = $this->hasher();
        $store = new InMemoryTwoFactorStore();
        $recoveryCodes = new RecoveryCodeManager($hasher, $options->recoveryOptions());
        $manager = new TwoFactorManager(
            $options,
            $store,
            new InMemoryRecoveryCodeStore($recoveryCodes),
            new TotpManager(new Totp(clock: $clock), new InMemoryTimeStepStore($clock), $clock),
            $recoveryCodes,
        );
        $enrollment = $manager->beginEnrollment('user-1', 'alice@example.com');
        self::assertFalse($manager->confirmEnrollment('user-1', '000000'));

        $this->expectException(TooManyAttemptsException::class);
        $manager->confirmEnrollment('user-1', '000001');
    }
}
