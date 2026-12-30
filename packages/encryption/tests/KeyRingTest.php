<?php

declare(strict_types=1);

namespace Renesans\Encryption\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Encryption\DecryptionException;
use Renesans\Encryption\EncryptedPayload;
use Renesans\Encryption\InvalidKeyException;
use Renesans\Encryption\Key;
use Renesans\Encryption\KeyNotFoundException;
use Renesans\Encryption\KeyRing;
use Renesans\Encryption\KeyRingMigrator;

final class KeyRingTest extends TestCase
{
    private function ring(): KeyRing
    {
        return new KeyRing([
            'k1' => Key::derive('secret-1'),
            'k2' => Key::derive('secret-2'),
        ], 'k1');
    }

    #[Test]
    public function itEncryptsWithCurrentKeyAndDecryptsWithAnyActiveKey(): void
    {
        $ring = $this->ring();
        $payload = $ring->encrypt('hello', 'ctx');

        self::assertStringStartsWith('v1:k1:', $payload);
        self::assertSame('hello', $ring->decrypt($payload, 'ctx'));

        $ring->setCurrent('k2');
        $rotated = $ring->encrypt('hello', 'ctx');
        self::assertStringStartsWith('v1:k2:', $rotated);
        self::assertSame('hello', $ring->decrypt($payload, 'ctx'));
        self::assertSame('hello', $ring->decrypt($rotated, 'ctx'));
    }

    #[Test]
    public function itEncryptsWithExplicitKeyId(): void
    {
        $ring = $this->ring();
        $payload = $ring->encryptWithKeyId('k2', 'explicit');

        self::assertStringStartsWith('v1:k2:', $payload);
        self::assertSame('explicit', $ring->decrypt($payload));
    }

    #[Test]
    public function itReencryptsWithCurrentKey(): void
    {
        $ring = $this->ring();
        $old = $ring->encrypt('data', 'aad');
        $ring->setCurrent('k2');
        $new = $ring->reencrypt($old, 'aad');

        self::assertStringStartsWith('v1:k2:', $new);
        self::assertSame('data', $ring->decrypt($new, 'aad'));

        $newPayload = $ring->reencryptPayload(EncryptedPayload::fromString($new), 'aad');
        self::assertSame('k2', $newPayload->kid);
        self::assertSame('data', $ring->decryptPayload($newPayload, 'aad'));
    }

    #[Test]
    public function itRotatesAndRemovesOldKeys(): void
    {
        $ring = $this->ring();
        $payload = $ring->encrypt('before');
        $ring->rotate('k3', Key::derive('secret-3'));

        self::assertSame('k3', $ring->currentKid());
        self::assertSame(['k1', 'k2', 'k3'], $ring->kids());
        self::assertTrue($ring->has('k3'));
        self::assertSame('before', $ring->decrypt($payload));

        $ring->remove('k1');
        self::assertFalse($ring->has('k1'));

        $this->expectException(KeyNotFoundException::class);
        $ring->decrypt($payload);
    }

    #[Test]
    public function itRejectsRemovingCurrentKeyOrUnknownKey(): void
    {
        $ring = $this->ring();

        try {
            $ring->remove('k1');
            self::fail('Current key removal must fail');
        } catch (InvalidKeyException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(KeyNotFoundException::class);
        $ring->setCurrent('missing');
    }

    #[Test]
    public function itRejectsDuplicateKeysAndInvalidCurrent(): void
    {
        $ring = $this->ring();

        try {
            $ring->add('k1', Key::derive('dup'));
            self::fail('Duplicate key must fail');
        } catch (InvalidKeyException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(KeyNotFoundException::class);
        new KeyRing(['k1' => Key::derive('secret')], 'k2');
    }

    #[Test]
    public function itRejectsEmptyRingAndInvalidKids(): void
    {
        try {
            new KeyRing([], 'k1');
            self::fail('Empty ring must fail');
        } catch (InvalidKeyException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidKeyException::class);
        new KeyRing(['bad kid' => Key::derive('secret')], 'bad kid');
    }

    #[Test]
    public function itThrowsOnMissingKeyAndTampering(): void
    {
        $ring = $this->ring();
        $payload = $ring->encrypt('secret');

        try {
            $ring->decrypt('v1:unknown:AAAA:AAAA:AAAA');
            self::fail('Missing key must fail');
        } catch (DecryptionException) {
            self::addToAssertionCount(1);
        }

        try {
            $ring->encryptWithKeyId('nope', 'x');
            self::fail('Missing key must fail');
        } catch (KeyNotFoundException) {
            self::addToAssertionCount(1);
        }

        $parts = explode(':', $payload);
        $parts[3] = $parts[3] === 'AAAA' ? 'BBBB' : 'AAAA';
        $tampered = implode(':', $parts);

        $this->expectException(DecryptionException::class);
        $ring->decrypt($tampered);
    }

    #[Test]
    public function itBuildsRingFromSecrets(): void
    {
        $ring = KeyRing::fromSecrets(['a' => 'one', 'b' => 'two'], 'b', 'salt');

        self::assertSame(['a', 'b'], $ring->kids());
        self::assertSame('b', $ring->currentKid());
        self::assertSame('value', $ring->decrypt($ring->encrypt('value')));
    }

    #[Test]
    public function itReadsLegacyDerivedRingPayloadsAndReencryptsThem(): void
    {
        $secrets = ['a' => 'one', 'b' => 'two'];
        $legacy = KeyRing::fromLegacySecrets($secrets, 'b', 'salt');
        $oldPayload = $legacy->encrypt('legacy value', 'ctx');

        $current = KeyRing::fromSecrets($secrets, 'b', 'salt');

        try {
            $current->decrypt($oldPayload, 'ctx');
            self::fail('Current key derivation must not decrypt legacy payload');
        } catch (DecryptionException) {
            $this->addToAssertionCount(1);
        }

        $migrator = KeyRingMigrator::fromSecrets($secrets, 'b', 'salt');

        self::assertSame('legacy value', $migrator->decrypt($oldPayload, 'ctx'));
        self::assertSame('legacy value', $migrator->legacy()->decrypt($oldPayload, 'ctx'));

        $reencrypted = $migrator->reencrypt($oldPayload, 'ctx');

        self::assertNotSame($oldPayload, $reencrypted);
        self::assertSame('legacy value', $current->decrypt($reencrypted, 'ctx'));
        self::assertSame('legacy value', $migrator->decrypt($reencrypted, 'ctx'));
        self::assertSame('legacy value', $migrator->current()->decrypt($reencrypted, 'ctx'));

        $legacyWithoutSalt = KeyRing::fromLegacySecrets(['k1' => 'secret'], 'k1');
        $currentWithoutSalt = KeyRing::fromSecrets(['k1' => 'secret'], 'k1');
        $payload = $legacyWithoutSalt->encrypt('no explicit salt');

        try {
            $currentWithoutSalt->decrypt($payload);
            self::fail('Key ring derivation changed even with empty explicit salt');
        } catch (DecryptionException) {
            $this->addToAssertionCount(1);
        }

        $migratorWithoutSalt = KeyRingMigrator::fromSecrets(['k1' => 'secret'], 'k1');

        self::assertSame('no explicit salt', $migratorWithoutSalt->decrypt($payload));
    }

    #[Test]
    public function itReplacesCachedEncrypterWhenKeyIsRemovedAndAddedAgain(): void
    {
        $ring = $this->ring();
        $payload = $ring->encryptWithKeyId('k1', 'old-key-secret');

        $ring->setCurrent('k2');
        $ring->remove('k1');
        $ring->add('k1', Key::derive('different-secret'));

        try {
            $ring->decrypt($payload);
            self::fail('Old payload must not decrypt with replacement key');
        } catch (DecryptionException) {
            self::addToAssertionCount(1);
        }

        $newPayload = $ring->encryptWithKeyId('k1', 'new-key-secret');
        self::assertSame('new-key-secret', $ring->decrypt($newPayload));
    }
}
