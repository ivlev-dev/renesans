<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Password\PasswordHasher;
use Renesans\TwoFactor\EnrollmentResult;
use Renesans\TwoFactor\InMemoryRecoveryCodeStore;
use Renesans\TwoFactor\InMemoryTimeStepStore;
use Renesans\TwoFactor\InMemoryTwoFactorStore;
use Renesans\TwoFactor\InsecureTimeStepStoreException;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\Tests\Support\TwoFactorTestSupport;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpAlgorithm;
use Renesans\TwoFactor\TotpManager;
use Renesans\TwoFactor\TwoFactorException;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;

final class TwoFactorManagerTest extends TestCase
{
    use TwoFactorTestSupport;

    private int $now = 1000;

    private Closure $clock;

    private PasswordHasher $hasher;

    private TwoFactorOptions $options;

    private InMemoryTwoFactorStore $store;

    private InMemoryRecoveryCodeStore $recoveryStore;

    private TotpManager $totp;

    private RecoveryCodeManager $recoveryCodeManager;

    private TwoFactorManager $manager;

    protected function setUp(): void
    {
        $this->now = 1000;
        $this->clock = $this->clock($this->now);
        $this->hasher = $this->fastHasher();
        $this->options = new TwoFactorOptions(clock: $this->clock);
        $this->store = new InMemoryTwoFactorStore();
        $this->recoveryCodeManager = new RecoveryCodeManager($this->hasher, $this->options->recoveryOptions());
        $this->recoveryStore = new InMemoryRecoveryCodeStore($this->recoveryCodeManager);
        $this->totp = new TotpManager(
            new Totp($this->options->algorithm, $this->options->digits, $this->options->period, $this->clock),
            new InMemoryTimeStepStore($this->clock),
            $this->clock,
            $this->options->window,
        );
        $this->manager = new TwoFactorManager(
            $this->options,
            $this->store,
            $this->recoveryStore,
            $this->totp,
            $this->recoveryCodeManager,
        );
    }

    private function enrollAndConfirm(string $userId = 'user-1'): EnrollmentResult
    {
        $result = $this->manager->beginEnrollment($userId, 'alice@example.com');
        self::assertTrue($this->manager->confirmEnrollment($userId, $this->totp->code($result->secret, $this->now)));

        return $result;
    }

    #[Test]
    public function exposesDependencies(): void
    {
        self::assertSame($this->options, $this->manager->options());
        self::assertSame($this->store, $this->manager->store());
        self::assertSame($this->recoveryStore, $this->manager->recoveryStore());
        self::assertSame($this->totp, $this->manager->totp());
        self::assertSame($this->recoveryCodeManager, $this->manager->recoveryCodes());
    }

    #[Test]
    public function beginEnrollmentStoresPendingStateOnly(): void
    {
        $result = $this->manager->beginEnrollment('user-1', 'alice@example.com');

        self::assertInstanceOf(EnrollmentResult::class, $result);
        self::assertSame($this->options->secretBytes, strlen($result->secret));
        self::assertSame($this->now, $this->options->now());
        self::assertStringStartsWith('otpauth://totp/Renesans%3Aalice%40example.com?', $result->uri);
        self::assertStringContainsString('secret=' . $result->secretBase32(), $result->uri);
        self::assertStringContainsString('issuer=Renesans', $result->uri);
        self::assertStringContainsString('algorithm=SHA1', $result->uri);
        self::assertStringContainsString('digits=6', $result->uri);
        self::assertStringContainsString('period=30', $result->uri);
        self::assertCount(10, $result->recoveryCodes);
        self::assertCount(10, $result->hashedRecoveryCodes);
        self::assertFalse($this->manager->status('user-1'));
        self::assertTrue($this->manager->hasPendingEnrollment('user-1'));
        self::assertSame($result->secret, $this->store->getPendingSecret('user-1'));
        self::assertNull($this->store->getSecret('user-1'));
        self::assertSame($result->hashedRecoveryCodes, $this->store->getPendingRecoveryCodes('user-1'));
        self::assertSame(0, $this->recoveryStore->count('user-1'));
    }

    #[Test]
    public function beginEnrollmentSupportsCustomIssuerAndValidatesInput(): void
    {
        $result = $this->manager->beginEnrollment('user-1', 'alice@example.com', 'Custom Issuer');

        self::assertStringStartsWith('otpauth://totp/Custom%20Issuer%3Aalice%40example.com?', $result->uri);
        self::assertStringContainsString('issuer=Custom%20Issuer', $result->uri);

        foreach (
            [
                fn () => $this->manager->beginEnrollment('', 'alice'),
                fn () => $this->manager->beginEnrollment("bad\0", 'alice'),
                fn () => $this->manager->beginEnrollment('user', ''),
                fn () => $this->manager->beginEnrollment('user', '   '),
                fn () => $this->manager->beginEnrollment('user', 'alice', ''),
                fn () => $this->manager->beginEnrollment('user', 'alice', '  '),
            ] as $operation
        ) {
            try {
                $operation();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function confirmEnrollmentRequiresValidCodeAndEnables(): void
    {
        $result = $this->manager->beginEnrollment('user-1', 'alice@example.com');
        $code = $this->totp->code($result->secret, $this->now);

        self::assertFalse($this->manager->confirmEnrollment('user-1', '000000'));
        self::assertFalse($this->manager->status('user-1'));
        self::assertTrue($this->manager->hasPendingEnrollment('user-1'));
        self::assertSame(0, $this->recoveryStore->count('user-1'));

        self::assertTrue($this->manager->confirmEnrollment('user-1', $code));
        self::assertTrue($this->manager->status('user-1'));
        self::assertFalse($this->manager->hasPendingEnrollment('user-1'));
        self::assertSame($result->secret, $this->store->getSecret('user-1'));
        self::assertNull($this->store->getPendingSecret('user-1'));
        self::assertSame([], $this->store->getPendingRecoveryCodes('user-1'));
        self::assertSame(10, $this->manager->remainingRecoveryCodes('user-1'));
        self::assertTrue($this->manager->verifyRecoveryCode('user-1', $result->recoveryCodes[0]));
        self::assertFalse($this->manager->confirmEnrollment('user-1', $code));
    }

    #[Test]
    public function confirmEnrollmentRejectsMissingPendingSecret(): void
    {
        self::assertFalse($this->manager->confirmEnrollment('user-1', '123456'));
        self::assertFalse($this->manager->status('user-1'));
    }

    #[Test]
    public function confirmEnrollmentRejectsOldWindowCodeAfterTimePasses(): void
    {
        $result = $this->manager->beginEnrollment('user-1', 'alice@example.com');
        $code = $this->totp->code($result->secret, $this->now);
        $this->now += 120;

        self::assertFalse($this->manager->confirmEnrollment('user-1', $code));
        self::assertFalse($this->manager->status('user-1'));
    }

    #[Test]
    public function cancelEnrollmentClearsPendingState(): void
    {
        $this->manager->beginEnrollment('user-1', 'alice@example.com');
        self::assertTrue($this->manager->hasPendingEnrollment('user-1'));

        $this->manager->cancelEnrollment('user-1');

        self::assertFalse($this->manager->hasPendingEnrollment('user-1'));
        self::assertFalse($this->manager->confirmEnrollment('user-1', '123456'));

        try {
            $this->manager->cancelEnrollment('');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function verifyChecksTotpWithReplayProtection(): void
    {
        $result = $this->enrollAndConfirm();
        $code = $this->totp->code($result->secret, $this->now);

        self::assertFalse($this->manager->verify('user-1', $code));

        $this->now += 30;
        $current = $this->totp->code($result->secret, $this->now);
        self::assertTrue($this->manager->verify('user-1', $current));
        self::assertFalse($this->manager->verify('user-1', $current));

        $this->now += 30;
        $next = $this->totp->code($result->secret, $this->now);
        self::assertTrue($this->manager->verify('user-1', $next));

        $this->now -= 30;
        $older = $this->totp->code($result->secret, $this->now);
        self::assertFalse($this->manager->verify('user-1', $older));

        $this->now += 60;
        $spaced = $this->totp->code($result->secret, $this->now);
        $spaced = substr($spaced, 0, 3) . ' ' . substr($spaced, 3);
        self::assertTrue($this->manager->verify('user-1', $spaced));
    }

    #[Test]
    public function verifyReturnsFalseForDisabledOrMissingSecret(): void
    {
        self::assertFalse($this->manager->verify('user-1', '123456'));
        self::assertFalse($this->manager->verifyTotp('user-1', '123456', $matched));
        self::assertNull($matched);
        self::assertFalse($this->manager->verifyRecoveryCode('user-1', 'AAAAA-AAAAA'));

        $this->store->storeSecret('user-1', '12345678901234567890');
        $this->store->enable('user-1');
        $this->store->delete('user-1');
        $this->store->storeSecret('user-2', '12345678901234567890');
        $this->store->enable('user-2');
        $this->store->storeSecret('user-2', '12345678901234567890');
        self::assertTrue($this->manager->status('user-2'));
    }

    #[Test]
    public function verifyTotpReportsMatchedStep(): void
    {
        $result = $this->enrollAndConfirm();
        $this->now += 30;
        $code = $this->totp->code($result->secret, $this->now);

        self::assertTrue($this->manager->verifyTotp('user-1', $code, $matched));
        self::assertSame(intdiv($this->now, 30), $matched);
        self::assertFalse($this->manager->verifyTotp('user-1', $code, $matched));
        self::assertNull($matched);
    }

    #[Test]
    public function verifyConsumesRecoveryCodesAndNormalizesInput(): void
    {
        $result = $this->enrollAndConfirm();
        $recovery = $result->recoveryCodes[0];
        $normalized = strtolower(str_replace('-', ' - ', $recovery));

        self::assertTrue($this->manager->verify('user-1', '  ' . $normalized . '  '));
        self::assertSame(9, $this->manager->remainingRecoveryCodes('user-1'));
        self::assertFalse($this->manager->verify('user-1', $recovery));
        self::assertSame(9, $this->manager->remainingRecoveryCodes('user-1'));
        self::assertTrue($this->manager->verify('user-1', $result->recoveryCodes[1]));
        self::assertSame(8, $this->manager->remainingRecoveryCodes('user-1'));
        self::assertFalse($this->manager->verify('user-1', 'ABC'));
        self::assertFalse($this->manager->verify('user-1', '123'));
    }

    #[Test]
    public function disableRequiresValidCodeAndClearsRecoveryCodes(): void
    {
        self::assertFalse($this->manager->disable('user-1', '123456'));

        $result = $this->enrollAndConfirm();
        self::assertFalse($this->manager->disable('user-1', '000000'));
        self::assertTrue($this->manager->status('user-1'));
        self::assertSame(10, $this->manager->remainingRecoveryCodes('user-1'));

        self::assertTrue($this->manager->disable('user-1', $result->recoveryCodes[0]));
        self::assertFalse($this->manager->status('user-1'));
        self::assertSame(0, $this->manager->remainingRecoveryCodes('user-1'));
        self::assertFalse($this->manager->verify('user-1', $result->recoveryCodes[1]));
        self::assertFalse($this->manager->disable('user-1', $result->recoveryCodes[1]));
    }

    #[Test]
    public function disableAcceptsNextTotpCode(): void
    {
        $result = $this->enrollAndConfirm();
        $this->now += 30;
        $code = $this->totp->code($result->secret, $this->now);

        self::assertTrue($this->manager->disable('user-1', $code));
        self::assertFalse($this->manager->status('user-1'));
    }

    #[Test]
    public function regenerateRecoveryCodesReplacesOldCodes(): void
    {
        $initialRegeneration = $this->manager->regenerateRecoveryCodes('user-1');
        self::assertNull($initialRegeneration);

        $result = $this->enrollAndConfirm();
        $oldCode = $result->recoveryCodes[0];
        $regenerated = $this->manager->regenerateRecoveryCodes('user-1');

        self::assertNotNull($regenerated);
        self::assertCount(10, $regenerated->plainCodes);
        self::assertSame(10, $this->manager->remainingRecoveryCodes('user-1'));
        self::assertFalse($this->manager->verifyRecoveryCode('user-1', $oldCode));
        self::assertTrue($this->manager->verifyRecoveryCode('user-1', $regenerated->plainCodes[0]));
        self::assertSame(9, $this->manager->remainingRecoveryCodes('user-1'));
    }

    #[Test]
    public function createFactoryWiresServices(): void
    {
        $timeSteps = new InMemoryTimeStepStore($this->clock);
        $manager = TwoFactorManager::create(
            $this->options,
            $this->store,
            $this->recoveryStore,
            $this->hasher,
            $timeSteps,
        );

        self::assertSame($timeSteps, $manager->totp()->timeStepStore());
        $result = $manager->beginEnrollment('user-1', 'alice@example.com');
        self::assertTrue($manager->confirmEnrollment('user-1', $manager->totp()->code($result->secret, $this->now)));
        self::assertTrue($manager->status('user-1'));
        self::assertSame($this->store, $manager->store());
        self::assertSame($this->recoveryStore, $manager->recoveryStore());
    }

    #[Test]
    public function createFactoryFailsClosedWithoutTimeStepStore(): void
    {
        try {
            TwoFactorManager::create($this->options, $this->store, $this->recoveryStore, $this->hasher);
            self::fail('Expected InsecureTimeStepStoreException');
        } catch (InsecureTimeStepStoreException $exception) {
            self::assertInstanceOf(TwoFactorException::class, $exception);
            self::assertStringContainsString('TimeStepStoreInterface', $exception->getMessage());
            self::assertStringContainsString('allowInMemoryReplayProtection', $exception->getMessage());
        }
    }

    #[Test]
    public function createFactoryAllowsInMemoryReplayProtectionOnlyWhenExplicitlyEnabled(): void
    {
        $options = new TwoFactorOptions(
            clock: $this->clock,
            allowInMemoryReplayProtection: true,
        );
        $manager = TwoFactorManager::create($options, $this->store, $this->recoveryStore, $this->hasher);

        self::assertInstanceOf(InMemoryTimeStepStore::class, $manager->totp()->timeStepStore());
        $result = $manager->beginEnrollment('user-1', 'alice@example.com');
        self::assertTrue($manager->confirmEnrollment('user-1', $manager->totp()->code($result->secret, $this->now)));

        $this->now += 30;
        $code = $manager->totp()->code($result->secret, $this->now);
        self::assertTrue($manager->verify('user-1', $code));
        self::assertFalse($manager->verify('user-1', $code));
    }

    #[Test]
    public function explicitTimeStepStoreTakesPrecedenceOverInMemoryOptIn(): void
    {
        $timeSteps = new InMemoryTimeStepStore($this->clock);
        $options = new TwoFactorOptions(
            clock: $this->clock,
            allowInMemoryReplayProtection: true,
        );
        $manager = TwoFactorManager::create(
            $options,
            $this->store,
            $this->recoveryStore,
            $this->hasher,
            $timeSteps,
        );

        self::assertSame($timeSteps, $manager->totp()->timeStepStore());
    }

    #[Test]
    public function optionsWithCustomAlgorithmAndDigitsWork(): void
    {
        $options = new TwoFactorOptions(
            algorithm: TotpAlgorithm::Sha512,
            digits: 8,
            period: 60,
            secretBytes: 32,
            clock: $this->clock,
        );
        $manager = TwoFactorManager::create(
            $options,
            $this->store,
            $this->recoveryStore,
            $this->hasher,
            new InMemoryTimeStepStore($this->clock),
        );
        $result = $manager->beginEnrollment('user-1', 'alice@example.com');

        self::assertSame(32, strlen($result->secret));
        self::assertStringContainsString('algorithm=SHA512', $result->uri);
        self::assertStringContainsString('digits=8', $result->uri);
        self::assertStringContainsString('period=60', $result->uri);
        self::assertTrue($manager->confirmEnrollment('user-1', $manager->totp()->code($result->secret, $this->now)));
        self::assertTrue($manager->status('user-1'));
    }
}
