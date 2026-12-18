<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

enum TotpAlgorithm: string
{
    case Sha1 = 'sha1';
    case Sha256 = 'sha256';
    case Sha512 = 'sha512';

    public function hmacAlgorithm(): string
    {
        return $this->value;
    }

    public function uriName(): string
    {
        return match ($this) {
            self::Sha1 => 'SHA1',
            self::Sha256 => 'SHA256',
            self::Sha512 => 'SHA512',
        };
    }
}
