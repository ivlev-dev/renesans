<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Internal;

use Renesans\WebAuthn\CborDecoder;
use Renesans\WebAuthn\CborException;
use Renesans\WebAuthn\InvalidAuthenticatorDataException;

final readonly class AuthenticatorData
{
    private const FLAG_UP = 0x01;

    private const FLAG_UV = 0x04;

    private const FLAG_BE = 0x08;

    private const FLAG_BS = 0x10;

    private const FLAG_AT = 0x40;

    private const FLAG_ED = 0x80;

    /**
     * @param array<int|string, mixed>|null $extensions
     */
    private function __construct(
        public string $raw,
        public string $rpIdHash,
        public int $flags,
        public int $signCount,
        public ?string $aaguid,
        public ?string $credentialId,
        public ?string $coseKeyBytes,
        public ?array $extensions,
    ) {
    }

    public static function parseRegistration(string $raw, CborDecoder $decoder): self
    {
        $length = strlen($raw);

        if ($length < 37) {
            throw new InvalidAuthenticatorDataException('Authenticator data is shorter than 37 bytes.');
        }

        $flags = ord($raw[32]);

        if (($flags & self::FLAG_AT) === 0) {
            throw new InvalidAuthenticatorDataException('Registration authenticatorData does not contain attested credential data.');
        }

        $offset = 37;

        if ($length < $offset + 18) {
            throw new InvalidAuthenticatorDataException('Registration authenticatorData is truncated before the credential public key.');
        }

        $aaguid = substr($raw, $offset, 16);
        $offset += 16;
        $lengthParts = unpack('nlength', $raw, $offset);
        $credentialIdLength = $lengthParts === false ? 0 : (int) $lengthParts['length'];
        $offset += 2;

        if ($credentialIdLength < 1 || $credentialIdLength > 1023) {
            throw new InvalidAuthenticatorDataException('Credential ID length is outside the allowed range.');
        }

        if ($credentialIdLength > $length - $offset) {
            throw new InvalidAuthenticatorDataException('Registration authenticatorData is truncated inside the credential ID.');
        }

        $credentialId = substr($raw, $offset, $credentialIdLength);
        $offset += $credentialIdLength;
        $coseKeyStart = $offset;

        if ($offset >= $length) {
            throw new InvalidAuthenticatorDataException('Registration authenticatorData is missing the credential public key.');
        }

        try {
            $decoded = $decoder->decodeAt($raw, $offset);
        } catch (CborException $exception) {
            throw new InvalidAuthenticatorDataException('Credential public key is not valid CBOR: ' . $exception->getMessage(), 0, $exception);
        }

        $coseKey = $decoded['value'];
        $offset = $decoded['offset'];

        if (!is_array($coseKey) || ($coseKey !== [] && array_is_list($coseKey))) {
            throw new InvalidAuthenticatorDataException('Credential public key must be a CBOR map.');
        }

        $coseKeyBytes = substr($raw, $coseKeyStart, $offset - $coseKeyStart);
        $extensions = self::decodeExtensions($raw, $offset, $decoder, ($flags & self::FLAG_ED) !== 0);
        $signCountParts = unpack('Nvalue', $raw, 33);

        return new self(
            $raw,
            substr($raw, 0, 32),
            $flags,
            $signCountParts === false ? 0 : (int) $signCountParts['value'],
            $aaguid,
            $credentialId,
            $coseKeyBytes,
            $extensions,
        );
    }

    public static function parseAuthentication(string $raw, CborDecoder $decoder): self
    {
        if (strlen($raw) < 37) {
            throw new InvalidAuthenticatorDataException('Authenticator data is shorter than 37 bytes.');
        }

        $flags = ord($raw[32]);

        if (($flags & self::FLAG_AT) !== 0) {
            throw new InvalidAuthenticatorDataException('Authentication authenticatorData must not contain attested credential data.');
        }

        $extensions = self::decodeExtensions($raw, 37, $decoder, ($flags & self::FLAG_ED) !== 0);
        $signCountParts = unpack('Nvalue', $raw, 33);

        return new self(
            $raw,
            substr($raw, 0, 32),
            $flags,
            $signCountParts === false ? 0 : (int) $signCountParts['value'],
            null,
            null,
            null,
            $extensions,
        );
    }

    /**
     * @return array<int|string, mixed>|null
     */
    private static function decodeExtensions(string $raw, int $offset, CborDecoder $decoder, bool $present): ?array
    {
        $length = strlen($raw);

        if (!$present) {
            if ($offset !== $length) {
                throw new InvalidAuthenticatorDataException('Authenticator data contains trailing bytes without the ED flag.');
            }

            return null;
        }

        if ($offset >= $length) {
            throw new InvalidAuthenticatorDataException('Authenticator data has the ED flag but no extensions.');
        }

        try {
            $decoded = $decoder->decodeAt($raw, $offset);
        } catch (CborException $exception) {
            throw new InvalidAuthenticatorDataException('Authenticator extensions are not valid CBOR: ' . $exception->getMessage(), 0, $exception);
        }

        $value = $decoded['value'];

        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new InvalidAuthenticatorDataException('Authenticator extensions must be a CBOR map.');
        }

        if ($decoded['offset'] !== $length) {
            throw new InvalidAuthenticatorDataException('Authenticator data contains trailing bytes after extensions.');
        }

        return $value;
    }

    public function userPresent(): bool
    {
        return ($this->flags & self::FLAG_UP) !== 0;
    }

    public function userVerified(): bool
    {
        return ($this->flags & self::FLAG_UV) !== 0;
    }

    public function backupEligible(): bool
    {
        return ($this->flags & self::FLAG_BE) !== 0;
    }

    public function backupState(): bool
    {
        return ($this->flags & self::FLAG_BS) !== 0;
    }
}
