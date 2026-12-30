<?php

declare(strict_types=1);

namespace Renesans\Encryption\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Encryption\DecryptionException;
use Renesans\Encryption\EncryptedPayload;
use Renesans\Encryption\Encrypter;
use Renesans\Encryption\InvalidKeyException;
use Renesans\Encryption\Key;
use Renesans\Encryption\KeyDerivation;
use Renesans\Encryption\KeyNotFoundException;

final class EncrypterTest extends TestCase
{
    private function encrypter(string $kid = 'k1'): Encrypter
    {
        return Encrypter::fromSecret('super-secret-value', $kid);
    }

    #[Test]
    public function itEncryptsAndDecryptsVariousPayloads(): void
    {
        $encrypter = $this->encrypter();
        $samples = [
            '',
            'hello world',
            'Привет, мир! 🔐',
            "\x00\x01\x02\xff\xfe binary",
            str_repeat('large-payload-', 50000),
        ];

        foreach ($samples as $sample) {
            $payload = $encrypter->encrypt($sample);
            self::assertStringStartsWith('v1:k1:', $payload);
            self::assertNotSame($sample, $payload);
            self::assertSame($sample, $encrypter->decrypt($payload));
        }
    }

    #[Test]
    public function itUsesUniqueNoncesForEveryEncryption(): void
    {
        $encrypter = $this->encrypter();
        $first = EncryptedPayload::fromString($encrypter->encrypt('same'));
        $second = EncryptedPayload::fromString($encrypter->encrypt('same'));

        self::assertNotSame($first->nonce, $second->nonce);
        self::assertNotSame($first->ciphertext, $second->ciphertext);
    }

    #[Test]
    public function itBindsAadToTheCiphertext(): void
    {
        $encrypter = $this->encrypter();
        $payload = $encrypter->encrypt('secret', 'tenant-a');

        self::assertSame('secret', $encrypter->decrypt($payload, 'tenant-a'));
        $this->expectException(DecryptionException::class);
        $encrypter->decrypt($payload, 'tenant-b');
    }

    #[Test]
    public function itRejectsTamperedPayloadParts(): void
    {
        $encrypter = $this->encrypter();
        $payload = $encrypter->encrypt('top secret', 'ctx');

        $tampered = [
            $this->replacePart($payload, 2, self::flip('AAAA')),
            $this->replacePart($payload, 3, str_repeat('A', 8)),
            $this->replacePart($payload, 4, str_repeat('B', 8)),
        ];

        foreach ($tampered as $value) {
            try {
                $encrypter->decrypt($value, 'ctx');
                self::fail('Tampered payload must not decrypt');
            } catch (DecryptionException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itRejectsWrongKey(): void
    {
        $encrypter = $this->encrypter();
        $other = Encrypter::fromSecret('another-secret', 'k1');
        $payload = $encrypter->encrypt('secret');

        $this->expectException(DecryptionException::class);
        $other->decrypt($payload);
    }

    #[Test]
    public function itRejectsPayloadEncryptedWithDifferentKeyId(): void
    {
        $encrypter = $this->encrypter();
        $other = Encrypter::fromSecret('super-secret-value', 'k2');
        $payload = $encrypter->encrypt('secret');

        $this->expectException(KeyNotFoundException::class);
        $other->decrypt($payload);
    }

    #[Test]
    public function itValidatesEnvelopeFormat(): void
    {
        $invalid = [
            'not-a-payload',
            'v2:k1:AAAA:AAAA:AAAA',
            'v1:k1:!!!:AAAA:AAAA',
            'v1:bad kid:AAAA:AAAA:AAAA',
            'v1:k1:' . str_repeat('A', 8) . ':AAAA:' . str_repeat('A', 22),
        ];

        foreach ($invalid as $payload) {
            try {
                EncryptedPayload::fromString($payload);
                self::fail('Invalid payload must fail: ' . $payload);
            } catch (DecryptionException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itConvertsPayloadToArrayAndBack(): void
    {
        $encrypter = $this->encrypter();
        $payload = $encrypter->encryptPayload('data', 'aad');
        $array = $payload->toArray();

        self::assertSame('1', $array['version']);
        self::assertSame('k1', $array['kid']);

        $restored = EncryptedPayload::fromArray($array);
        self::assertSame('data', $encrypter->decryptPayload($restored, 'aad'));
        self::assertSame($payload->toString(), (string) $restored);
        self::assertSame($payload->toString(), EncryptedPayload::fromString($payload->toString())->toString());
    }

    #[Test]
    public function itValidatesPayloadArrayFields(): void
    {
        $this->expectException(DecryptionException::class);
        EncryptedPayload::fromArray(['version' => '1', 'kid' => 'k1']);
    }

    #[Test]
    public function itValidatesAndDerivesKeys(): void
    {
        $key = Key::derive('secret', 'salt');
        self::assertSame(32, strlen($key->bytes()));
        self::assertSame($key->bytes(), Key::derive('secret', 'salt')->bytes());
        self::assertSame(
            hash_hkdf('sha256', 'secret', 32, 'renesans-encryption-v1', 'salt'),
            $key->bytes(),
        );
        self::assertNotSame($key->bytes(), Key::derive('secret', 'other')->bytes());
        self::assertSame($key->bytes(), Key::fromBase64(base64_encode($key->bytes()))->bytes());
        self::assertSame($key->bytes(), Key::fromHex(bin2hex($key->bytes()))->bytes());
        self::assertSame($key->bytes(), Key::fromBytes($key->bytes())->bytes());

        foreach (['', 'short', base64_encode('short'), str_repeat('a', 64)] as $invalid) {
            try {
                if ($invalid === '') {
                    Key::derive($invalid);
                } elseif (strlen($invalid) === 64) {
                    $decoded = hex2bin($invalid);
                    self::assertIsString($decoded);
                    self::assertSame(32, strlen($decoded));
                    continue;
                } else {
                    Key::fromBase64($invalid);
                }
                self::fail('Invalid key must fail');
            } catch (InvalidKeyException) {
                self::addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidKeyException::class);
        Key::fromBytes('too-short');
    }

    #[Test]
    public function itSupportsExplicitLegacyKeyDerivationForOldCiphertexts(): void
    {
        $legacyKey = Key::deriveLegacy('secret', 'salt');
        $expected = hash_hkdf('sha256', 'secret', 32, 'renesans-encryption-v1' . 'salt');

        self::assertSame($expected, $legacyKey->bytes());
        self::assertNotSame($legacyKey->bytes(), Key::derive('secret', 'salt')->bytes());
        self::assertSame($expected, Key::derive('secret', 'salt', KeyDerivation::V1Legacy)->bytes());
        self::assertSame(Key::derive('secret')->bytes(), Key::deriveLegacy('secret')->bytes());

        $legacyEncrypter = Encrypter::fromSecret('secret', 'k1', 'salt', KeyDerivation::V1Legacy);
        $payload = $legacyEncrypter->encrypt('old data', 'aad');

        self::assertSame('old data', $legacyEncrypter->decrypt($payload, 'aad'));

        $current = Encrypter::fromSecret('secret', 'k1', 'salt');

        try {
            $current->decrypt($payload, 'aad');
            self::fail('Current derivation must not decrypt a legacy payload');
        } catch (DecryptionException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function itRejectsInvalidKeyIdAndEmptySecret(): void
    {
        $this->expectException(InvalidKeyException::class);
        Encrypter::fromSecret('', 'k1');
    }

    #[Test]
    public function itRejectsInvalidConstructorKeyId(): void
    {
        $this->expectException(InvalidKeyException::class);
        new Encrypter(Key::derive('secret'), 'bad kid!');
    }

    #[Test]
    public function itRejectsTamperedNonceWithValidLength(): void
    {
        $encrypter = $this->encrypter();
        $payload = $encrypter->encrypt('top secret');
        $parts = explode(':', $payload);
        $parts[2] = ($parts[2][0] === 'A' ? 'B' : 'A') . substr($parts[2], 1);

        $this->expectException(DecryptionException::class);
        $encrypter->decrypt(implode(':', $parts));
    }

    #[Test]
    public function itRejectsNonCanonicalVersionsAndInvalidBase64UrlCharacters(): void
    {
        foreach (['v01:k1:AAAA:AAAA:AAAA', 'v1x:k1:AAAA:AAAA:AAAA', 'v1:k1:AA+A:AAAA:AAAA'] as $payload) {
            try {
                EncryptedPayload::fromString($payload);
                self::fail('Invalid payload must fail: ' . $payload);
            } catch (DecryptionException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itAcceptsUrlSafeBase64AndRejectsBadHexKeyCharacters(): void
    {
        $key = Key::derive('secret');
        $urlSafe = rtrim(strtr(base64_encode($key->bytes()), '+/', '-_'), '=');
        self::assertSame($key->bytes(), Key::fromBase64('  ' . $urlSafe . '  ')->bytes());
        self::assertSame(32, strlen(Key::fromHex(strtoupper(bin2hex($key->bytes())))->bytes()));

        $this->expectException(InvalidKeyException::class);
        Key::fromHex(str_repeat('g', 64));
    }

    private function replacePart(string $payload, int $index, string $value): string
    {
        $parts = explode(':', $payload);
        $parts[$index] = $value;

        return implode(':', $parts);
    }

    private static function flip(string $value): string
    {
        return $value === 'AAAA' ? 'BBBB' : 'AAAA';
    }
}
