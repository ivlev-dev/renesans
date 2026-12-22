<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;

final class CertificateVerifier
{
    private const int PUBLIC_KEY_CACHE_LIMIT = 64;

    /** @var array<string, OpenSSLAsymmetricKey> */
    private static array $publicKeyCache = [];

    public static function verify(
        CertificateMessage $certificate,
        CertificateVerify $verify,
        string $transcriptHash,
        bool $server = true,
    ): bool {
        if ($certificate->entries === []) {
            throw new QuicException('Certificate message has no entries');
        }

        $publicKey = self::publicKeyForCertificate($certificate->entries[0]->certificate);
        $parameters = TlsSignature::parameters($verify->signatureScheme);
        $content = CertificateVerify::signingContent($transcriptHash, $server);

        if ($parameters['padding'] === 0) {
            $result = @\openssl_verify($content, $verify->signature, $publicKey, $parameters['algorithm']);
        } else {
            $result = @\openssl_verify(
                $content,
                $verify->signature,
                $publicKey,
                $parameters['algorithm'],
                $parameters['padding'],
                $parameters['saltLength'],
            );
        }

        if ($result === -1) {
            while (\openssl_error_string() !== false) {
            }

            return false;
        }

        return $result === 1;
    }

    private static function publicKeyForCertificate(string $der): OpenSSLAsymmetricKey
    {
        $cacheKey = \hash('sha256', $der);

        if (isset(self::$publicKeyCache[$cacheKey])) {
            return self::$publicKeyCache[$cacheKey];
        }

        $pem = X509::pemFromDer($der);
        $publicKey = @\openssl_pkey_get_public($pem);

        if ($publicKey === false) {
            throw new QuicException('Failed to load leaf certificate public key');
        }

        if (\count(self::$publicKeyCache) >= self::PUBLIC_KEY_CACHE_LIMIT) {
            self::$publicKeyCache = [];
        }

        self::$publicKeyCache[$cacheKey] = $publicKey;

        return $publicKey;
    }
}
