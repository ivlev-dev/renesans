<?php

declare(strict_types=1);

namespace Renesans\Runtime\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Runtime\Tests\Support\CertificateFactory;

final class RuntimeTlsReloadTest extends RuntimeTestCase
{
    #[Test]
    public function sigusr1ReloadsTlsCertificateWithoutDroppingExistingConnections(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $factory = new CertificateFactory($dir);
        $first = $factory->create('one');
        $second = $factory->create('two');
        $certPath = $dir . '/live.crt';
        $keyPath = $dir . '/live.key';
        \file_put_contents($certPath, $first['certPem']);
        \file_put_contents($keyPath, $first['keyPem']);

        $address = '127.0.0.1:' . $this->freePort();
        $command = \json_encode([\PHP_BINARY, $this->fixture('tls_http_worker.php'), $address, $certPath, $keyPath]);
        $this->assertIsString($command);
        $spawn = $this->spawnRuntime('command', $log, $command, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '2.0',
        ]);

        try {
            $existing = null;
            $initialCn = '';
            $this->waitUntil(function () use ($address, &$existing, &$initialCn): bool {
                try {
                    $cn = '';
                    $stream = $this->connectTls($address, $cn);

                    if ($cn !== 'one') {
                        @\fclose($stream);

                        return false;
                    }

                    $response = $this->tlsRequest($stream, '/before');
                    $this->assertSame(200, $response['status']);
                    $existing = $stream;
                    $initialCn = $cn;

                    return true;
                } catch (\Throwable) {
                    return false;
                }
            }, 4.0, 'TLS worker did not become ready');
            $this->assertSame('one', $initialCn);
            $this->assertIsResource($existing);

            \file_put_contents($certPath, $second['certPem']);
            \file_put_contents($keyPath, $second['keyPem']);

            \posix_kill($spawn['pid'], \SIGUSR1);
            $this->waitUntil(fn (): bool => $this->logContains($log, 'tls reload signaled'), 3.0, 'TLS reload was not signaled');

            $newCn = '';
            $this->waitUntil(function () use ($address, &$newCn): bool {
                try {
                    $stream = $this->connectTls($address, $newCn);

                    if ($newCn !== 'two') {
                        @\fclose($stream);

                        return false;
                    }

                    $response = $this->tlsRequest($stream, '/new');
                    @\fclose($stream);

                    return $response['status'] === 200;
                } catch (\Throwable) {
                    return false;
                }
            }, 4.0, 'New TLS connection did not use reloaded certificate');
            $this->assertSame('two', $newCn);

            $after = $this->tlsRequest($existing, '/after');
            $this->assertSame(200, $after['status']);
            $this->assertStringContainsString('/after', $after['body']);
            @\fclose($existing);

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 4.0));
        } finally {
            if (isset($existing) && \is_resource($existing)) {
                @\fclose($existing);
            }

            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    /**
     * @return resource
     */
    private function connectTls(string $address, string &$commonName): mixed
    {
        $context = \stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
                'capture_peer_cert' => true,
            ],
        ]);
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
            throw new \RuntimeException(\sprintf('TLS connect failed: [%d] %s', $errno, $errstr));
        }

        if (!@\stream_socket_enable_crypto($stream, true, \STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            @\fclose($stream);

            throw new \RuntimeException('TLS handshake failed');
        }

        \stream_set_timeout($stream, 2);
        $params = \stream_context_get_params($stream);
        $certificate = $params['options']['ssl']['peer_certificate'] ?? null;
        $parsed = $certificate instanceof \OpenSSLCertificate ? \openssl_x509_parse($certificate) : false;
        $subject = \is_array($parsed) && \is_array($parsed['subject'] ?? null) ? $parsed['subject'] : [];
        $commonName = \is_string($subject['CN'] ?? null) ? $subject['CN'] : '';

        return $stream;
    }

    /**
     * @param resource $stream
     * @return array{status: int, body: string}
     */
    private function tlsRequest(mixed $stream, string $path): array
    {
        \fwrite($stream, "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $head = '';

        while (!\str_contains($head, "\r\n\r\n")) {
            $chunk = \fread($stream, 1);

            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('TLS connection closed before headers');
            }

            $head .= $chunk;
        }

        $separator = \strpos($head, "\r\n\r\n");
        $this->assertNotFalse($separator);
        $headerBlock = \substr($head, 0, $separator);

        if (\preg_match('/^HTTP\/\d+\.\d+\s+(\d{3})/m', $headerBlock, $matches) !== 1) {
            throw new \RuntimeException('Malformed status line');
        }

        $length = 0;

        foreach (\explode("\r\n", $headerBlock) as $line) {
            if (\stripos($line, 'Content-Length:') === 0) {
                $length = (int) \trim(\substr($line, 15));
            }
        }

        $body = '';

        while (\strlen($body) < $length) {
            $remaining = $length - \strlen($body);

            if ($remaining <= 0) {
                break;
            }

            $chunk = \fread($stream, $remaining);

            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('TLS connection closed before body');
            }

            $body .= $chunk;
        }

        return ['status' => (int) $matches[1], 'body' => $body];
    }

    /**
     * @param resource $process
     */
    private function cleanupSpawn(mixed $process, int $pid, string $logFile): void
    {
        if (\is_resource($process)) {
            $status = \proc_get_status($process);

            if ($status['running']) {
                @\posix_kill($pid, \SIGKILL);
                \usleep(20000);
            }
        }

        foreach ($this->readLog($logFile) as $entry) {
            $workerPid = $entry['context']['pid'] ?? null;

            if ($entry['message'] === 'worker started' && \is_int($workerPid) && $workerPid > 0 && $this->processAlive($workerPid)) {
                @\posix_kill($workerPid, \SIGKILL);
            }
        }
    }
}
