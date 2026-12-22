<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests\Support;

use RuntimeException;

final class TlsWebSocketServer
{
    private readonly string $directory;

    /**
     * @var resource|null
     */
    private mixed $process = null;

    /**
     * @var array<int, resource>
     */
    private array $pipes = [];

    public readonly int $port;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir() . '/renesans-ws-tls-' . bin2hex(random_bytes(8));

        if (!@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Unable to create WebSocket TLS test directory');
        }

        $this->createCertificate();
        $config = json_encode([
            'cert' => $this->directory . '/server.crt',
            'key' => $this->directory . '/server.key',
        ], JSON_THROW_ON_ERROR);

        $fixture = __DIR__ . '/../Fixtures/tls_ws_server.php';
        $command = [PHP_BINARY, $fixture, $config];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);

        if (!is_resource($process)) {
            $this->cleanup();
            throw new RuntimeException('Unable to start TLS WebSocket test server');
        }

        $this->process = $process;
        $this->pipes = $pipes;

        if (isset($this->pipes[0]) && is_resource($this->pipes[0])) {
            fclose($this->pipes[0]);
            unset($this->pipes[0]);
        }

        stream_set_blocking($this->pipes[1], false);
        stream_set_blocking($this->pipes[2], false);

        $output = '';
        $deadline = microtime(true) + 5.0;

        while (microtime(true) < $deadline && !str_contains($output, "\n")) {
            $read = [$this->pipes[1]];
            $write = null;
            $except = null;
            $selected = @stream_select($read, $write, $except, 0, 100_000);

            if ($selected === false) {
                break;
            }

            if ($selected > 0) {
                $chunk = fread($this->pipes[1], 1024);

                if (is_string($chunk) && $chunk !== '') {
                    $output .= $chunk;
                } elseif (feof($this->pipes[1])) {
                    break;
                }
            }
        }

        $portLine = strtok($output, "\n");

        if ($portLine === false || !ctype_digit(trim($portLine))) {
            $stderr = isset($this->pipes[2]) && is_resource($this->pipes[2])
                ? (string) stream_get_contents($this->pipes[2])
                : '';
            $this->cleanup();

            throw new RuntimeException('TLS WebSocket test server failed to start: ' . $stderr);
        }

        $this->port = (int) trim($portLine);
    }

    public function certPath(): string
    {
        return $this->directory . '/server.crt';
    }

    public function cleanup(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }

        $this->pipes = [];

        if (is_resource($this->process)) {
            @proc_terminate($this->process);
            @proc_close($this->process);
        }

        $this->process = null;

        if (is_dir($this->directory)) {
            $files = glob($this->directory . '/*');

            if (is_array($files)) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }

            @rmdir($this->directory);
        }
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    private function createCertificate(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);

        if ($key === false) {
            throw new RuntimeException('Unable to generate TLS private key');
        }

        $csr = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);

        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('Unable to generate TLS certificate request');
        }

        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);

        if ($certificate === false) {
            throw new RuntimeException('Unable to sign TLS certificate');
        }

        $certPem = '';
        $keyPem = '';

        if (!openssl_x509_export($certificate, $certPem) || !openssl_pkey_export($key, $keyPem)) {
            throw new RuntimeException('Unable to export TLS certificate');
        }

        file_put_contents($this->directory . '/server.crt', $certPem);
        file_put_contents($this->directory . '/server.key', $keyPem);
    }
}
