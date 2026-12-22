<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests\Support;

use RuntimeException;

final class TlsCertificate
{
    private readonly string $directory;

    public readonly string $certPath;

    public readonly string $keyPath;

    public readonly string $combinedPath;

    public function __construct(string $dnsName = 'localhost', ?string $ipAddress = '127.0.0.1')
    {
        $this->directory = \sys_get_temp_dir() . '/renesans-mongo-tls-' . \bin2hex(\random_bytes(8));

        if (!@\mkdir($this->directory, 0700, true) && !\is_dir($this->directory)) {
            throw new RuntimeException('Unable to create MongoDB TLS test directory');
        }

        $san = 'DNS:' . $dnsName;

        if ($ipAddress !== null) {
            $san .= ',IP:' . $ipAddress;
        }

        $configPath = $this->directory . '/openssl.cnf';
        $config = <<<CNF
[ req ]
distinguished_name = req_dn
x509_extensions = v3_req
prompt = no
RANDFILE = {$this->directory}/.rnd

[ req_dn ]
CN = {$dnsName}

[ v3_req ]
subjectAltName = {$san}
basicConstraints = CA:FALSE
keyUsage = critical, digitalSignature, keyEncipherment
extendedKeyUsage = serverAuth
CNF;
        \file_put_contents($configPath, $config);

        $key = \openssl_pkey_new([
            'private_key_type' => \OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);

        if ($key === false) {
            $this->cleanup();
            throw new RuntimeException('Unable to generate TLS private key');
        }

        $csr = \openssl_csr_new(
            ['commonName' => $dnsName],
            $key,
            ['config' => $configPath, 'digest_alg' => 'sha256', 'req_extensions' => 'v3_req'],
        );

        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            $this->cleanup();
            throw new RuntimeException('Unable to generate TLS certificate request');
        }

        $certificate = \openssl_csr_sign(
            $csr,
            null,
            $key,
            1,
            ['config' => $configPath, 'digest_alg' => 'sha256', 'x509_extensions' => 'v3_req'],
        );

        if ($certificate === false) {
            $this->cleanup();
            throw new RuntimeException('Unable to sign TLS certificate');
        }

        $certPem = '';
        $keyPem = '';

        if (!\openssl_x509_export($certificate, $certPem) || !\openssl_pkey_export($key, $keyPem)) {
            $this->cleanup();
            throw new RuntimeException('Unable to export TLS certificate');
        }

        while (\openssl_error_string() !== false) {
        }

        $this->certPath = $this->directory . '/server.crt';
        $this->keyPath = $this->directory . '/server.key';
        $this->combinedPath = $this->directory . '/combined.pem';
        \file_put_contents($this->certPath, $certPem);
        \file_put_contents($this->keyPath, $keyPem);
        \file_put_contents($this->combinedPath, $certPem . $keyPem);
    }

    public function cleanup(): void
    {
        if (!\is_dir($this->directory)) {
            return;
        }

        $files = \glob($this->directory . '/*');

        if (\is_array($files)) {
            foreach ($files as $file) {
                if (\is_file($file)) {
                    @\unlink($file);
                }
            }
        }

        @\unlink($this->directory . '/.rnd');
        @\rmdir($this->directory);
    }

    public function __destruct()
    {
        $this->cleanup();
    }
}
