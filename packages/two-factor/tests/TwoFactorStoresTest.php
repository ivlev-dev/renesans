<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\TwoFactor\InMemoryTwoFactorStore;
use Renesans\TwoFactor\TwoFactorException;

final class TwoFactorStoresTest extends TestCase
{
    #[Test]
    public function managesSecretsAndEnabledState(): void
    {
        $store = new InMemoryTwoFactorStore();

        self::assertNull($store->getSecret('user-1'));
        self::assertNull($store->getPendingSecret('user-1'));
        self::assertSame([], $store->getPendingRecoveryCodes('user-1'));
        self::assertFalse($store->isEnabled('user-1'));

        $store->storeSecret('user-1', 'secret-bytes');
        self::assertSame('secret-bytes', $store->getSecret('user-1'));
        self::assertFalse($store->isEnabled('user-1'));

        $store->enable('user-1');
        self::assertTrue($store->isEnabled('user-1'));
        $store->disable('user-1');
        self::assertFalse($store->isEnabled('user-1'));
        self::assertSame('secret-bytes', $store->getSecret('user-1'));

        $store->storePendingSecret('user-1', 'pending-bytes');
        self::assertSame('pending-bytes', $store->getPendingSecret('user-1'));
        $store->clearPendingSecret('user-1');
        self::assertNull($store->getPendingSecret('user-1'));

        $store->storePendingRecoveryCodes('user-1', ['h1', 'h2']);
        self::assertSame(['h1', 'h2'], $store->getPendingRecoveryCodes('user-1'));
        $store->clearPendingRecoveryCodes('user-1');
        self::assertSame([], $store->getPendingRecoveryCodes('user-1'));

        $store->storePendingRecoveryCodes('user-1', ['h1']);
        $store->storePendingRecoveryCodes('user-1', []);
        self::assertSame([], $store->getPendingRecoveryCodes('user-1'));

        $store->enable('user-1');
        $store->delete('user-1');
        self::assertNull($store->getSecret('user-1'));
        self::assertNull($store->getPendingSecret('user-1'));
        self::assertSame([], $store->getPendingRecoveryCodes('user-1'));
        self::assertFalse($store->isEnabled('user-1'));
    }

    #[Test]
    public function rejectsEnablingWithoutSecret(): void
    {
        $store = new InMemoryTwoFactorStore();

        $this->expectException(TwoFactorException::class);
        $store->enable('user-1');
    }

    #[Test]
    public function validatesUserIdsSecretsAndHashes(): void
    {
        $store = new InMemoryTwoFactorStore();

        foreach (
            [
                static fn () => $store->getSecret(''),
                static fn () => $store->getSecret("bad\0"),
                static fn () => $store->storeSecret('', 'secret'),
                static fn () => $store->storeSecret('user', ''),
                static fn () => $store->storePendingSecret('user', ''),
                static fn () => $store->clearPendingSecret(''),
                static fn () => $store->storePendingRecoveryCodes('', ['h']),
                static fn () => $store->getPendingRecoveryCodes(''),
                static fn () => $store->clearPendingRecoveryCodes(''),
                static fn () => $store->enable(''),
                static fn () => $store->disable(''),
                static fn () => $store->isEnabled(''),
                static fn () => $store->delete(''),
            ] as $operation
        ) {
            try {
                $operation();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            /** @phpstan-ignore-next-line */
            $store->storePendingRecoveryCodes('user', ['key' => 'h']);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            /** @phpstan-ignore-next-line */
            $store->storePendingRecoveryCodes('user', ['']);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}
