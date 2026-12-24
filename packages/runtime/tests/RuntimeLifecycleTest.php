<?php

declare(strict_types=1);

namespace Renesans\Runtime\Tests;

use PHPUnit\Framework\Attributes\Test;

final class RuntimeLifecycleTest extends RuntimeTestCase
{
    #[Test]
    public function multiWorkerHttpCommandServesDistinctPidsAndStopsGracefully(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $port = $this->freePort();
        $address = '127.0.0.1:' . $port;
        $spawn = $this->spawnRuntime('http-command', $log, $address, [], [
            'RUNTIME_WORKERS' => '3',
            'RUNTIME_GRACEFUL' => '2.0',
        ]);

        try {
            $this->waitForHttp($address);

            $pids = [];

            for ($i = 0; $i < 40; $i++) {
                $response = $this->requestJson($address, '/');
                $decoded = \json_decode($response['body'], true);
                $this->assertIsArray($decoded);
                $this->assertSame(200, $this->httpGet($address, '/')['status']);
                $pids[(int) $decoded['pid']] = true;
            }

            $this->assertGreaterThanOrEqual(2, \count($pids), 'Expected requests to be distributed across workers');
            $workerPids = \array_keys($pids);

            foreach ($workerPids as $pid) {
                $this->assertTrue($this->processAlive($pid));
            }

            \posix_kill($spawn['pid'], \SIGTERM);
            $exitCode = $this->waitProcess($spawn['process'], 4.0);
            $this->assertSame(0, $exitCode);

            foreach ($workerPids as $pid) {
                $this->waitUntil(fn (): bool => !$this->processAlive($pid), 2.0, 'Worker process survived shutdown');
            }

            $this->assertTrue($this->logContains($log, 'stopping workers'));
            $this->assertSame('', (string) @\file_get_contents($spawn['stderr']));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function factoryModeHttpServerIsWrappedAutomaticallyAndStops(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $address = '127.0.0.1:' . $this->freePort();
        $spawn = $this->spawnRuntime('factory-http-auto', $log, $address, [], [
            'RUNTIME_WORKERS' => '2',
            'RUNTIME_GRACEFUL' => '2.0',
        ]);

        try {
            $this->waitForHttp($address);
            $response = $this->httpGet($address, '/factory');
            $this->assertSame(200, $response['status']);
            $this->assertStringStartsWith('auto:', $response['body']);

            $this->waitUntil(fn (): bool => $this->countLogEntries($log, 'worker ready') === 2, 3.0);

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 4.0));
            $this->assertTrue($this->logContains($log, 'stopping workers'));
            $this->assertSame('', (string) @\file_get_contents($spawn['stderr']));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function gracefulShutdownCompletesInFlightRequest(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $marker = $dir . '/shutdown.marker';
        $address = '127.0.0.1:' . $this->freePort();
        $spawn = $this->spawnRuntime('http-command', $log, $address, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '2.0',
            'TEST_GRACEFUL_TIMEOUT' => '2.0',
            'TEST_SHUTDOWN_MARKER' => $marker,
        ]);

        try {
            $this->waitForHttp($address);
            $errno = 0;
            $errstr = '';
            $client = @\stream_socket_client('tcp://' . $address, $errno, $errstr, 1.0);
            $this->assertIsResource($client, $errstr ?? '');
            \fwrite($client, "GET /slow HTTP/1.1\r\nHost: {$address}\r\nConnection: close\r\n\r\n");
            \usleep(50000);

            \posix_kill($spawn['pid'], \SIGTERM);
            \stream_set_timeout($client, 3);
            $raw = \stream_get_contents($client);
            @\fclose($client);

            $this->assertIsString($raw);
            $this->assertStringContainsString('HTTP/1.1 200 OK', $raw);
            $separator = \strpos($raw, "\r\n\r\n");
            $this->assertNotFalse($separator);
            $payload = \json_decode(\substr($raw, $separator + 4), true);
            $this->assertIsArray($payload);
            $this->assertSame('/slow', $payload['path']);

            $this->assertSame(0, $this->waitProcess($spawn['process'], 4.0));
            $this->assertFileExists($marker);
            $this->assertSame('', (string) @\file_get_contents($spawn['stderr']));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function stubbornWorkerIsKilledAfterGracefulTimeout(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $starts = $dir . '/starts.log';
        $command = \json_encode([\PHP_BINARY, $this->fixture('stubborn_worker.php'), $starts]);
        $this->assertIsString($command);
        $spawn = $this->spawnRuntime('command', $log, $command, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '0.2',
        ]);

        try {
            $this->waitUntil(fn (): bool => \count($this->readLines($starts)) === 1, 3.0);
            $workerPid = (int) ($this->readLines($starts)[0] ?? 0);
            $this->assertGreaterThan(0, $workerPid);

            $started = \microtime(true);
            \posix_kill($spawn['pid'], \SIGTERM);
            $exitCode = $this->waitProcess($spawn['process'], 3.0);
            $elapsed = \microtime(true) - $started;

            $this->assertSame(0, $exitCode);
            $this->assertGreaterThanOrEqual(0.15, $elapsed);
            $this->assertLessThan(2.0, $elapsed);
            $this->assertTrue($this->logContains($log, 'worker did not stop in time, killed'));
            $this->waitUntil(fn (): bool => !$this->processAlive($workerPid), 1.0, 'Stubborn worker still alive');
        } finally {
            $pids = $this->readLines($starts);

            foreach ($pids as $pid) {
                $workerPid = (int) $pid;

                if ($workerPid > 0 && $this->processAlive($workerPid)) {
                    @\posix_kill($workerPid, \SIGKILL);
                }
            }

            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function crashedWorkerIsRestartedAndServesAgain(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $starts = $dir . '/starts.log';
        $command = \json_encode([\PHP_BINARY, $this->fixture('flaky_worker.php'), $starts]);
        $this->assertIsString($command);
        $spawn = $this->spawnRuntime('command', $log, $command, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_RESTART_BACKOFF' => '0.05',
            'RUNTIME_MAX_RESTARTS' => '3',
        ]);

        try {
            $this->waitUntil(fn (): bool => \count($this->readLines($starts)) >= 2, 3.0, 'Worker was not restarted');
            $pids = $this->readLines($starts);
            $this->assertNotSame($pids[0], $pids[1]);
            $this->assertTrue($this->processAlive((int) $pids[1]));
            $this->assertTrue($this->logContains($log, 'worker crashed, scheduling restart'));

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 3.0));
            $this->waitUntil(fn (): bool => !$this->processAlive((int) $pids[1]), 1.0, 'Restarted worker still alive');
        } finally {
            foreach ($this->readLines($starts) as $pid) {
                $workerPid = (int) $pid;

                if ($workerPid > 0 && $this->processAlive($workerPid)) {
                    @\posix_kill($workerPid, \SIGKILL);
                }
            }

            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function workerIsRestartedWithBackoffUntilMaxRestarts(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $starts = $dir . '/starts.log';
        $command = \json_encode([\PHP_BINARY, $this->fixture('crash_worker.php'), $starts]);
        $this->assertIsString($command);
        $spawn = $this->spawnRuntime('command', $log, $command, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_MAX_RESTARTS' => '2',
            'RUNTIME_RESTART_BACKOFF' => '0.05',
            'RUNTIME_MAX_RESTART_BACKOFF' => '0.2',
            'RUNTIME_RESTART_RESET' => '0.0',
        ]);

        try {
            $started = \microtime(true);
            $exitCode = $this->waitProcess($spawn['process'], 4.0);
            $elapsed = \microtime(true) - $started;

            $this->assertSame(1, $exitCode);
            $this->assertGreaterThanOrEqual(0.12, $elapsed);
            $this->assertCount(3, $this->readLines($starts));
            $this->assertTrue($this->logContains($log, 'maximum restarts reached'));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function workerIsRestartedWhenMemoryLimitExceeded(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $starts = $dir . '/starts.log';
        $command = \json_encode([\PHP_BINARY, $this->fixture('memory_worker.php'), $starts]);
        $this->assertIsString($command);
        $spawn = $this->spawnRuntime('command', $log, $command, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_MEMORY_LIMIT_MB' => '15',
            'RUNTIME_MEMORY_CHECK_INTERVAL' => '0.05',
            'RUNTIME_RESTART_BACKOFF' => '0.02',
            'RUNTIME_MAX_RESTARTS' => '5',
            'RUNTIME_RESTART_RESET' => '0.0',
        ]);

        try {
            $this->waitUntil(fn (): bool => \count($this->readLines($starts)) >= 2, 4.0, 'Worker was not restarted by memory limit');
            $pids = $this->readLines($starts);
            $this->assertNotSame($pids[0], $pids[1]);
            $this->assertTrue($this->logContains($log, 'worker exceeded memory limit'));
            $this->assertTrue($this->logContains($log, 'restarting worker after memory limit'));

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 3.0));
        } finally {
            foreach ($this->readLines($starts) as $pid) {
                $workerPid = (int) $pid;

                if ($workerPid > 0 && $this->processAlive($workerPid)) {
                    @\posix_kill($workerPid, \SIGKILL);
                }
            }

            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function defaultMaxRestartsStopsRestartLoopForCrashingWorker(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $starts = $dir . '/starts.log';
        $command = \json_encode([\PHP_BINARY, $this->fixture('crash_worker.php'), $starts]);
        $this->assertIsString($command);
        $spawn = $this->spawnRuntime('command', $log, $command, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_RESTART_BACKOFF' => '0.01',
            'RUNTIME_MAX_RESTART_BACKOFF' => '0.02',
            'RUNTIME_RESTART_RESET' => '0.0',
        ]);

        try {
            $exitCode = $this->waitProcess($spawn['process'], 4.0);
            $this->assertSame(1, $exitCode);
            $this->assertCount(6, $this->readLines($starts));
            $this->assertTrue($this->logContains($log, 'maximum restarts reached'));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    private function countLogEntries(string $logFile, string $message): int
    {
        $count = 0;

        foreach ($this->readLog($logFile) as $entry) {
            if ($entry['message'] === $message) {
                $count++;
            }
        }

        return $count;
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

            if (\is_int($workerPid) && $workerPid > 0 && $this->processAlive($workerPid)) {
                @\posix_kill($workerPid, \SIGKILL);
            }
        }
    }
}
