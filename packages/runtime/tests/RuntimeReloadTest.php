<?php

declare(strict_types=1);

namespace Renesans\Runtime\Tests;

use PHPUnit\Framework\Attributes\Test;

final class RuntimeReloadTest extends RuntimeTestCase
{
    #[Test]
    public function rollingReloadReplacesAllWorkersWithoutDroppingRequests(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $address = '127.0.0.1:' . $this->freePort();
        $spawn = $this->spawnRuntime('http-command', $log, $address, [], [
            'RUNTIME_WORKERS' => '2',
            'RUNTIME_GRACEFUL' => '1.0',
        ]);

        try {
            $this->waitForHttp($address);
            $oldPids = $this->collectPids($address, 30);

            \posix_kill($spawn['pid'], \SIGHUP);

            $errors = [];
            $successes = 0;
            $deadline = \microtime(true) + 4.0;

            while (\microtime(true) < $deadline) {
                try {
                    $response = $this->httpGet($address, '/during', 0.5);

                    if ($response['status'] === 200) {
                        $successes++;
                    } else {
                        $errors[] = 'status ' . $response['status'];
                    }
                } catch (\Throwable $error) {
                    $errors[] = $error->getMessage();
                }

                if ($this->logContains($log, 'reload complete')) {
                    break;
                }

                \usleep(20000);
            }

            $this->assertTrue($this->logContains($log, 'reload complete'), 'Reload did not complete');
            $this->assertSame([], $errors);
            $this->assertGreaterThan(0, $successes);

            $newPids = $this->collectPids($address, 30);
            $this->assertSame([], \array_intersect($oldPids, $newPids), 'Workers were not replaced');

            foreach ($oldPids as $pid) {
                $this->waitUntil(fn (): bool => !$this->processAlive($pid), 2.0, 'Old worker survived reload');
            }

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 4.0));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function factoryModeRollingReloadReplacesWorker(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $address = '127.0.0.1:' . $this->freePort();
        $spawn = $this->spawnRuntime('http-factory', $log, $address, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '1.0',
        ]);

        try {
            $this->waitForHttp($address);
            $firstPid = $this->readWorkerPid($address);

            \posix_kill($spawn['pid'], \SIGHUP);
            $this->waitUntil(fn (): bool => $this->logContains($log, 'reload complete'), 4.0, 'Factory reload did not complete');

            $secondPid = $this->readWorkerPid($address);
            $this->assertNotSame($firstPid, $secondPid);
            $this->assertFalse($this->processAlive($firstPid));
            $this->assertTrue($this->processAlive($secondPid));

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 4.0));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    /**
     * @return list<int>
     */
    private function collectPids(string $address, int $requests): array
    {
        $pids = [];

        for ($i = 0; $i < $requests; $i++) {
            $response = $this->httpGet($address, '/pid', 1.0);
            $this->assertSame(200, $response['status']);
            $decoded = \json_decode($response['body'], true);
            $this->assertIsArray($decoded);
            $pid = (int) ($decoded['pid'] ?? 0);
            $this->assertGreaterThan(0, $pid);
            $pids[$pid] = true;
        }

        return \array_keys($pids);
    }

    private function readWorkerPid(string $address): int
    {
        $response = $this->httpGet($address, '/pid', 1.0);
        $decoded = \json_decode($response['body'], true);
        $this->assertIsArray($decoded);

        return (int) ($decoded['pid'] ?? 0);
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
