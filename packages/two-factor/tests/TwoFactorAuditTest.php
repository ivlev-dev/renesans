<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditQuery;
use Renesans\Auth\Audit\InMemoryAuditLog;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\TwoFactor\InMemoryRecoveryCodeStore;
use Renesans\TwoFactor\InMemoryTimeStepStore;
use Renesans\TwoFactor\InMemoryTwoFactorStore;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;

final class TwoFactorAuditTest extends TestCase
{
    private int $now = 1000;

    #[Test]
    public function enableDisableAndVerifyFailureAreAuditedWithoutCodes(): void
    {
        $clock = function (): int {
            return $this->now;
        };
        $options = new TwoFactorOptions(clock: $clock);
        $hasher = new PasswordHasher(new PasswordHasherOptions(
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            bcryptCost: 4,
        ));
        $log = new InMemoryAuditLog();
        $store = new InMemoryTwoFactorStore();
        $recoveryStore = new InMemoryRecoveryCodeStore(new RecoveryCodeManager($hasher, $options->recoveryOptions()));
        $manager = TwoFactorManager::create(
            $options,
            $store,
            $recoveryStore,
            $hasher,
            new InMemoryTimeStepStore($options->clock),
            $log,
        );

        $enrollment = $manager->beginEnrollment('u-1', 'alice@example.com');
        self::assertFalse($manager->confirmEnrollment('u-1', '000000'));
        $failedEnable = $log->find(new AuditQuery(action: AuditAction::TWO_FACTOR_ENABLED));
        self::assertCount(1, $failedEnable);
        self::assertSame(AuditOutcome::FAILURE, $failedEnable[0]->outcome);
        self::assertSame('invalid_code', $failedEnable[0]->metadata['reason'] ?? null);
        self::assertSame('u-1', $failedEnable[0]->actorId);

        $code = $manager->totp()->code($enrollment->secret, $this->now);
        self::assertTrue($manager->confirmEnrollment('u-1', $code));
        $enabled = $log->find(new AuditQuery(action: AuditAction::TWO_FACTOR_ENABLED, outcome: AuditOutcome::SUCCESS));
        self::assertCount(1, $enabled);
        self::assertSame('user:u-1', $enabled[0]->resource);

        self::assertFalse($manager->verify('u-1', '999999'));
        $verifyFailed = $log->find(new AuditQuery(action: AuditAction::TWO_FACTOR_VERIFY_FAILED));
        self::assertCount(1, $verifyFailed);
        self::assertSame(AuditOutcome::FAILURE, $verifyFailed[0]->outcome);
        self::assertSame('invalid_code', $verifyFailed[0]->metadata['reason'] ?? null);

        self::assertFalse($manager->disable('u-1', '888888'));
        $disabledFailed = $log->find(new AuditQuery(action: AuditAction::TWO_FACTOR_DISABLED, outcome: AuditOutcome::FAILURE));
        self::assertCount(1, $disabledFailed);
        self::assertSame('verification_failed', $disabledFailed[0]->metadata['reason'] ?? null);

        $this->now += 30;
        $freshCode = $manager->totp()->code($enrollment->secret, $this->now);
        self::assertTrue($manager->disable('u-1', $freshCode));
        $disabled = $log->find(new AuditQuery(action: AuditAction::TWO_FACTOR_DISABLED, outcome: AuditOutcome::SUCCESS));
        self::assertCount(1, $disabled);

        $encoded = json_encode(array_map(static fn ($event): array => $event->toArray(), $log->all()), JSON_THROW_ON_ERROR);
        foreach (['000000', '999999', '888888', $code, $freshCode, $enrollment->secret] as $secret) {
            self::assertStringNotContainsString($secret, $encoded);
        }
    }
}
