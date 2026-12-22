<?php

declare(strict_types=1);

namespace Renesans\Http\Tests\Support;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Exception\TimeoutException;
use Renesans\EventLoop\Loop;

use function Renesans\Coroutine\awaitReadable;

final class TlsTestHelper
{
    private readonly string $directory;

    private int $counter = 0;

    public function __construct()
    {
        $directory = \sys_get_temp_dir() . '/renesans-http-tls-' . \bin2hex(\random_bytes(8));

        if (!@\mkdir($directory, 0700, true) && !\is_dir($directory)) {
            throw new \RuntimeException('Unable to create TLS test directory');
        }

        $this->directory = $directory;
    }

    /**
     * @return array{cert: string, key: string, combined: string}
     */
    public function createCertificate(string $commonName = 'localhost'): array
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
            throw new \RuntimeException('Unable to generate certificate signing request');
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
            throw new \RuntimeException('Unable to export private key');
        }

        $base = $this->directory . '/cert-' . (++$this->counter);
        $certPath = $base . '.crt';
        $keyPath = $base . '.key';
        $combinedPath = $base . '.pem';

        \file_put_contents($certPath, $certPem);
        \file_put_contents($keyPath, $keyPem);
        \file_put_contents($combinedPath, $certPem . $keyPem);

        return [
            'cert' => $certPath,
            'key' => $keyPath,
            'combined' => $combinedPath,
        ];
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

        @\rmdir($this->directory);
    }

    public static function connectTls(
        string $address,
        string $alpnProtocols = '',
        bool $verifyPeer = false,
        ?string $cafile = null,
    ): mixed {
        $ssl = [
            'verify_peer' => $verifyPeer,
            'verify_peer_name' => $verifyPeer,
            'allow_self_signed' => !$verifyPeer,
        ];

        if ($alpnProtocols !== '') {
            $ssl['alpn_protocols'] = $alpnProtocols;
        }

        if ($cafile !== null) {
            $ssl['cafile'] = $cafile;
        }

        $context = \stream_context_create(['ssl' => $ssl]);
        $errno = 0;
        $errstr = '';
        $stream = @\stream_socket_client(
            'tcp://' . $address,
            $errno,
            $errstr,
            1.0,
            \STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($stream === false) {
            throw new \RuntimeException(\sprintf('Unable to connect to %s: [%d] %s', $address, $errno, $errstr));
        }

        \stream_set_blocking($stream, false);

        if (!self::enableClientCrypto($stream)) {
            @\fclose($stream);

            throw new \RuntimeException('TLS client handshake failed');
        }

        return $stream;
    }

    public static function enableClientCrypto(mixed $stream, float $timeout = 2.0): bool
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (true) {
            $result = @\stream_socket_enable_crypto($stream, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT);

            if ($result === true) {
                return true;
            }

            if ($result === false) {
                return false;
            }

            $remaining = ($deadline - \hrtime(true)) / 1_000_000_000;

            if ($remaining <= 0.0) {
                return false;
            }

            $source = new CancellationSource();
            $timer = Loop::get()->delay($remaining, static function () use ($source): void {
                if (!$source->isCancelled()) {
                    $source->cancel(new TimeoutException('TLS client handshake timed out'));
                }
            });

            try {
                awaitReadable($stream, $source->getToken());
            } catch (OperationCancelledException) {
                return false;
            } finally {
                $timer->cancel();
            }
        }
    }
}
