<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class TlsFixture
{
    /** @var list<string> */
    private static array $files = [];

    /**
     * @return array{cert:string,key:string,dir:string}
     */
    public static function generate(): array
    {
        $dir = sys_get_temp_dir() . '/renesans-bench-tls-' . bin2hex(random_bytes(6));

        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Failed to create TLS fixture directory');
        }

        $config = $dir . '/openssl.cnf';
        $certPath = $dir . '/cert.pem';
        $keyPath = $dir . '/key.pem';
        $configContents = "[req]\ndistinguished_name=dn\nx509_extensions=ext\nprompt=no\n[dn]\nCN=localhost\n[ext]\nsubjectAltName=DNS:localhost,IP:127.0.0.1\nbasicConstraints=CA:TRUE\nkeyUsage=digitalSignature,keyEncipherment,keyCertSign\nextendedKeyUsage=serverAuth\n";

        if (file_put_contents($config, $configContents) === false) {
            throw new \RuntimeException('Failed to write TLS fixture config');
        }

        $key = @openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
            'config' => $config,
        ]);

        if ($key === false) {
            throw new \RuntimeException('Failed to create TLS fixture key');
        }

        $csr = @openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256', 'config' => $config]);

        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('Failed to create TLS fixture CSR');
        }

        $cert = @openssl_csr_sign($csr, null, $key, 2, ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'ext'], 1);

        if ($cert === false) {
            throw new \RuntimeException('Failed to sign TLS fixture certificate');
        }

        $certPem = '';
        $keyPem = '';

        if (!openssl_x509_export($cert, $certPem) || !openssl_pkey_export($key, $keyPem)) {
            throw new \RuntimeException('Failed to export TLS fixture certificate');
        }

        if (file_put_contents($certPath, $certPem) === false || file_put_contents($keyPath, $keyPem) === false) {
            throw new \RuntimeException('Failed to write TLS fixture files');
        }

        @unlink($config);
        self::$files[] = $certPath;
        self::$files[] = $keyPath;
        self::$files[] = $dir;

        return ['cert' => $certPath, 'key' => $keyPath, 'dir' => $dir];
    }

    /**
     * @param array<string, mixed> $fixture
     */
    public static function cleanup(array $fixture): void
    {
        foreach (['cert', 'key'] as $key) {
            if (isset($fixture[$key]) && is_string($fixture[$key])) {
                @unlink($fixture[$key]);
            }
        }

        if (isset($fixture['dir']) && is_string($fixture['dir'])) {
            @rmdir($fixture['dir']);
        }
    }

    public static function cleanupAll(): void
    {
        foreach (self::$files as $file) {
            if (is_file($file)) {
                @unlink($file);
            } elseif (is_dir($file)) {
                @rmdir($file);
            }
        }

        self::$files = [];
    }
}
