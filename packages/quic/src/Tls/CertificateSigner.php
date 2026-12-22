<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;

final class CertificateSigner
{
    public static function sign(
        string $transcriptHash,
        OpenSSLAsymmetricKey|string $privateKey,
        int $signatureScheme,
        bool $server = true,
    ): CertificateVerify {
        $key = $privateKey instanceof OpenSSLAsymmetricKey
            ? $privateKey
            : @\openssl_pkey_get_private($privateKey);

        if ($key === false) {
            throw new QuicException('Failed to load TLS signing key');
        }

        $parameters = TlsSignature::parameters($signatureScheme);
        $signature = '';
        $content = CertificateVerify::signingContent($transcriptHash, $server);

        if ($parameters['padding'] === 0) {
            $signed = @\openssl_sign($content, $signature, $key, $parameters['algorithm']);
        } else {
            $signed = @\openssl_sign(
                $content,
                $signature,
                $key,
                $parameters['algorithm'],
                $parameters['padding'],
                $parameters['saltLength'],
            );
        }

        if (!$signed) {
            throw new QuicException('Failed to sign TLS CertificateVerify');
        }

        return new CertificateVerify($signatureScheme, $signature);
    }
}
