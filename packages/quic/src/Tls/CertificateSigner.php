<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;

final class CertificateSigner
{
    private const int KEY_CACHE_LIMIT = 16;

    /** @var array<string, OpenSSLAsymmetricKey> */
    private static array $keyCache = [];

    public static function sign(
        string $transcriptHash,
        OpenSSLAsymmetricKey|string $privateKey,
        int $signatureScheme,
        bool $server = true,
    ): CertificateVerify {
        if ($privateKey instanceof OpenSSLAsymmetricKey) {
            $key = $privateKey;
        } else {
            $cacheKey = \hash('sha256', $privateKey);
            $key = self::$keyCache[$cacheKey] ?? null;

            if ($key === null) {
                // Invalid key/certificate material is expected input; failure is reported via false.
                $parsed = @\openssl_pkey_get_private($privateKey);

                if ($parsed === false) {
                    throw new QuicException('Failed to load TLS signing key');
                }

                if (\count(self::$keyCache) >= self::KEY_CACHE_LIMIT) {
                    self::$keyCache = [];
                }

                self::$keyCache[$cacheKey] = $parsed;
                $key = $parsed;
            }
        }

        $parameters = TlsSignature::parameters($signatureScheme);
        $signature = '';
        $content = CertificateVerify::signingContent($transcriptHash, $server);

        if ($parameters['padding'] === 0) {
            // Invalid key/certificate material is expected input; failure is reported via false.
            $signed = @\openssl_sign($content, $signature, $key, $parameters['algorithm']);
        } else {
            // Invalid key/certificate material is expected input; failure is reported via false.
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
