<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final class TlsSignature
{
    /** @var array<int, array{algorithm: string|int, padding: int, saltLength: int}> */
    private static array $cache = [];

    /**
     * @return array{algorithm: string|int, padding: int, saltLength: int}
     */
    public static function parameters(int $scheme): array
    {
        if (isset(self::$cache[$scheme])) {
            return self::$cache[$scheme];
        }

        return self::$cache[$scheme] = match ($scheme) {
            CertificateVerify::ECDSA_SECP256R1_SHA256 => [
                'algorithm' => 'sha256', 'padding' => 0, 'saltLength' => 0,
            ],
            CertificateVerify::ECDSA_SECP384R1_SHA384 => [
                'algorithm' => 'sha384', 'padding' => 0, 'saltLength' => 0,
            ],
            CertificateVerify::ED25519 => [
                'algorithm' => 0, 'padding' => 0, 'saltLength' => 0,
            ],
            CertificateVerify::RSA_PSS_RSAE_SHA256,
            CertificateVerify::RSA_PSS_PSS_SHA256 => [
                'algorithm' => 'sha256',
                'padding' => \OPENSSL_PKCS1_PSS_PADDING,
                'saltLength' => \OPENSSL_RSA_PSS_SALTLEN_DIGEST,
            ],
            CertificateVerify::RSA_PSS_RSAE_SHA384,
            CertificateVerify::RSA_PSS_PSS_SHA384 => [
                'algorithm' => 'sha384',
                'padding' => \OPENSSL_PKCS1_PSS_PADDING,
                'saltLength' => \OPENSSL_RSA_PSS_SALTLEN_DIGEST,
            ],
            default => throw new QuicException(\sprintf(
                'Unsupported TLS 1.3 signature scheme: 0x%04x (supported: ECDSA P-256/P-384, Ed25519, RSA-PSS)',
                $scheme,
            )),
        };
    }

    /**
     * @return list<int>
     */
    public static function supportedSchemes(): array
    {
        return [
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            CertificateVerify::ECDSA_SECP384R1_SHA384,
            CertificateVerify::ED25519,
            CertificateVerify::RSA_PSS_RSAE_SHA256,
            CertificateVerify::RSA_PSS_RSAE_SHA384,
            CertificateVerify::RSA_PSS_PSS_SHA256,
            CertificateVerify::RSA_PSS_PSS_SHA384,
        ];
    }

    public static function opensslAlgorithm(int $scheme): string|int
    {
        return self::parameters($scheme)['algorithm'];
    }
}
