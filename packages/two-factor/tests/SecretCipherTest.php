<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Encryption\Encrypter;
use Renesans\TwoFactor\Internal\SecretCipher;
use Renesans\TwoFactor\TwoFactorException;

final class SecretCipherTest extends TestCase
{
    private function cipher(string $secret = 'renesans-two-factor-test-secret-0123456789abcdef'): SecretCipher
    {
        $encrypter = Encrypter::fromSecret($secret, 'test-key');

        return new SecretCipher(
            static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
            static fn (string $payload, string $aad): string => $encrypter->decrypt($payload, $aad),
        );
    }

    #[Test]
    public function sealsAndOpensWithBoundAad(): void
    {
        $cipher = $this->cipher();
        $secret = "\x00binary\xffsecret";
        $payload = $cipher->seal($secret, 'user-1', 'secret');

        self::assertStringStartsWith('v1:test-key:', $payload);
        self::assertNotSame($secret, $payload);
        self::assertStringNotContainsString($secret, $payload);
        self::assertStringNotContainsString(base64_encode($secret), $payload);
        self::assertSame($secret, $cipher->open($payload, 'user-1', 'secret'));
        self::assertSame('renesans:two-factor:secret:v1:user-1', SecretCipher::aad('user-1', 'secret'));
    }

    #[Test]
    public function failsToOpenWithWrongKeyOrDifferentUserOrField(): void
    {
        $cipher = $this->cipher();
        $payload = $cipher->seal('secret', 'user-1', 'secret');
        $wrongKey = $this->cipher('another-two-factor-secret-0123456789abcdef');

        foreach (
            [
                static fn () => $wrongKey->open($payload, 'user-1', 'secret'),
                static fn () => $cipher->open($payload, 'user-2', 'secret'),
                static fn () => $cipher->open($payload, 'user-1', 'pending_secret'),
            ] as $operation
        ) {
            try {
                $operation();
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function failsClosedWithoutCallbacks(): void
    {
        $cipher = new SecretCipher();

        try {
            $cipher->seal('secret', 'user-1', 'secret');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException $error) {
            self::assertStringContainsString('encryption is not configured', $error->getMessage());
        }

        try {
            $cipher->open('payload', 'user-1', 'secret');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException $error) {
            self::assertStringContainsString('decryption is not configured', $error->getMessage());
        }
    }

    #[Test]
    public function validatesCallbacksAndCipherOutput(): void
    {
        try {
            new SecretCipher(static fn (string $plaintext, string $aad): string => $plaintext);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            new SecretCipher(null, static fn (string $payload, string $aad): string => $payload);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        foreach (['', "bad\0value"] as $output) {
            $cipher = new SecretCipher(
                static fn (string $plaintext, string $aad): string => $output,
                static fn (string $payload, string $aad): string => $payload,
            );

            try {
                $cipher->seal('secret', 'user-1', 'secret');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException $error) {
                self::assertStringContainsString('invalid payload', $error->getMessage());
            }
        }

        $throwingEncrypt = new SecretCipher(
            static function (string $plaintext, string $aad): string {
                throw new \RuntimeException('encrypt failed');
            },
            static fn (string $payload, string $aad): string => $payload,
        );

        try {
            $throwingEncrypt->seal('secret', 'user-1', 'secret');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException $error) {
            self::assertStringContainsString('Failed to encrypt', $error->getMessage());
        }

        $emptyDecrypt = new SecretCipher(
            static fn (string $plaintext, string $aad): string => 'cipher',
            static fn (string $payload, string $aad): string => '',
        );

        try {
            $emptyDecrypt->open('cipher', 'user-1', 'secret');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException $error) {
            self::assertStringContainsString('corrupted', $error->getMessage());
        }

        $throwingDecrypt = new SecretCipher(
            static fn (string $plaintext, string $aad): string => 'cipher',
            static function (string $payload, string $aad): string {
                throw new \RuntimeException('decrypt failed');
            },
        );

        try {
            $throwingDecrypt->open('cipher', 'user-1', 'secret');
            self::fail('Expected TwoFactorException');
        } catch (TwoFactorException $error) {
            self::assertStringContainsString('cannot be decrypted', $error->getMessage());
        }

        foreach (['', null, 123] as $stored) {
            try {
                $emptyDecrypt->open($stored, 'user-1', 'secret');
                self::fail('Expected TwoFactorException');
            } catch (TwoFactorException $error) {
                self::assertStringContainsString('corrupted', $error->getMessage());
            }
        }
    }
}
