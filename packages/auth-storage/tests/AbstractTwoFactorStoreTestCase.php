<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\AuthStorage\TwoFactor\DatabaseRecoveryCodeStore;
use Renesans\AuthStorage\TwoFactor\DatabaseTimeStepStore;
use Renesans\AuthStorage\TwoFactor\DatabaseTwoFactorStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\TwoFactor\RecoveryCodeException;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RecoveryCodeOptions;
use Renesans\TwoFactor\TwoFactorException;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;

abstract class AbstractTwoFactorStoreTestCase extends AbstractDatabaseTestCase
{
    #[Test]
    public function twoFactorStorePersistsSecretsPendingStateAndEnableDisable(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = $this->twoFactorStore($this->connection, $this->tablePrefix, $clock);

            self::assertNull($store->getSecret('user-1'));
            self::assertFalse($store->isEnabled('user-1'));
            self::assertSame([], $store->getPendingRecoveryCodes('user-1'));

            $secret = "\x00binary\xffsecret";
            $store->storeSecret('user-1', $secret);
            self::assertSame($secret, $store->getSecret('user-1'));
            self::assertNull($store->getPendingSecret('user-1'));
            self::assertFalse($store->isEnabled('user-1'));

            $store->storePendingSecret('user-1', 'pending-bytes');
            self::assertSame('pending-bytes', $store->getPendingSecret('user-1'));
            self::assertSame($secret, $store->getSecret('user-1'));
            $store->clearPendingSecret('user-1');
            self::assertNull($store->getPendingSecret('user-1'));
            self::assertSame($secret, $store->getSecret('user-1'));

            $store->storePendingRecoveryCodes('user-1', ['hash-1', 'hash-2']);
            self::assertSame(['hash-1', 'hash-2'], $store->getPendingRecoveryCodes('user-1'));
            self::assertSame($secret, $store->getSecret('user-1'));
            $store->clearPendingRecoveryCodes('user-1');
            self::assertSame([], $store->getPendingRecoveryCodes('user-1'));

            $store->storePendingRecoveryCodes('user-1', ['hash-3']);
            $store->storePendingRecoveryCodes('user-1', []);
            self::assertSame([], $store->getPendingRecoveryCodes('user-1'));

            $store->storePendingSecret('user-2', 'only-pending');

            try {
                $store->enable('user-2');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->enable('missing-user');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            $store->storeSecret('user-3', 'secret-3');
            $now = 1100;
            $store->enable('user-3');
            self::assertTrue($store->isEnabled('user-3'));
            $store->enable('user-3');
            self::assertTrue($store->isEnabled('user-3'));
            $store->disable('user-3');
            self::assertFalse($store->isEnabled('user-3'));
            $store->enable('user-3');
            self::assertTrue($store->isEnabled('user-3'));

            $store->disable('never-seen-user');
            self::assertFalse($store->isEnabled('never-seen-user'));
            self::assertNull($store->getSecret('never-seen-user'));
            $store->clearPendingSecret('never-seen');
            self::assertNull($store->getPendingSecret('never-seen'));
            $store->clearPendingRecoveryCodes('never-seen-2');
            self::assertSame([], $store->getPendingRecoveryCodes('never-seen-2'));

            $store->delete('user-3');
            self::assertNull($store->getSecret('user-3'));
            self::assertFalse($store->isEnabled('user-3'));
            $store->delete('missing');
        });
    }

    #[Test]
    public function twoFactorStoreRejectsInvalidInputCorruptionAndWrapsErrors(): void
    {
        $this->runCoroutine(function (): void {
            $store = $this->twoFactorStore($this->connection, $this->tablePrefix, static fn (): int => 1000);

            try {
                $store->storeSecret('', 'secret');
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->storeSecret('user', '');
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->storePendingRecoveryCodes('user', ['']);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $store->storeSecret('user-corrupt', 'secret');
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::TWO_FACTOR_USERS) . ' SET secret = ? WHERE user_id = ?',
                ['!!!not-base64!!!', 'user-corrupt'],
            );

            try {
                $store->getSecret('user-corrupt');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            $store->storePendingRecoveryCodes('user-codes', ['hash']);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::TWO_FACTOR_USERS) . ' SET pending_recovery_codes = ? WHERE user_id = ?',
                ['{bad-json', 'user-codes'],
            );

            try {
                $store->getPendingRecoveryCodes('user-codes');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(TwoFactorException::class);
            (new DatabaseTwoFactorStore(
                $this->connection,
                'missing_tables_',
                null,
                $this->encryptCallback(),
                $this->decryptCallback(),
            ))->getSecret('user');
        });
    }

    #[Test]
    public function twoFactorStoreEncryptsSecretsAtRestAndFailsClosedWithoutKey(): void
    {
        $this->runCoroutine(function (): void {
            $store = $this->twoFactorStore($this->connection, $this->tablePrefix, static fn (): int => 1000);
            $secret = "\x00binary\xffsecret";
            $store->storeSecret('encrypted-user', $secret);
            $store->storePendingSecret('encrypted-user', 'pending-secret');

            $row = $this->connection->query(
                'SELECT secret, pending_secret FROM ' . $this->quotedTable(TableNames::TWO_FACTOR_USERS)
                . ' WHERE user_id = ?',
                ['encrypted-user'],
            )->first();
            self::assertIsArray($row);
            $storedSecret = $row['secret'] ?? null;
            $storedPending = $row['pending_secret'] ?? null;
            self::assertIsString($storedSecret);
            self::assertIsString($storedPending);
            self::assertNotSame(base64_encode($secret), $storedSecret);
            self::assertStringStartsWith('v1:test-key:', $storedSecret);
            self::assertStringStartsWith('v1:test-key:', $storedPending);
            self::assertStringNotContainsString($secret, $storedSecret);
            self::assertSame($secret, $store->getSecret('encrypted-user'));
            self::assertSame('pending-secret', $store->getPendingSecret('encrypted-user'));

            $wrongKey = $this->twoFactorStore(
                $this->connection,
                $this->tablePrefix,
                static fn (): int => 1000,
                'another-two-factor-secret-0123456789abcdef',
            );

            try {
                $wrongKey->getSecret('encrypted-user');
                self::fail('Expected TwoFactorException for wrong encryption key');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            $unconfigured = new DatabaseTwoFactorStore($this->connection, $this->tablePrefix);

            try {
                $unconfigured->storeSecret('no-key-user', 'secret');
                self::fail('Expected TwoFactorException when encryption is not configured');
            } catch (TwoFactorException $error) {
                self::assertStringContainsString('encryption is not configured', $error->getMessage());
            }

            try {
                $unconfigured->getSecret('encrypted-user');
                self::fail('Expected TwoFactorException when decryption is not configured');
            } catch (TwoFactorException $error) {
                self::assertStringContainsString('decryption is not configured', $error->getMessage());
            }

            // AAD binds ciphertext to the user id: copying it to another user must fail decryption.
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::TWO_FACTOR_USERS)
                . ' SET secret = ? WHERE user_id = ?',
                [$storedSecret, 'copied-user'],
            );
            $store->storeSecret('copied-user', 'placeholder');
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::TWO_FACTOR_USERS)
                . ' SET secret = ? WHERE user_id = ?',
                [$storedSecret, 'copied-user'],
            );

            try {
                $store->getSecret('copied-user');
                self::fail('Expected TwoFactorException for ciphertext copied to another user');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function recoveryCodeStoreConsumesOnceAndRegenerates(): void
    {
        $this->runCoroutine(function (): void {
            $manager = $this->manager();
            $store = new DatabaseRecoveryCodeStore($this->connection, $manager, $this->tablePrefix, static fn (): int => 1000);

            self::assertSame([], $store->get('user-1'));
            self::assertSame(0, $store->count('user-1'));
            self::assertFalse($store->has('user-1'));
            self::assertFalse($store->consume('user-1', 'abc'));

            $store->store('user-1', ['hash-1', 'hash-2']);
            self::assertSame(['hash-1', 'hash-2'], $store->get('user-1'));
            self::assertSame(2, $store->count('user-1'));
            self::assertTrue($store->has('user-1'));

            $result = $store->regenerate('user-1');
            self::assertNotEmpty($result->plainCodes);
            self::assertNotEmpty($result->hashedCodes);
            self::assertCount($result->count(), $store->get('user-1'));

            $hashed = $store->get('user-1');

            foreach ($result->plainCodes as $index => $plain) {
                self::assertNotNull($manager->verify($plain, $hashed));
                self::assertNotNull($manager->verify($plain, [$result->hashedCodes[$index]]));
            }

            $firstPlain = $result->plainCodes[0];
            $formatted = strtolower(str_replace('-', ' ', $firstPlain));
            self::assertTrue($store->consume('user-1', $formatted));
            self::assertFalse($store->consume('user-1', $firstPlain));
            self::assertSame($result->count() - 1, $store->count('user-1'));
            self::assertFalse($store->consume('user-1', 'INVALID-CODE'));

            for ($i = 1; $i < count($result->plainCodes); $i++) {
                self::assertTrue($store->consume('user-1', $result->plainCodes[$i]));
            }

            self::assertSame([], $store->get('user-1'));
            self::assertSame(0, $store->count('user-1'));
            self::assertFalse($store->has('user-1'));
            self::assertFalse($store->consume('user-1', $result->plainCodes[0]));

            $store->store('user-2', ['hash-x']);
            $store->store('user-2', []);
            self::assertSame([], $store->get('user-2'));
            $store->store('user-2', ['hash-y']);
            $store->clear('user-2');
            self::assertSame([], $store->get('user-2'));
        });
    }

    #[Test]
    public function recoveryCodeStoreHandlesCorruptionValidationAndErrors(): void
    {
        $this->runCoroutine(function (): void {
            $manager = $this->manager();
            $store = new DatabaseRecoveryCodeStore($this->connection, $manager, $this->tablePrefix);

            try {
                $store->store('', ['hash']);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->store('user', ['']);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $store->store('user-corrupt', ['hash']);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::TWO_FACTOR_RECOVERY_CODES) . ' SET hashes = ? WHERE user_id = ?',
                ['{broken', 'user-corrupt'],
            );

            try {
                $store->get('user-corrupt');
                self::fail('Expected RecoveryCodeException');
            } catch (RecoveryCodeException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(RecoveryCodeException::class);
            (new DatabaseRecoveryCodeStore($this->connection, $manager, 'missing_tables_'))->get('user');
        });
    }

    #[Test]
    public function timeStepStoreReservesMonotonicallyAndCleansUp(): void
    {
        $this->runCoroutine(function (): void {
            $now = 100;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseTimeStepStore($this->connection, $this->tablePrefix, $clock);

            self::assertNull($store->lastUsed('user-1'));
            self::assertTrue($store->reserve('user-1', 10, 200));
            self::assertSame(10, $store->lastUsed('user-1'));
            self::assertFalse($store->reserve('user-1', 10, 200));
            self::assertFalse($store->reserve('user-1', 9, 250));
            self::assertTrue($store->reserve('user-1', 20, 300));
            self::assertSame(20, $store->lastUsed('user-1'));
            self::assertTrue($store->reserve('user-2', 5, 150));
            self::assertSame(5, $store->lastUsed('user-2'));
            self::assertFalse($store->reserve('user-1', 30, 100));
            self::assertFalse($store->reserve('user-1', 31, 90));
            self::assertSame(20, $store->lastUsed('user-1'));

            $now = 250;
            self::assertFalse($store->reserve('user-1', 15, 400));
            self::assertTrue($store->reserve('user-1', 40, 500));
            self::assertSame(2, $store->cleanup(250));
            self::assertSame(0, $store->cleanup(250));
            self::assertSame(40, $store->lastUsed('user-1'));
            self::assertSame(2, $store->cleanup(500));
            self::assertSame(0, $store->cleanup(500));

            $store->clear();
            self::assertNull($store->lastUsed('user-1'));
            self::assertNull($store->lastUsed('user-2'));

            try {
                $store->reserve('', 1, 1000);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->reserve('user', -1, 1000);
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
        });
    }

    #[Test]
    public function timeStepStoreWrapsDatabaseErrors(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseTimeStepStore($this->connection, 'missing_tables_', static fn (): int => 0);

            try {
                $store->reserve('user', 1, 1000);
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->cleanup(1000);
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->lastUsed('user');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(TwoFactorException::class);
            $store->clear();
        });
    }

    #[Test]
    public function recoveryCodeConsumeIsAtomicUnderConcurrency(): void
    {
        $this->runCoroutine(function (): void {
            $manager = $this->manager();
            $clock = static fn (): int => 1000;
            $store = new DatabaseRecoveryCodeStore($this->connection, $manager, $this->tablePrefix, $clock);
            $secondConnection = $this->connectAnother(static::DRIVER);
            $secondStore = new DatabaseRecoveryCodeStore($secondConnection, $manager, $this->tablePrefix, $clock);
            $result = $manager->generate(4);
            $store->store('user-1', $result->hashedCodes);
            $plain = $result->plainCodes[0];
            $futures = [
                async(static fn (): bool => $store->consume('user-1', $plain)),
                async(static fn (): bool => $secondStore->consume('user-1', $plain)),
            ];

            $results = all($futures)->await();
            $consumed = array_filter($results, static fn (bool $ok): bool => $ok);
            self::assertCount(1, $consumed);
            self::assertSame(3, $store->count('user-1'));
            self::assertFalse($store->consume('user-1', $plain));
        });
    }

    private function twoFactorStore(
        \Renesans\Database\ConnectionInterface $connection,
        string $tablePrefix = '',
        ?\Closure $clock = null,
        ?string $secret = 'renesans-two-factor-test-secret-0123456789abcdef',
    ): DatabaseTwoFactorStore {
        return new DatabaseTwoFactorStore(
            $connection,
            $tablePrefix,
            $clock,
            $this->encryptCallback($secret),
            $this->decryptCallback($secret),
        );
    }

    private function encryptCallback(?string $secret = null): \Closure
    {
        $encrypter = \Renesans\Encryption\Encrypter::fromSecret(
            $secret ?? 'renesans-two-factor-test-secret-0123456789abcdef',
            'test-key',
        );

        return static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad);
    }

    private function decryptCallback(?string $secret = null): \Closure
    {
        $encrypter = \Renesans\Encryption\Encrypter::fromSecret(
            $secret ?? 'renesans-two-factor-test-secret-0123456789abcdef',
            'test-key',
        );

        return static fn (string $payload, string $aad): string => $encrypter->decrypt($payload, $aad);
    }

    private function manager(): RecoveryCodeManager
    {
        $hasher = new PasswordHasher(new PasswordHasherOptions(
            memoryCost: 1024,
            timeCost: 1,
            threads: 1,
            bcryptCost: 4,
        ));

        return new RecoveryCodeManager($hasher, new RecoveryCodeOptions(count: 4, length: 8, segments: 2));
    }
}
