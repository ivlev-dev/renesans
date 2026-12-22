<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\TwoFactor\Base32;
use Renesans\TwoFactor\InMemoryTimeStepStore;
use Renesans\TwoFactor\Tests\Support\TwoFactorTestSupport;
use Renesans\TwoFactor\TimeStepStoreInterface;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpAlgorithm;
use Renesans\TwoFactor\TotpManager;
use Renesans\TwoFactor\TotpService;

final class TimeStepStoreAndTotpManagerTest extends TestCase
{
    use TwoFactorTestSupport;

    private const string SECRET = '12345678901234567890';

    #[Test]
    public function reservesStepsMonotonically(): void
    {
        $now = 100;
        $store = new InMemoryTimeStepStore($this->clock($now));

        self::assertTrue($store->reserve('user-1', 10, 200));
        self::assertSame(10, $store->lastUsed('user-1'));
        self::assertFalse($store->reserve('user-1', 10, 200));
        self::assertFalse($store->reserve('user-1', 9, 200));
        self::assertTrue($store->reserve('user-1', 11, 200));
        self::assertSame(11, $store->lastUsed('user-1'));
        self::assertTrue($store->reserve('user-2', 5, 200));
        self::assertSame(5, $store->lastUsed('user-2'));
        self::assertFalse($store->reserve('user-1', 11, 100));
    }

    #[Test]
    public function rejectsExpiredReservation(): void
    {
        $now = 100;
        $store = new InMemoryTimeStepStore($this->clock($now));

        self::assertFalse($store->reserve('user-1', 1, 100));
        self::assertNull($store->lastUsed('user-1'));
    }

    #[Test]
    public function cleanupRemovesExpiredEntriesButKeepsLastUsed(): void
    {
        $now = 100;
        $store = new InMemoryTimeStepStore($this->clock($now));

        self::assertTrue($store->reserve('user-1', 1, 150));
        self::assertTrue($store->reserve('user-2', 2, 250));
        self::assertSame(0, $store->cleanup(100));
        $now = 150;
        self::assertSame(1, $store->cleanup(150));
        self::assertSame(0, $store->cleanup(150));
        self::assertSame(1, $store->lastUsed('user-1'));
        self::assertFalse($store->reserve('user-1', 1, 300));
        self::assertTrue($store->reserve('user-1', 2, 300));
        $store->clear();
        self::assertNull($store->lastUsed('user-1'));
        self::assertNull($store->lastUsed('user-2'));
    }

    #[Test]
    public function cleanupHandlesSharedAndReusedExpiryBuckets(): void
    {
        $now = 100;
        $store = new InMemoryTimeStepStore($this->clock($now));

        self::assertTrue($store->reserve('user-1', 1, 150));
        self::assertTrue($store->reserve('user-1', 2, 150));
        self::assertTrue($store->reserve('user-2', 1, 200));
        self::assertSame(2, $store->cleanup(150));
        self::assertSame(2, $store->lastUsed('user-1'));
        self::assertTrue($store->reserve('user-3', 1, 150));
        self::assertSame(1, $store->cleanup(160));
        self::assertSame(0, $store->cleanup(160));
        self::assertSame(1, $store->cleanup(200));
        self::assertSame(0, $store->cleanup(300));
    }

    #[Test]
    public function storeValidatesInput(): void
    {
        $store = new InMemoryTimeStepStore();

        try {
            $store->reserve('', 1, time() + 10);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->reserve("bad\0key", 1, time() + 10);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->reserve('user', -1, time() + 10);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $store->lastUsed('');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function managerGeneratesCodesAndVerifiesWithWindow(): void
    {
        $now = 1111111109;
        $clock = $this->clock($now);
        $totp = new Totp(TotpAlgorithm::Sha1, 8, clock: $clock);
        $store = new InMemoryTimeStepStore($clock);
        $manager = new TotpManager($totp, $store, $clock);

        self::assertSame($totp, $manager->totp());
        self::assertSame($store, $manager->timeStepStore());
        self::assertSame(1, $manager->window());
        self::assertSame($now, $manager->now());
        self::assertSame(20, strlen($manager->generateSecret()));
        self::assertSame(32, strlen($manager->generateSecret(32)));
        self::assertSame('07081804', $manager->code(self::SECRET));
        self::assertSame('07081804', $manager->code(self::SECRET, $now));
        self::assertTrue($manager->verifyCode(self::SECRET, '07081804', $now, null, $matched));
        self::assertSame(intdiv($now, 30), $matched);
        self::assertFalse($manager->verifyCode(self::SECRET, '07081804', $now + 60, 0));
        self::assertTrue($manager->verifyCode(self::SECRET, '07081804', $now + 30, 1));
        self::assertTrue($manager->verifyCode(self::SECRET, '0708 1804'));
    }

    #[Test]
    public function managerRejectsNegativeWindowAndInvalidIdentifier(): void
    {
        $totp = new Totp();

        try {
            new TotpManager($totp, new InMemoryTimeStepStore(), window: -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $manager = new TotpManager($totp, new InMemoryTimeStepStore());

        try {
            $manager->verifyWithReplayProtection('', self::SECRET, '287082', 59);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $manager->verifyWithReplayProtection("bad\0", self::SECRET, '287082', 59);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function replayProtectionRejectsReuseAndOlderSteps(): void
    {
        $now = 1000;
        $clock = $this->clock($now);
        $totp = new Totp(TotpAlgorithm::Sha1, 6, 30, $clock);
        $store = new InMemoryTimeStepStore($clock);
        $manager = new TotpManager($totp, $store, $clock, 1);

        $step = $totp->timeStep($now);
        $code = $manager->code(self::SECRET);

        self::assertTrue($manager->verifyWithReplayProtection('user-1', self::SECRET, $code, timestamp: $now, matchedStep: $matched));
        self::assertSame($step, $matched);
        self::assertFalse($manager->verifyWithReplayProtection('user-1', self::SECRET, $code, timestamp: $now, matchedStep: $matched));
        self::assertNull($matched);

        $nextCode = $manager->code(self::SECRET, $now + 30);
        self::assertTrue($manager->verifyWithReplayProtection('user-1', self::SECRET, $nextCode, timestamp: $now + 30, matchedStep: $matched));
        self::assertSame($step + 1, $matched);

        $olderCode = $manager->code(self::SECRET, $now);
        self::assertFalse($manager->verifyWithReplayProtection('user-1', self::SECRET, $olderCode, timestamp: $now + 30));

        self::assertFalse($manager->verifyWithReplayProtection('user-1', self::SECRET, '000000', timestamp: $now));
        self::assertTrue($manager->verifyWithReplayProtection('user-2', self::SECRET, $code, timestamp: $now));
    }

    #[Test]
    public function replayProtectionWorksWithCustomServiceAlias(): void
    {
        $now = 59;
        $clock = $this->clock($now);
        $service = new TotpService(new Totp(TotpAlgorithm::Sha1, 8, clock: $clock), new InMemoryTimeStepStore($clock), $clock);
        $timeSteps = $service->timeStepStore();

        self::assertInstanceOf(TotpManager::class, $service);
        self::assertInstanceOf(TimeStepStoreInterface::class, $timeSteps);
        self::assertTrue($service->verifyWithReplayProtection('user', self::SECRET, '94287082'));
        self::assertFalse($service->verifyWithReplayProtection('user', self::SECRET, '94287082'));
    }

    #[Test]
    public function buildsProvisioningUriWithEncodedParameters(): void
    {
        $totp = new Totp(TotpAlgorithm::Sha256, 8, 60);
        $manager = new TotpManager($totp, new InMemoryTimeStepStore());
        $secret = '12345678901234567890';

        $uri = $manager->provisioningUri('Renesans Security', 'alice@example.com', $secret, 8, 60, TotpAlgorithm::Sha256);
        $expected = 'otpauth://totp/Renesans%20Security%3Aalice%40example.com?secret='
            . Base32::encode($secret)
            . '&issuer=Renesans%20Security&algorithm=SHA256&digits=8&period=60';

        self::assertSame($expected, $uri);

        $parts = parse_url($uri);
        self::assertIsArray($parts);
        self::assertSame('otpauth', $parts['scheme'] ?? null);
        self::assertSame('totp', $parts['host'] ?? null);

        parse_str($parts['query'] ?? '', $query);
        self::assertSame(Base32::encode($secret), $query['secret']);
        self::assertSame('Renesans Security', $query['issuer']);
        self::assertSame('SHA256', $query['algorithm']);
        self::assertSame('8', $query['digits']);
        self::assertSame('60', $query['period']);
    }

    #[Test]
    public function provisioningUriUsesTotpDefaultsAndRejectsInvalidValues(): void
    {
        $manager = new TotpManager(new Totp(TotpAlgorithm::Sha1, 6, 30), new InMemoryTimeStepStore());
        $secret = '12345678901234567890';
        $uri = $manager->provisioningUri('Acme', 'bob', $secret);

        self::assertStringContainsString('algorithm=SHA1', $uri);
        self::assertStringContainsString('digits=6', $uri);
        self::assertStringContainsString('period=30', $uri);
        self::assertSame(
            'otpauth://totp/Acme%3Abob?secret=' . Base32::encode($secret) . '&issuer=Acme&algorithm=SHA1&digits=6&period=30',
            $uri,
        );

        foreach (
            [
                ['', 'bob', $secret, null, null, null],
                ['Acme', '', $secret, null, null, null],
                ['Acme', 'bob', '', null, null, null],
                ['Acme', 'bob', $secret, 5, null, null],
                ['Acme', 'bob', $secret, 9, null, null],
                ['Acme', 'bob', $secret, null, 0, null],
            ] as [$issuer, $account, $bytes, $digits, $period, $algorithm]
        ) {
            try {
                $manager->provisioningUri($issuer, $account, $bytes, $digits, $period, $algorithm);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
