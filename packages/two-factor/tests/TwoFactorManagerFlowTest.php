<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\TwoFactor\InMemoryRecoveryCodeStore;
use Renesans\TwoFactor\InMemoryTimeStepStore;
use Renesans\TwoFactor\InMemoryTwoFactorStore;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\Tests\Support\TwoFactorTestSupport;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpManager;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;

final class TwoFactorManagerFlowTest extends TestCase
{
    use TwoFactorTestSupport;

    #[Test]
    public function managerCanBeConstructedManually(): void
    {
        $now = 500;
        $clock = $this->clock($now);
        $options = new TwoFactorOptions(clock: $clock);
        $hasher = $this->fastHasher();
        $store = new InMemoryTwoFactorStore();
        $recoveryCodes = new RecoveryCodeManager($hasher, $options->recoveryOptions());
        $recoveryStore = new InMemoryRecoveryCodeStore($recoveryCodes);
        $totp = new TotpManager(new Totp(clock: $clock), new InMemoryTimeStepStore($clock), $clock);
        $manager = new TwoFactorManager($options, $store, $recoveryStore, $totp, $recoveryCodes);

        $result = $manager->beginEnrollment('user-1', 'alice@example.com');
        self::assertFalse($manager->status('user-1'));
        self::assertTrue($manager->confirmEnrollment('user-1', $totp->code($result->secret, $now)));
        self::assertTrue($manager->status('user-1'));
    }
}
