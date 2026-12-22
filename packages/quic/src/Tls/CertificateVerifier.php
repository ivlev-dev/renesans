<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use Renesans\Quic\QuicException;

final class CertificateVerifier
{
    public static function verify(
        CertificateMessage $certificate,
        CertificateVerify $verify,
        string $transcriptHash,
        bool $server = true,
    ): bool {
        if ($certificate->entries === []) {
            throw new QuicException('Certificate message has no entries');
        }

        $pem = X509::pemFromDer($certificate->entries[0]->certificate);
        $publicKey = @\openssl_pkey_get_public($pem);

        if ($publicKey === false) {
            throw new QuicException('Failed to load leaf certificate public key');
        }

        $result = @\openssl_verify(
            CertificateVerify::signingContent($transcriptHash, $server),
            $verify->signature,
            $publicKey,
            TlsSignature::opensslAlgorithm($verify->signatureScheme),
        );

        if ($result === -1) {
            while (\openssl_error_string() !== false) {
            }

            return false;
        }

        return $result === 1;
    }
}
