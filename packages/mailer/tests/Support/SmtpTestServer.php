<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests\Support;

use RuntimeException;

final class SmtpTestServer
{
    private readonly string $directory;

    private readonly string $transcriptPath;

    /**
     * @var resource|null
     */
    private mixed $process = null;

    /**
     * @var array<int, resource>
     */
    private array $pipes = [];

    public readonly int $port;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $directory = sys_get_temp_dir() . '/renesans-mailer-' . bin2hex(random_bytes(8));

        if (!@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create mailer test directory');
        }

        $this->directory = $directory;
        $this->transcriptPath = $directory . '/transcript.jsonl';

        $mode = isset($config['mode']) && is_string($config['mode']) ? $config['mode'] : 'plain';

        if (($mode === 'starttls' || $mode === 'tls') && (!isset($config['cert']) || !isset($config['key']))) {
            $certificate = $this->createCertificate();
            $config['cert'] = $certificate['cert'];
            $config['key'] = $certificate['key'];
        }

        $config['transcript'] = $this->transcriptPath;

        $fixture = __DIR__ . '/../Fixtures/smtp_server.php';
        $command = [PHP_BINARY, $fixture, json_encode($config, JSON_THROW_ON_ERROR)];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);

        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start SMTP test server');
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
            $stderr = '';

            if (isset($this->pipes[2]) && is_resource($this->pipes[2])) {
                $stderr = (string) stream_get_contents($this->pipes[2]);
            }

            $this->stop();

            throw new RuntimeException('SMTP test server failed to start: ' . $stderr);
        }

        $this->port = (int) trim($portLine);
    }

    /**
     * @return array{cert: string, key: string}
     */
    private function createCertificate(string $commonName = 'localhost'): array
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);

        if ($key === false) {
            throw new RuntimeException('Unable to generate private key');
        }

        $csr = openssl_csr_new(['commonName' => $commonName], $key, ['digest_alg' => 'sha256']);

        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('Unable to generate certificate request');
        }

        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);

        if ($certificate === false) {
            throw new RuntimeException('Unable to sign certificate');
        }

        $certPem = '';
        $keyPem = '';

        if (!openssl_x509_export($certificate, $certPem) || !openssl_pkey_export($key, $keyPem)) {
            throw new RuntimeException('Unable to export certificate');
        }

        $certPath = $this->directory . '/server.crt';
        $keyPath = $this->directory . '/server.key';
        file_put_contents($certPath, $certPem);
        file_put_contents($keyPath, $keyPem);

        return ['cert' => $certPath, 'key' => $keyPath];
    }

    public function certPath(): string
    {
        return $this->directory . '/server.crt';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function transcript(): array
    {
        if (!is_file($this->transcriptPath)) {
            return [];
        }

        $lines = file($this->transcriptPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            return [];
        }

        $entries = [];

        foreach ($lines as $line) {
            $decoded = json_decode($line, true);

            if (is_array($decoded)) {
                $entries[] = $decoded;
            }
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    public function commands(): array
    {
        $commands = [];

        foreach ($this->transcript() as $entry) {
            if (($entry['type'] ?? null) === 'command' && is_string($entry['line'] ?? null)) {
                $commands[] = $entry['line'];
            }
        }

        return $commands;
    }

    public function data(): ?string
    {
        $data = null;

        foreach ($this->transcript() as $entry) {
            if (($entry['type'] ?? null) === 'data' && is_string($entry['content'] ?? null)) {
                $data = $entry['content'];
            }
        }

        return $data;
    }

    public function stop(): void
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
    }

    public function cleanup(): void
    {
        $this->stop();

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
}
