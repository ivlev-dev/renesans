<?php

declare(strict_types=1);

namespace Renesans\Runtime\Tests\Support;

final class CertificateFactory
{
    public function __construct(private readonly string $directory)
    {
    }

    /**
     * @return array{cert: string, key: string, certPem: string, keyPem: string}
     */
    public function create(string $commonName): array
    {
        $key = \openssl_pkey_new([
            'private_key_type' => \OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);

        if ($key === false) {
            throw new \RuntimeException('Unable to generate private key');
        }

        $csr = \openssl_csr_new(['commonName' => $commonName], $key, ['digest_alg' => 'sha256']);

        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('Unable to generate CSR');
        }

        $certificate = \openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);

        if ($certificate === false) {
            throw new \RuntimeException('Unable to sign certificate');
        }

        $certPem = '';
        $keyPem = '';

        if (!\openssl_x509_export($certificate, $certPem)) {
            throw new \RuntimeException('Unable to export certificate');
        }

        if (!\openssl_pkey_export($key, $keyPem)) {
            throw new \RuntimeException('Unable to export key');
        }

        $base = $this->directory . '/tls-' . \bin2hex(\random_bytes(4));
        $certPath = $base . '.crt';
        $keyPath = $base . '.key';
        \file_put_contents($certPath, $certPem);
        \file_put_contents($keyPath, $keyPem);

        return ['cert' => $certPath, 'key' => $keyPath, 'certPem' => $certPem, 'keyPem' => $keyPem];
    }
}
