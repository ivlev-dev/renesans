<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final class TlsSignature
{
    public static function opensslAlgorithm(int $scheme): string|int
    {
        return match ($scheme) {
            CertificateVerify::ECDSA_SECP256R1_SHA256 => 'sha256',
            CertificateVerify::ECDSA_SECP384R1_SHA384 => 'sha384',
            CertificateVerify::ED25519 => 0,
            default => throw new QuicException(\sprintf(
                'Unsupported TLS 1.3 signature scheme: 0x%04x (supported: ECDSA P-256/P-384, Ed25519)',
                $scheme,
            )),
        };
    }
}
