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

    #[Test]
    public function reloadDeadlineAbortsReloadAndKeepsOldGenerationServing(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $address = '127.0.0.1:' . $this->freePort();
        $spawn = $this->spawnRuntime('http-factory-reload-hang', $log, $address, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '0.3',
            'RUNTIME_STARTUP_TIMEOUT' => '5.0',
            'RUNTIME_RELOAD_TIMEOUT' => '0.6',
            'RUNTIME_MAX_RELOAD_ATTEMPTS' => '5',
        ]);

        try {
            $this->waitForHttp($address);
            $oldPid = $this->readWorkerPid($address);

            \posix_kill($spawn['pid'], \SIGHUP);
            $this->waitUntil(
                fn (): bool => $this->logContains($log, 'reload timed out'),
                3.0,
                'Reload was not aborted by deadline',
            );

            $this->assertFalse($this->logContains($log, 'reload complete'));
            $this->assertTrue($this->processAlive($oldPid));
            $response = $this->httpGet($address, '/old');
            $this->assertSame(200, $response['status']);
            $decoded = \json_decode($response['body'], true);
            $this->assertIsArray($decoded);
            $this->assertSame($oldPid, (int) ($decoded['pid'] ?? 0));

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 3.0));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function reloadIsAbortedAfterMaximumFailedAttemptsAndKeepsOldGenerationServing(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $address = '127.0.0.1:' . $this->freePort();
        $spawn = $this->spawnRuntime('http-factory-reload-crash', $log, $address, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '0.3',
            'RUNTIME_RESTART_BACKOFF' => '0.02',
            'RUNTIME_RELOAD_TIMEOUT' => '5.0',
            'RUNTIME_MAX_RELOAD_ATTEMPTS' => '2',
        ]);

        try {
            $this->waitForHttp($address);
            $oldPid = $this->readWorkerPid($address);

            \posix_kill($spawn['pid'], \SIGHUP);
            $this->waitUntil(
                fn (): bool => $this->logContains($log, 'reload aborted after maximum attempts'),
                3.0,
                'Reload was not aborted after maximum attempts',
            );

            $this->assertFalse($this->logContains($log, 'reload complete'));
            $this->assertTrue($this->processAlive($oldPid));
            $response = $this->httpGet($address, '/old');
            $this->assertSame(200, $response['status']);
            $decoded = \json_decode($response['body'], true);
            $this->assertIsArray($decoded);
            $this->assertSame($oldPid, (int) ($decoded['pid'] ?? 0));
            $startsBefore = $this->countLogEntries($log, 'worker started');

            \usleep(150000);
            $this->assertSame($startsBefore, $this->countLogEntries($log, 'worker started'));
            $this->assertSame($oldPid, $this->readWorkerPid($address));

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 3.0));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function reloadSucceedsWhenNewGenerationCannotBindPortUntilOldWorkerStops(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $address = '127.0.0.1:' . $this->freePort();
        $spawn = $this->spawnRuntime('http-factory-no-reuseport', $log, $address, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '0.3',
            'RUNTIME_RESTART_BACKOFF' => '0.02',
            'RUNTIME_RELOAD_TIMEOUT' => '5.0',
            'RUNTIME_MAX_RELOAD_ATTEMPTS' => '5',
        ]);

        try {
            $this->waitForHttp($address);
            $oldPid = $this->readWorkerPid($address);

            \posix_kill($spawn['pid'], \SIGHUP);
            $this->waitUntil(
                fn (): bool => $this->logContains($log, 'reload complete'),
                5.0,
                'Reload did not complete after releasing old worker port',
            );

            $this->assertFalse($this->logContains($log, 'reload timed out'));
            $newPid = $this->readWorkerPid($address);
            $this->assertNotSame($oldPid, $newPid);
            $this->waitUntil(fn (): bool => !$this->processAlive($oldPid), 2.0, 'Old worker survived reload');
            $this->assertSame(200, $this->httpGet($address, '/new')['status']);

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 3.0));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }


    #[Test]
    public function commandWorkerIsNotReadyBeforeExecAndSlowReadinessKeepsOldWorker(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $pids = $dir . '/pids.log';
        $command = \json_encode([\PHP_BINARY, $this->fixture('slow_worker.php'), $pids, '0.45']);
        $this->assertIsString($command);
        $spawn = $this->spawnRuntime('command', $log, $command, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '0.3',
            'RUNTIME_STARTUP_TIMEOUT' => '2.0',
            'RUNTIME_MAX_RELOAD_ATTEMPTS' => '5',
        ]);

        try {
            $this->waitUntil(fn (): bool => $this->logContains($log, 'worker ready'), 3.0, 'Initial command worker did not become ready');
            $this->assertCount(1, $this->readLines($pids));
            $oldPid = (int) $this->readLines($pids)[0];
            \posix_kill($spawn['pid'], \SIGHUP);

            \usleep(250000);
            $this->assertTrue($this->processAlive($oldPid));
            $this->assertSame(1, $this->countLogEntries($log, 'worker ready'));
            $this->waitUntil(fn (): bool => $this->logContains($log, 'reload complete'), 5.0, 'Slow reload did not complete');
            $this->assertNotSame($oldPid, (int) ($this->readLines($pids)[1] ?? 0));
            $this->waitUntil(fn (): bool => !$this->processAlive($oldPid), 2.0, 'Old slow worker survived reload');

            $entries = $this->readLog($log);
            $newReadyIndex = null;
            $stopOldIndex = null;

            foreach ($entries as $index => $entry) {
                if ($entry['message'] === 'worker ready' && ($entry['context']['generation'] ?? 0) === 2) {
                    $newReadyIndex = $index;
                }

                if ($entry['message'] === 'stopping retiring worker') {
                    $stopOldIndex = $index;
                }
            }

            $this->assertNotNull($newReadyIndex);
            $this->assertNotNull($stopOldIndex);
            $this->assertLessThan($stopOldIndex, $newReadyIndex);

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 4.0));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
            foreach ($this->readLines($pids) as $pid) {
                if ($this->processAlive((int) $pid)) {
                    @\posix_kill((int) $pid, \SIGKILL);
                }
            }
        }
    }

    #[Test]
    public function reloadKeepsOldWorkerWhileNewCommandHangsAtStartup(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $address = '127.0.0.1:' . $this->freePort();
        $command = \json_encode([\PHP_BINARY, $this->fixture('slow_reload_http_worker.php'), $address]);
        $this->assertIsString($command);
        $spawn = $this->spawnRuntime('command', $log, $command, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '0.3',
            'RUNTIME_STARTUP_TIMEOUT' => '0.5',
            'RUNTIME_RELOAD_TIMEOUT' => '1.3',
            'RUNTIME_RESTART_BACKOFF' => '0.02',
            'RUNTIME_MAX_RELOAD_ATTEMPTS' => '5',
        ]);

        try {
            $this->waitUntil(
                function () use ($log): bool {
                    foreach ($this->readLog($log) as $entry) {
                        if ($entry['message'] === 'worker ready' && ($entry['context']['generation'] ?? 0) === 1) {
                            return true;
                        }
                    }

                    return false;
                },
                3.0,
                'Initial command worker did not become ready',
            );
            $this->waitForHttp($address);
            $oldPid = $this->readWorkerPid($address);
            \posix_kill($spawn['pid'], \SIGHUP);
            $this->waitUntil(fn (): bool => $this->logContains($log, 'reload timed out'), 3.0, 'Hanging reload was not aborted by timeout');
            $this->assertTrue($this->processAlive($oldPid));
            $response = $this->httpGet($address, '/old');
            $this->assertSame(200, $response['status']);
            $decoded = \json_decode($response['body'], true);
            $this->assertIsArray($decoded);
            $this->assertSame($oldPid, (int) ($decoded['pid'] ?? 0));
            $this->assertTrue($this->logContains($log, 'worker startup timed out, killed'));
            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 4.0));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function reloadStartedWhileOldWorkerIsStillStartingKeepsOldGenerationServing(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $started = $dir . '/started.pid';
        $release = $dir . '/release-ready';
        $address = '127.0.0.1:' . $this->freePort();
        $command = \json_encode([\PHP_BINARY, $this->fixture('slow_reload_http_worker.php'), $address, $started, $release]);
        $this->assertIsString($command);
        $spawn = $this->spawnRuntime('command', $log, $command, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '0.3',
            'RUNTIME_STARTUP_TIMEOUT' => '5.0',
            'RUNTIME_RELOAD_TIMEOUT' => '1.0',
            'RUNTIME_RESTART_BACKOFF' => '0.02',
            'RUNTIME_MAX_RELOAD_ATTEMPTS' => '5',
        ]);

        try {
            $this->waitUntil(
                fn (): bool => \is_file($started) && \trim((string) \file_get_contents($started)) !== '',
                3.0,
                'Initial worker command did not start',
            );
            $oldPid = (int) \trim((string) \file_get_contents($started));
            $this->assertGreaterThan(0, $oldPid);
            $this->assertFalse($this->logContains($log, 'worker ready'), 'Old worker became ready before the reload');

            \posix_kill($spawn['pid'], \SIGHUP);
            $this->waitUntil(
                fn (): bool => $this->logContains($log, 'reload started'),
                3.0,
                'Reload did not start',
            );
            \file_put_contents($release, 'ready');
            $this->waitUntil(
                fn (): bool => $this->logContains($log, 'reload timed out'),
                3.0,
                'Reload started before old worker readiness was not aborted by timeout',
            );

            $this->assertTrue($this->logContains($log, 'worker ready'), 'Old worker did not become ready during the reload');
            $this->assertTrue($this->processAlive($oldPid), 'Late READY from the old generation retired the only serving worker');
            $response = $this->httpGet($address, '/old');
            $this->assertSame(200, $response['status']);
            $decoded = \json_decode($response['body'], true);
            $this->assertIsArray($decoded);
            $this->assertSame($oldPid, (int) ($decoded['pid'] ?? 0));
            $this->assertFalse($this->logContains($log, 'stopping retiring worker'));

            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 4.0));
        } finally {
            @\file_put_contents($release, 'ready');
            $startedPid = (int) \trim((string) @\file_get_contents($started));

            if ($startedPid > 0 && $this->processAlive($startedPid)) {
                @\posix_kill($startedPid, \SIGKILL);
            }

            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function commandWorkerPortConflictStopsOldWorkerAndRetries(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $address = '127.0.0.1:' . $this->freePort();
        $command = \json_encode([\PHP_BINARY, $this->fixture('no_reuseport_http_worker.php'), $address]);
        $this->assertIsString($command);
        $spawn = $this->spawnRuntime('command', $log, $command, [], [
            'RUNTIME_WORKERS' => '1',
            'RUNTIME_GRACEFUL' => '0.3',
            'RUNTIME_RESTART_BACKOFF' => '0.02',
            'RUNTIME_STARTUP_TIMEOUT' => '4.0',
            'RUNTIME_MAX_RELOAD_ATTEMPTS' => '5',
        ]);

        try {
            $this->waitForHttp($address);
            $oldPid = $this->readWorkerPid($address);
            \posix_kill($spawn['pid'], \SIGHUP);
            $this->waitUntil(fn (): bool => $this->logContains($log, 'reload complete'), 5.0, 'Command reload did not recover from port conflict');
            $newPid = $this->readWorkerPid($address);
            $this->assertNotSame($oldPid, $newPid);
            $this->waitUntil(fn (): bool => !$this->processAlive($oldPid), 2.0, 'Old worker survived port conflict reload');
            $this->assertSame(200, $this->httpGet($address, '/new')['status']);
            \posix_kill($spawn['pid'], \SIGTERM);
            $this->assertSame(0, $this->waitProcess($spawn['process'], 4.0));
        } finally {
            $this->cleanupSpawn($spawn['process'], $spawn['pid'], $log);
        }
    }

    #[Test]
    public function reloadAttemptsAreTrackedPerSlot(): void
    {
        $dir = $this->tempDir();
        $log = $dir . '/runtime.log';
        $address = '127.0.0.1:' . $this->freePort();
        $spawn = $this->spawnRuntime('http-factory-slot-reload-crash', $log, $address, [], [
            'RUNTIME_WORKERS' => '2',
            'RUNTIME_GRACEFUL' => '0.3',
            'RUNTIME_RESTART_BACKOFF' => '0.02',
            'RUNTIME_RELOAD_TIMEOUT' => '5.0',
            'RUNTIME_MAX_RELOAD_ATTEMPTS' => '1',
        ]);

        try {
            $this->waitForHttp($address);
            $this->waitUntil(fn (): bool => $this->countLogEntries($log, 'worker ready') >= 2, 3.0);
            $oldPids = [];

            foreach ($this->readLog($log) as $entry) {
                if ($entry['message'] === 'worker ready' && ($entry['context']['generation'] ?? 0) === 1) {
                    $oldPids[] = (int) $entry['context']['pid'];
                }
            }

            $this->assertCount(2, $oldPids);
            \posix_kill($spawn['pid'], \SIGHUP);
            $this->waitUntil(fn (): bool => $this->logContains($log, 'reload complete'), 5.0, 'Partial slot reload did not complete');
            $this->assertTrue($this->logContains($log, 'reload slot failed after maximum attempts'));
            $aliveOld = 0;

            foreach ($oldPids as $pid) {
                if ($this->processAlive($pid)) {
                    $aliveOld++;
                }
            }

            $this->assertSame(1, $aliveOld);
            $this->assertSame(200, $this->httpGet($address, '/alive')['status']);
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

            if (\is_int($workerPid) && $workerPid > 0) {
                self::killProcessGroup($workerPid);
            }
        }
    }

    private static function killProcessGroup(int $pid): void
    {
        if (!@\posix_kill(-$pid, \SIGKILL)) {
            @\posix_kill($pid, \SIGKILL);
        }
    }
}
