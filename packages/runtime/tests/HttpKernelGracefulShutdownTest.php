<?php

declare(strict_types=1);

namespace Renesans\Runtime\Tests;

use PHPUnit\Framework\Attributes\Test;

final class HttpKernelGracefulShutdownTest extends RuntimeTestCase
{
    #[Test]
    public function sigtermCompletesInFlightRequestAndShutsDownApplicationWithoutLoopErrors(): void
    {
        $dir = $this->tempDir();
        $marker = $dir . '/shutdown.marker';
        $address = '127.0.0.1:' . $this->freePort();
        $spawn = $this->spawnPhp([
            $this->fixture('http_kernel_server.php'),
            $address,
            $marker,
        ]);

        try {
            $this->waitForHttp($address);
            $boundAddress = $address;

            $errno = 0;
            $errstr = '';
            $client = @\stream_socket_client('tcp://' . $boundAddress, $errno, $errstr, 1.0);
            $this->assertIsResource($client, $errstr ?? '');
            \fwrite($client, "GET /slow HTTP/1.1\r\nHost: {$boundAddress}\r\nConnection: close\r\n\r\n");
            \usleep(50000);

            \posix_kill($spawn['pid'], \SIGTERM);
            \stream_set_timeout($client, 3);
            $raw = \stream_get_contents($client);
            @\fclose($client);

            $this->assertIsString($raw);
            $this->assertStringContainsString('HTTP/1.1 200 OK', $raw);
            $this->assertStringContainsString("\r\n\r\nkernel:/slow", $raw);

            $exitCode = $this->waitProcess($spawn['process'], 4.0);
            $this->assertSame(0, $exitCode);
            $this->assertFileExists($marker);
            $stderr = (string) @\file_get_contents($spawn['stderr']);
            $this->assertStringNotContainsString('FailedPollWaitException', $stderr);
            $this->assertStringNotContainsString('Fatal error', $stderr);
            $this->assertSame('', $stderr);
        } finally {
            $status = \proc_get_status($spawn['process']);

            if ($status['running']) {
                @\posix_kill($spawn['pid'], \SIGKILL);
                \usleep(20000);
            }
        }
    }
}
