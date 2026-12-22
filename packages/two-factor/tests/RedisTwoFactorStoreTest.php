<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Encryption\Encrypter;
use Renesans\TwoFactor\RedisTwoFactorStore;
use Renesans\TwoFactor\Tests\Support\InMemoryRedisTwoFactorBackend;
use Renesans\TwoFactor\TwoFactorException;
use Throwable;

final class RedisTwoFactorStoreTest extends TestCase
{
    private const string KEY = 'renesans-two-factor-test-secret-0123456789abcdef';

    private function store(
        InMemoryRedisTwoFactorBackend $backend,
        string $namespace = 'two_factor:',
        ?Closure $clock = null,
        ?string $secret = self::KEY,
    ): RedisTwoFactorStore {
        $encrypter = Encrypter::fromSecret($secret ?? self::KEY, 'test-key');

        return new RedisTwoFactorStore(
            $backend,
            $namespace,
            $clock,
            static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
            static fn (string $payload, string $aad): string => $encrypter->decrypt($payload, $aad),
        );
    }

    #[Test]
    public function managesSecretsPendingStateAndEnabledFlag(): void
    {
        $backend = new InMemoryRedisTwoFactorBackend();
        $now = 100;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = $this->store($backend, 'a:', $clock);
        $other = $this->store($backend, 'b:', $clock);

        self::assertNull($store->getSecret('user-1'));
        self::assertNull($store->getPendingSecret('user-1'));
        self::assertSame([], $store->getPendingRecoveryCodes('user-1'));
        self::assertFalse($store->isEnabled('user-1'));

        $secret = "\x00\xffraw-secret";
        $store->storeSecret('user-1', $secret);
        self::assertSame($secret, $store->getSecret('user-1'));
        self::assertFalse($store->isEnabled('user-1'));
        self::assertNull($other->getSecret('user-1'));

        $raw = $backend->hget('a:user-1', 'secret');
        self::assertNotNull($raw);
        self::assertStringStartsWith('v1:test-key:', $raw);
        self::assertNotSame(base64_encode($secret), $raw);
        self::assertStringNotContainsString($secret, $raw);
        self::assertStringNotContainsString(base64_encode($secret), $raw);
        $fields = $backend->fields('a:user-1');
        self::assertSame('100', $fields['created_at'] ?? null);
        self::assertSame('100', $fields['updated_at'] ?? null);

        $now = 110;
        $store->enable('user-1');
        self::assertTrue($store->isEnabled('user-1'));
        $fields = $backend->fields('a:user-1');
        self::assertSame('1', $fields['enabled'] ?? null);
        self::assertSame('110', $fields['enabled_at'] ?? null);
        self::assertSame('110', $fields['updated_at'] ?? null);
        self::assertSame('100', $fields['created_at'] ?? null);

        $store->disable('user-1');
        self::assertFalse($store->isEnabled('user-1'));
        self::assertSame($secret, $store->getSecret('user-1'));
        self::assertNull($backend->hget('a:user-1', 'enabled'));

        $store->storePendingSecret('user-1', 'pending-bytes');
        self::assertSame('pending-bytes', $store->getPendingSecret('user-1'));
        $pendingRaw = $backend->hget('a:user-1', 'pending_secret');
        self::assertIsString($pendingRaw);
        self::assertStringStartsWith('v1:test-key:', $pendingRaw);
        self::assertStringNotContainsString('pending-bytes', $pendingRaw);
        self::assertStringNotContainsString(base64_encode('pending-bytes'), $pendingRaw);
        $store->clearPendingSecret('user-1');
        self::assertNull($store->getPendingSecret('user-1'));

        $store->storePendingRecoveryCodes('user-1', ['h1', 'h2']);
        self::assertSame(['h1', 'h2'], $store->getPendingRecoveryCodes('user-1'));
        self::assertSame('["h1","h2"]', $backend->hget('a:user-1', 'pending_recovery_codes'));
        $store->storePendingRecoveryCodes('user-1', []);
        self::assertSame([], $store->getPendingRecoveryCodes('user-1'));

        $store->storePendingRecoveryCodes('user-1', ['h3']);
        $store->enable('user-1');
        $store->delete('user-1');
        self::assertNull($store->getSecret('user-1'));
        self::assertNull($store->getPendingSecret('user-1'));
        self::assertSame([], $store->getPendingRecoveryCodes('user-1'));
        self::assertFalse($store->isEnabled('user-1'));
        self::assertFalse($backend->exists('a:user-1'));
    }

    #[Test]
    public function rejectsEnablingWithoutSecretAndCorruptedData(): void
    {
        $backend = new InMemoryRedisTwoFactorBackend();
        $store = $this->store($backend);

        try {
            $store->enable('user-1');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        $backend->putField('two_factor:user-2', 'secret', 'not-base64!');
        try {
            $store->getSecret('user-2');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        $backend->putField('two_factor:user-3', 'pending_secret', '!!!');
        try {
            $store->getPendingSecret('user-3');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        $backend->putField('two_factor:user-4', 'pending_recovery_codes', '{invalid');
        try {
            $store->getPendingRecoveryCodes('user-4');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        $backend->putField('two_factor:user-5', 'pending_recovery_codes', '{"a":"b"}');
        try {
            $store->getPendingRecoveryCodes('user-5');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function fastPathsPreserveTimestampsAndEnabledSecretLookup(): void
    {
        $backend = new InMemoryRedisTwoFactorBackend();
        $now = 100;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = $this->store($backend, 'fast:', $clock);
        $key = 'fast:user-1';

        $store->storeSecret('user-1', 'first');
        $now = 150;
        $store->storeSecret('user-1', 'second');
        $fields = $backend->fields($key);
        self::assertSame('100', $fields['created_at'] ?? null);
        self::assertSame('150', $fields['updated_at'] ?? null);
        self::assertSame('second', $store->getSecret('user-1'));
        self::assertNull($store->getEnabledSecret('user-1'));

        $store->enable('user-1');
        self::assertSame('second', $store->getEnabledSecret('user-1'));
        $store->disable('user-1');
        self::assertNull($store->getEnabledSecret('user-1'));

        $store->storePendingSecret('user-1', 'pending');
        $now = 160;
        $store->clearPendingSecret('user-1');
        self::assertNull($store->getPendingSecret('user-1'));
        self::assertSame('160', $backend->hget($key, 'updated_at'));

        $store->storePendingRecoveryCodes('user-1', ['h1']);
        $now = 170;
        $store->clearPendingRecoveryCodes('user-1');
        self::assertSame([], $store->getPendingRecoveryCodes('user-1'));
        self::assertSame('170', $backend->hget($key, 'updated_at'));

        $backend->putField('fast:corrupted', 'secret', 'not-base64!');
        $backend->putField('fast:corrupted', 'enabled', '1');

        try {
            $store->getEnabledSecret('corrupted');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        $backend->putField('fast:disabled-corrupted', 'secret', 'not-base64!');
        $backend->putField('fast:disabled-corrupted', 'enabled', '0');
        self::assertNull($store->getEnabledSecret('disabled-corrupted'));

        $backend->putField('fast:enabled-missing-secret', 'enabled', '1');
        self::assertNull($store->getEnabledSecret('enabled-missing-secret'));

        foreach (['["ok",""]', '[1,2]', '["ok",null]', '[["nested"]]'] as $index => $payload) {
            $userId = 'bad-pending-' . $index;
            $backend->putField('fast:' . $userId, 'pending_recovery_codes', $payload);

            try {
                $store->getPendingRecoveryCodes($userId);
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function encryptsSecretsAtRestWithAadAndFailsClosedWithoutCallbacks(): void
    {
        $backend = new InMemoryRedisTwoFactorBackend();
        $store = $this->store($backend);
        $secret = "\x00binary\xffsecret";
        $store->storeSecret('user-1', $secret);
        $store->storePendingSecret('user-1', 'pending');
        $store->enable('user-1');
        self::assertSame($secret, $store->getSecret('user-1'));
        self::assertSame($secret, $store->getEnabledSecret('user-1'));

        $ciphertext = $backend->hget('two_factor:user-1', 'secret');
        self::assertIsString($ciphertext);

        // Wrong key must fail decryption.
        $wrongKey = $this->store($backend, secret: 'another-two-factor-secret-0123456789abcdef');

        try {
            $wrongKey->getSecret('user-1');
            self::fail('Expected TwoFactorException for wrong encryption key');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        // Missing callbacks fail closed for both writes and reads and never persist plaintext.
        $unconfigured = new RedisTwoFactorStore($backend, 'two_factor:');

        try {
            $unconfigured->storeSecret('no-key-user', 'secret');
            self::fail('Expected TwoFactorException when encryption is not configured');
        } catch (TwoFactorException $error) {
            self::assertStringContainsString('encryption is not configured', $error->getMessage());
        }
        self::assertFalse($backend->exists('two_factor:no-key-user'));

        try {
            $unconfigured->storePendingSecret('no-key-user', 'pending');
            self::fail('Expected TwoFactorException when encryption is not configured');
        } catch (TwoFactorException $error) {
            self::assertStringContainsString('encryption is not configured', $error->getMessage());
        }
        self::assertFalse($backend->exists('two_factor:no-key-user'));

        try {
            $unconfigured->getSecret('user-1');
            self::fail('Expected TwoFactorException when decryption is not configured');
        } catch (TwoFactorException $error) {
            self::assertStringContainsString('decryption is not configured', $error->getMessage());
        }

        try {
            $unconfigured->getPendingSecret('user-1');
            self::fail('Expected TwoFactorException when decryption is not configured');
        } catch (TwoFactorException $error) {
            self::assertStringContainsString('decryption is not configured', $error->getMessage());
        }

        try {
            $unconfigured->getEnabledSecret('user-1');
            self::fail('Expected TwoFactorException when decryption is not configured');
        } catch (TwoFactorException $error) {
            self::assertStringContainsString('decryption is not configured', $error->getMessage());
        }

        // AAD binds the ciphertext to userId and field: copying it elsewhere must fail.
        $backend->putField('two_factor:user-2', 'secret', $ciphertext);

        try {
            $store->getSecret('user-2');
            self::fail('Expected TwoFactorException for ciphertext copied to another user');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        $backend->putField('two_factor:user-3', 'pending_secret', $ciphertext);

        try {
            $store->getPendingSecret('user-3');
            self::fail('Expected TwoFactorException for ciphertext copied to another field');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function validatesCallbackConfigurationAndCipherFailures(): void
    {
        $backend = new InMemoryRedisTwoFactorBackend();

        try {
            new RedisTwoFactorStore($backend, 'two_factor:', null, static fn (string $plaintext, string $aad): string => $plaintext);
            self::fail('Expected InvalidArgumentException for encrypt without decrypt');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            new RedisTwoFactorStore($backend, 'two_factor:', null, null, static fn (string $payload, string $aad): string => $payload);
            self::fail('Expected InvalidArgumentException for decrypt without encrypt');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $invalidOutputs = [
            static fn (string $plaintext, string $aad): string => '',
            static fn (string $plaintext, string $aad): string => "bad\0payload",
            static function (string $plaintext, string $aad): string {
                throw new \RuntimeException('cipher exploded');
            },
        ];

        foreach ($invalidOutputs as $index => $encrypt) {
            $store = new RedisTwoFactorStore(
                $backend,
                'invalid-' . $index . ':',
                null,
                $encrypt,
                static fn (string $payload, string $aad): string => $payload,
            );

            try {
                $store->storeSecret('user-1', 'secret');
                self::fail('Expected TwoFactorException for invalid encrypt callback');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }

            self::assertFalse($backend->exists('invalid-' . $index . ':user-1'));
        }

        $emptyDecrypt = new RedisTwoFactorStore(
            $backend,
            'decrypt-empty:',
            null,
            static fn (string $plaintext, string $aad): string => 'cipher',
            static fn (string $payload, string $aad): string => '',
        );
        $backend->putField('decrypt-empty:user-1', 'secret', 'cipher');

        try {
            $emptyDecrypt->getSecret('user-1');
            self::fail('Expected TwoFactorException for empty decrypted secret');
        } catch (TwoFactorException) {
            $this->addToAssertionCount(1);
        }

        $throwingDecrypt = new RedisTwoFactorStore(
            $backend,
            'decrypt-throws:',
            null,
            static fn (string $plaintext, string $aad): string => 'cipher',
            static function (string $payload, string $aad): string {
                throw new \RuntimeException('decrypt failed');
            },
        );
        $backend->putField('decrypt-throws:user-1', 'secret', 'cipher');

        try {
            $throwingDecrypt->getSecret('user-1');
            self::fail('Expected TwoFactorException for throwing decrypt callback');
        } catch (TwoFactorException $error) {
            self::assertInstanceOf(Throwable::class, $error->getPrevious());
        }
    }

    #[Test]
    public function validatesUserIdsSecretsHashesAndPrefix(): void
    {
        $backend = new InMemoryRedisTwoFactorBackend();
        $store = $this->store($backend);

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
                function () use ($backend): RedisTwoFactorStore {
                    return $this->store($backend, '');
                },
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
            $this->store($backend, "bad\0");
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            /** @phpstan-ignore-next-line */
            $store->storePendingRecoveryCodes('user', ['key' => 'h']);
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
    }
}
