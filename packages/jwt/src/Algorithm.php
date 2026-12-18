<?php

declare(strict_types=1);

namespace Renesans\Jwt;

enum Algorithm: string
{
    case HS256 = 'HS256';
    case HS384 = 'HS384';
    case HS512 = 'HS512';
    case RS256 = 'RS256';
    case RS384 = 'RS384';
    case RS512 = 'RS512';
    case ES256 = 'ES256';
    case ES384 = 'ES384';
    case ES512 = 'ES512';
    case EdDSA = 'EdDSA';

    public function isHmac(): bool
    {
        return $this === self::HS256 || $this === self::HS384 || $this === self::HS512;
    }

    public function isRsa(): bool
    {
        return $this === self::RS256 || $this === self::RS384 || $this === self::RS512;
    }

    public function isEcdsa(): bool
    {
        return $this === self::ES256 || $this === self::ES384 || $this === self::ES512;
    }

    public function isEdDsa(): bool
    {
        return $this === self::EdDSA;
    }

    public function isAsymmetric(): bool
    {
        return !$this->isHmac();
    }

    public function opensslAlgorithm(): ?int
    {
        return match ($this) {
            self::RS256, self::ES256 => OPENSSL_ALGO_SHA256,
            self::RS384, self::ES384 => OPENSSL_ALGO_SHA384,
            self::RS512, self::ES512 => OPENSSL_ALGO_SHA512,
            default => null,
        };
    }

    public function hashAlgorithm(): string
    {
        return match ($this) {
            self::HS256, self::RS256, self::ES256 => 'sha256',
            self::HS384, self::RS384, self::ES384 => 'sha384',
            self::HS512, self::RS512, self::ES512, self::EdDSA => 'sha512',
        };
    }

    public function keyType(): string
    {
        if ($this->isHmac()) {
            return 'oct';
        }

        if ($this->isRsa()) {
            return 'RSA';
        }

        if ($this->isEcdsa()) {
            return 'EC';
        }

        return 'OKP';
    }

    public function ecdsaSignatureLength(): ?int
    {
        return match ($this) {
            self::ES256 => 64,
            self::ES384 => 96,
            self::ES512 => 132,
            default => null,
        };
    }

    public function ecdsaPartLength(): ?int
    {
        $length = $this->ecdsaSignatureLength();

        return $length === null ? null : intdiv($length, 2);
    }

    public function curve(): ?string
    {
        return match ($this) {
            self::ES256 => 'P-256',
            self::ES384 => 'P-384',
            self::ES512 => 'P-521',
            default => null,
        };
    }

    public function opensslCurve(): ?string
    {
        return match ($this) {
            self::ES256 => 'prime256v1',
            self::ES384 => 'secp384r1',
            self::ES512 => 'secp521r1',
            default => null,
        };
    }
}
