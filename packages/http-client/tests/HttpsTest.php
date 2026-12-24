<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Client\Exception\HttpClientException;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;

final class HttpsTest extends HttpClientTestCase
{
    private mixed $tlsProcess = null;

    /** @var array<int, resource> */
    private array $tlsPipes = [];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tlsPipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }

        $this->tlsPipes = [];

        if (is_resource($this->tlsProcess)) {
            @proc_terminate($this->tlsProcess);
            @proc_close($this->tlsProcess);
        }

        $this->tlsProcess = null;

        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        $this->tempFiles = [];
        parent::tearDown();
    }

    #[Test]
    public function acceptsSelfSignedCertificateWhenAllowed(): void
    {
        [$certFile, $keyFile] = $this->createSelfSignedCertificate();
        $port = $this->startTlsServer($certFile, $keyFile);

        $client = $this->createClient(new HttpClientOptions(
            connectTimeout: 2.0,
            requestTimeout: 3.0,
            verifyPeer: false,
            verifyPeerName: false,
            allowSelfSigned: true,
        ));
        $response = $client->sendRequest(new Request('GET', 'https://127.0.0.1:' . $port . '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('tls-ok', (string) $response->getBody());
    }

    #[Test]
    public function rejectsSelfSignedCertificateByDefault(): void
    {
        [$certFile, $keyFile] = $this->createSelfSignedCertificate();
        $port = $this->startTlsServer($certFile, $keyFile);

        $client = $this->createClient(new HttpClientOptions(
            connectTimeout: 2.0,
            requestTimeout: 3.0,
        ));
        $request = new Request('GET', 'https://127.0.0.1:' . $port . '/');

        try {
            $client->sendRequest($request);
            self::fail('Expected TLS verification failure');
        } catch (HttpClientException $error) {
            self::assertInstanceOf(NetworkException::class, $error);
        }
    }

    #[Test]
    public function acceptsCertificateFromCaFileWhenPeerNameChecksDisabled(): void
    {
        [$certFile, $keyFile] = $this->createSelfSignedCertificate();
        $port = $this->startTlsServer($certFile, $keyFile);

        $client = $this->createClient(new HttpClientOptions(
            connectTimeout: 2.0,
            requestTimeout: 3.0,
            verifyPeer: true,
            verifyPeerName: false,
            allowSelfSigned: false,
            caFile: $certFile,
        ));
        $response = $client->sendRequest(new Request('GET', 'https://127.0.0.1:' . $port . '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('tls-ok', (string) $response->getBody());
    }

    #[Test]
    public function acceptsTls12Connection(): void
    {
        [$certFile, $keyFile] = $this->createSelfSignedCertificate();
        $port = $this->startTlsServer($certFile, $keyFile, '1.2');

        $client = $this->createClient(new HttpClientOptions(
            connectTimeout: 2.0,
            requestTimeout: 3.0,
            verifyPeer: false,
            verifyPeerName: false,
            allowSelfSigned: true,
            http2: false,
        ));
        $response = $client->sendRequest(new Request('GET', 'https://127.0.0.1:' . $port . '/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('tls-ok', (string) $response->getBody());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function legacyTlsVersions(): array
    {
        return [
            'TLS 1.0' => ['1.0'],
            'TLS 1.1' => ['1.1'],
        ];
    }

    #[Test]
    #[DataProvider('legacyTlsVersions')]
    public function rejectsLegacyTlsVersions(string $version): void
    {
        [$certFile, $keyFile] = $this->createSelfSignedCertificate();
        $port = $this->startTlsServer($certFile, $keyFile, $version);

        $client = $this->createClient(new HttpClientOptions(
            connectTimeout: 2.0,
            requestTimeout: 3.0,
            verifyPeer: false,
            verifyPeerName: false,
            allowSelfSigned: true,
            http2: false,
        ));

        try {
            $client->sendRequest(new Request('GET', 'https://127.0.0.1:' . $port . '/'));
            self::fail('Expected TLS handshake failure');
        } catch (HttpClientException $error) {
            self::assertInstanceOf(NetworkException::class, $error);
        }
    }

    /**
     * @return array{string, string}
     */
    private function createSelfSignedCertificate(): array
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($key === false) {
            self::fail('Failed to generate private key');
        }

        $csr = openssl_csr_new(
            ['commonName' => '127.0.0.1'],
            $key,
            ['digest_alg' => 'sha256'],
        );

        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            self::fail('Failed to generate CSR');
        }

        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);

        if ($certificate === false) {
            self::fail('Failed to sign certificate');
        }

        $certPem = '';
        $keyPem = '';

        if (!openssl_x509_export($certificate, $certPem) || !openssl_pkey_export($key, $keyPem)) {
            self::fail('Failed to export certificate or key');
        }

        $base = sys_get_temp_dir() . '/renesans-https-' . bin2hex(random_bytes(8));
        $certFile = $base . '.crt';
        $keyFile = $base . '.key';

        if (file_put_contents($certFile, $certPem) === false || file_put_contents($keyFile, $keyPem) === false) {
            self::fail('Failed to write certificate files');
        }

        $this->tempFiles[] = $certFile;
        $this->tempFiles[] = $keyFile;

        return [$certFile, $keyFile];
    }

    private function startTlsServer(string $certFile, string $keyFile, ?string $version = null): int
    {
        $script = $version === null
            ? __DIR__ . '/Fixtures/tls_server.php'
            : __DIR__ . '/Fixtures/tls_versioned_server.php';
        $command = $version === null
            ? [PHP_BINARY, $script, $certFile, $keyFile]
            : [PHP_BINARY, $script, $certFile, $keyFile, $version];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            self::fail('Failed to start TLS server process');
        }

        $this->tlsProcess = $process;
        $this->tlsPipes = $pipes;

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $deadline = hrtime(true) + 5_000_000_000;
        $stdout = '';
        $stderr = '';

        while (hrtime(true) < $deadline) {
            $chunk = @fread($pipes[1], 4096);

            if (is_string($chunk) && $chunk !== '') {
                $stdout .= $chunk;

                if (str_contains($stdout, "\n")) {
                    $line = strtok($stdout, "\n");
                    $address = trim($line);
                    $colon = strrpos($address, ':');

                    if ($colon === false) {
                        self::fail('Unexpected TLS server address: ' . $address);
                    }

                    return (int) substr($address, $colon + 1);
                }
            }

            $errorChunk = @fread($pipes[2], 4096);

            if (is_string($errorChunk) && $errorChunk !== '') {
                $stderr .= $errorChunk;
            }

            usleep(10_000);
        }

        self::fail('TLS server did not start: ' . trim($stderr));
    }
}
