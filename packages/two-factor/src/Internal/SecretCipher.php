<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Internal;

use Closure;
use InvalidArgumentException;
use Renesans\TwoFactor\TwoFactorException;
use Throwable;

/**
 * AEAD encryption/decryption of TOTP secrets at rest with AAD bound to the user id and field.
 *
 * Callbacks receive (plaintext, aad) -> ciphertext and (ciphertext, aad) -> plaintext.
 * Both are required to store or read secrets; without them secret operations fail closed.
 */
final class SecretCipher
{
    /**
     * @var (Closure(string, string): string)|null
     */
    private readonly ?Closure $encrypt;

    /**
     * @var (Closure(string, string): string)|null
     */
    private readonly ?Closure $decrypt;

    /**
     * @param (callable(string, string): string)|null $encrypt Encrypts (plaintext, AAD) -> ciphertext.
     * @param (callable(string, string): string)|null $decrypt Decrypts (ciphertext, AAD) -> plaintext.
     */
    public function __construct(?callable $encrypt = null, ?callable $decrypt = null)
    {
        if (($encrypt === null) !== ($decrypt === null)) {
            throw new InvalidArgumentException(
                'Two-factor secret encryption requires both encrypt and decrypt callbacks or neither.',
            );
        }

        $this->encrypt = $encrypt === null ? null : Closure::fromCallable($encrypt);
        $this->decrypt = $decrypt === null ? null : Closure::fromCallable($decrypt);
    }

    public static function aad(string $userId, string $field): string
    {
        return 'renesans:two-factor:' . $field . ':v1:' . $userId;
    }

    public function seal(string $secretBytes, string $userId, string $field): string
    {
        if ($this->encrypt === null) {
            throw new TwoFactorException(
                'Two-factor secret encryption is not configured; pass encrypt and decrypt callbacks backed by an application key.',
            );
        }

        try {
            $payload = ($this->encrypt)($secretBytes, self::aad($userId, $field));
        } catch (Throwable $error) {
            throw new TwoFactorException('Failed to encrypt two-factor secret.', 0, $error);
        }

        if ($payload === '' || str_contains($payload, "\0")) {
            throw new TwoFactorException('Two-factor secret encryption returned an invalid payload.');
        }

        return $payload;
    }

    public function open(mixed $stored, string $userId, string $field): string
    {
        if (!is_string($stored) || $stored === '') {
            throw new TwoFactorException('Stored two-factor secret is corrupted.');
        }

        if ($this->decrypt === null) {
            throw new TwoFactorException(
                'Two-factor secret decryption is not configured; pass encrypt and decrypt callbacks backed by the application key.',
            );
        }

        try {
            $plaintext = ($this->decrypt)($stored, self::aad($userId, $field));
        } catch (Throwable $error) {
            throw new TwoFactorException(
                'Stored two-factor secret cannot be decrypted; it is corrupted or was encrypted with another key. Legacy base64 secrets must be re-enrolled.',
                0,
                $error,
            );
        }

        if ($plaintext === '') {
            throw new TwoFactorException('Stored two-factor secret is corrupted.');
        }

        return $plaintext;
    }
}
