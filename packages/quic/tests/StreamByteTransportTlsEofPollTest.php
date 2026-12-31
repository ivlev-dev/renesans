<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use Io\Poll\Context;
use Io\Poll\Event;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\WebTransport\Http2\StreamByteTransport;
use StreamPollHandle;
use Time\Duration;

use function Renesans\Coroutine\streamIsEof;

final class StreamByteTransportTlsEofPollTest extends TestCase
{
    /** @var resource|null */
    private mixed $serverProcess = null;

    /** @var array<int, resource> */
    private array $serverPipes = [];

    /** @var list<string> */
    private array $tempFiles = [];

    /** @var resource|null */
    private mixed $client = null;

    protected function tearDown(): void
    {
        if (is_resource($this->client)) {
            @fclose($this->client);
        }

        $this->client = null;

        foreach ($this->serverPipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }

        $this->serverPipes = [];

        if (is_resource($this->serverProcess)) {
            @proc_terminate($this->serverProcess);
            @proc_close($this->serverProcess);
        }

        $this->serverProcess = null;

        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        $this->tempFiles = [];
    }

    #[Test]
    public function cachedEofCheckDoesNotHideTlsPayloadFromStreamByteTransport(): void
    {
        [$certFile, $keyFile] = $this->createSelfSignedCertificate();
        $port = $this->startTlsServer($certFile, $keyFile);
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ]);
        $client = @\stream_socket_client(
            'tcp://127.0.0.1:' . $port,
            $errno,
            $errstr,
            3.0,
            STREAM_CLIENT_CONNECT,
            $context,
        );
        self::assertIsResource($client, sprintf('Failed to connect: [%d] %s', $errno, $errstr));
        $this->client = $client;

        $enabled = @\stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT);
        self::assertTrue($enabled === true, 'TLS 1.2 handshake failed');
        self::assertSame(5, @\fwrite($client, "PING\n"));

        $this->waitForServerOutput("SENT\n");
        \stream_set_blocking($client, false);

        $read = [$client];
        $write = null;
        $except = null;
        $ready = @\stream_select($read, $write, $except, 2, 0);
        self::assertSame(1, $ready, 'TLS payload did not become readable');
        self::assertFalse(streamIsEof($client), 'Cached EOF check must not treat readable TLS payload as EOF');

        $poll = new Context();
        $watcher = $poll->add(new StreamPollHandle($client), [Event::Read], 'transport');

        try {
            $events = $poll->wait(Duration::fromMilliseconds(250));
        } finally {
            $watcher->remove();
        }

        self::assertCount(1, $events, 'Io\Poll must report the stream while the TLS payload is unread');
        self::assertTrue($events[0]->hasTriggered(Event::Read));
        self::assertSame('transport', $events[0]->getData());

        $transport = new StreamByteTransport($client);
        self::assertSame('PAYLOAD', $transport->read());
        self::assertFalse($transport->isEof());
        self::assertSame(6, $transport->write("CLOSE\n"));

        $read = [$client];
        $write = null;
        $except = null;
        $ready = @\stream_select($read, $write, $except, 2, 0);
        self::assertSame(1, $ready, 'TLS close_notify did not become readable');
        self::assertSame('', $transport->read());
        self::assertTrue($transport->isEof());
        self::assertFalse($transport->isClosed());

        $transport->close();
    }

    /**
     * @return array{string, string}
     */
    private function createSelfSignedCertificate(): array
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);

        if ($key === false) {
            self::fail('Failed to generate private key');
        }

        $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, ['digest_alg' => 'sha256']);

        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            self::fail('Failed to generate certificate signing request');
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

        $base = sys_get_temp_dir() . '/renesans-quic-tls-eof-' . bin2hex(random_bytes(8));
        $certFile = $base . '.crt';
        $keyFile = $base . '.key';

        if (file_put_contents($certFile, $certPem) === false || file_put_contents($keyFile, $keyPem) === false) {
            self::fail('Failed to write certificate files');
        }

        $this->tempFiles[] = $certFile;
        $this->tempFiles[] = $keyFile;

        return [$certFile, $keyFile];
    }

    private function startTlsServer(string $certFile, string $keyFile): int
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/tls_stream_server.php', $certFile, $keyFile],
            $descriptors,
            $pipes,
        );

        if (!is_resource($process)) {
            self::fail('Failed to start TLS server process');
        }

        $this->serverProcess = $process;
        $this->serverPipes = $pipes;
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
                    $address = trim((string) $line);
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

            usleep(5_000);
        }

        self::fail('TLS server did not start: ' . trim($stderr));
    }

    private function waitForServerOutput(string $needle): void
    {
        $deadline = hrtime(true) + 2_000_000_000;
        $stdout = '';
        $stderr = '';

        while (hrtime(true) < $deadline) {
            $stdoutPipe = $this->serverPipes[1] ?? null;
            $stderrPipe = $this->serverPipes[2] ?? null;
            $chunk = is_resource($stdoutPipe) ? @fread($stdoutPipe, 4096) : false;

            if (is_string($chunk) && $chunk !== '') {
                $stdout .= $chunk;

                if (str_contains($stdout, $needle)) {
                    return;
                }
            }

            $errorChunk = is_resource($stderrPipe) ? @fread($stderrPipe, 4096) : false;

            if (is_string($errorChunk) && $errorChunk !== '') {
                $stderr .= $errorChunk;
            }

            $status = is_resource($this->serverProcess) ? proc_get_status($this->serverProcess) : null;

            if ($status !== null && !$status['running']) {
                break;
            }

            usleep(5_000);
        }

        self::fail('TLS server did not send ' . trim($needle) . ': ' . trim($stderr));
    }
}
