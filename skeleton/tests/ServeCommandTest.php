<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Application\Application;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Console\Output;
use RuntimeException;

final class ServeCommandTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $tempPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->tempPaths as $path) {
            $this->removePath($path);
        }

        $this->tempPaths = [];
    }

    private function makeApp(): Application
    {
        $app = require dirname(__DIR__) . '/bootstrap.php';

        if (!$app instanceof Application) {
            throw new RuntimeException('bootstrap.php must return an Application instance');
        }

        return $app;
    }

    private function makeTempDir(): string
    {
        $path = sys_get_temp_dir() . '/renesans-serve-test-' . bin2hex(random_bytes(8));

        if (!mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException('Failed to create temp directory');
        }

        $this->tempPaths[] = $path;

        return $path;
    }

    private function removePath(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var \SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($path);
    }

    /**
     * @param list<string> $argv
     */
    private function runConsole(array $argv): array
    {
        $app = $this->makeApp();
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $kernel = new ConsoleKernel($app);
            $code = $kernel->run($argv, new Output($stdout, $stderr));
            rewind($stdout);
            rewind($stderr);

            return [
                'code' => $code,
                'stdout' => (string) stream_get_contents($stdout),
                'stderr' => (string) stream_get_contents($stderr),
            ];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    private function getFreePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($socket === false) {
            throw new RuntimeException('Failed to allocate free port: ' . $errstr);
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        if (!is_string($name)) {
            throw new RuntimeException('Failed to determine allocated port');
        }

        $position = strrpos($name, ':');

        if ($position === false) {
            throw new RuntimeException('Failed to parse allocated port');
        }

        return (int) substr($name, $position + 1);
    }

    private function requestHealth(int $port): ?string
    {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);

        if (!is_resource($socket)) {
            return null;
        }

        try {
            stream_set_timeout($socket, 0, 500000);
            fwrite($socket, "GET /health HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            $response = stream_get_contents($socket);

            return is_string($response) ? $response : null;
        } finally {
            fclose($socket);
        }
    }

    private function waitUntil(callable $condition, float $timeoutSeconds = 5.0): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }

            usleep(30000);
        }

        return (bool) $condition();
    }

    private function waitServer(int $port, float $timeoutSeconds = 6.0): bool
    {
        return $this->waitUntil(static function () use ($port): bool {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);

            if (!is_resource($socket)) {
                return false;
            }

            fclose($socket);

            return true;
        }, $timeoutSeconds);
    }

    private function isAlive(int $pid): bool
    {
        $stat = @file_get_contents(sprintf('/proc/%d/stat', $pid));

        if ($stat === false) {
            return false;
        }

        $end = strrpos($stat, ')');

        if ($end === false) {
            return false;
        }

        return substr($stat, $end + 2, 1) !== 'Z';
    }

    /**
     * @return array{process: resource, pid: int, stdout: string, stderr: string}
     */
    private function spawnConsole(array $args, string $stdoutFile, string $stderrFile): array
    {
        $console = dirname(__DIR__) . '/bin/console';
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];
        $pipes = [];
        $process = proc_open([PHP_BINARY, $console, ...$args], $descriptors, $pipes, dirname(__DIR__, 2));

        if (!is_resource($process)) {
            throw new RuntimeException('Failed to start console process');
        }

        $status = proc_get_status($process);

        return [
            'process' => $process,
            'pid' => $status['pid'],
            'stdout' => $stdoutFile,
            'stderr' => $stderrFile,
        ];
    }

    /**
     * @param resource $process
     */
    private function waitProcess($process, float $timeoutSeconds = 5.0): ?int
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $status = proc_get_status($process);

        while ($status['running'] && microtime(true) < $deadline) {
            usleep(30000);
            $status = proc_get_status($process);
        }

        if ($status['running']) {
            return null;
        }

        return $status['exitcode'];
    }

    /**
     * @param array{process: resource, pid: int, stdout: string, stderr: string} $handle
     */
    private function cleanupProcess(array $handle): void
    {
        $status = proc_get_status($handle['process']);

        if ($status['running']) {
            @posix_kill($handle['pid'], SIGKILL);
            $this->waitProcess($handle['process'], 2.0);
        }

        @proc_close($handle['process']);
    }

    #[Test]
    public function itShowsHelpForServeCommand(): void
    {
        $result = $this->runConsole(['bin/console', 'serve', '--help']);

        self::assertSame(0, $result['code']);
        self::assertStringContainsString('serve', $result['stdout']);
        self::assertStringContainsString('--no-watch', $result['stdout']);
        self::assertStringContainsString('--prod', $result['stdout']);
        self::assertStringContainsString('--watch', $result['stdout']);
        self::assertStringContainsString('--address', $result['stdout']);
    }

    #[Test]
    public function itFailsForMissingExtraWatchPath(): void
    {
        $missing = sys_get_temp_dir() . '/renesans-missing-watch-' . bin2hex(random_bytes(8));
        $result = $this->runConsole(['bin/console', 'serve', '--watch=' . $missing]);

        self::assertSame(1, $result['code']);
        self::assertStringContainsString('Watch path does not exist', $result['stderr'] . $result['stdout']);
    }

    #[Test]
    public function itRunsServerWithoutWatchAndStopsOnSigterm(): void
    {
        $port = $this->getFreePort();
        $stdoutFile = tempnam(sys_get_temp_dir(), 'serve-out-');
        $stderrFile = tempnam(sys_get_temp_dir(), 'serve-err-');
        self::assertIsString($stdoutFile);
        self::assertIsString($stderrFile);
        $this->tempPaths[] = $stdoutFile;
        $this->tempPaths[] = $stderrFile;

        $handle = $this->spawnConsole(
            ['serve', '--no-watch', '--address=127.0.0.1:' . $port],
            $stdoutFile,
            $stderrFile,
        );

        try {
            self::assertTrue($this->waitServer($port), 'Server did not start: ' . (string) file_get_contents($stderrFile));
            $response = $this->requestHealth($port);
            self::assertIsString($response);
            self::assertStringContainsString('200 OK', $response);
            self::assertStringContainsString('"status":"ok"', $response);

            posix_kill($handle['pid'], SIGTERM);
            $exitCode = $this->waitProcess($handle['process'], 5.0);

            self::assertSame(0, $exitCode);
            self::assertTrue($this->waitUntil(static function () use ($port): bool {
                $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);

                if (is_resource($socket)) {
                    fclose($socket);

                    return false;
                }

                return true;
            }, 3.0));
        } finally {
            $this->cleanupProcess($handle);
        }
    }

    #[Test]
    public function itRestartsServerOnWatchedFileChange(): void
    {
        $port = $this->getFreePort();
        $watchDir = $this->makeTempDir();
        $stdoutFile = tempnam(sys_get_temp_dir(), 'serve-watch-out-');
        $stderrFile = tempnam(sys_get_temp_dir(), 'serve-watch-err-');
        self::assertIsString($stdoutFile);
        self::assertIsString($stderrFile);
        $this->tempPaths[] = $stdoutFile;
        $this->tempPaths[] = $stderrFile;
        $existing = [];
        $handle = null;

        $extractPids = static function (string $log): array {
            preg_match_all('/started process \(pid (\d+)\)/', $log, $matches);

            return array_values(array_map('intval', $matches[1]));
        };

        try {
            $handle = $this->spawnConsole(
                ['serve', '--address=127.0.0.1:' . $port, '--watch=' . $watchDir],
                $stdoutFile,
                $stderrFile,
            );

            self::assertTrue(
                $this->waitServer($port),
                'Server did not start: ' . (string) file_get_contents($stderrFile) . (string) file_get_contents($stdoutFile),
            );
            self::assertTrue($this->waitUntil(static function () use ($stdoutFile, $extractPids): bool {
                return count($extractPids((string) file_get_contents($stdoutFile))) >= 1;
            }));
            $pids = $extractPids((string) file_get_contents($stdoutFile));
            $firstPid = $pids[0];
            $existing[] = $firstPid;

            file_put_contents($watchDir . '/trigger.php', "<?php\n");

            self::assertTrue($this->waitUntil(static function () use ($stdoutFile, $extractPids): bool {
                return count($extractPids((string) file_get_contents($stdoutFile))) >= 2;
            }, 5.0));
            $pids = $extractPids((string) file_get_contents($stdoutFile));
            $secondPid = $pids[1];
            $existing[] = $secondPid;
            self::assertNotSame($firstPid, $secondPid);

            $log = (string) file_get_contents($stdoutFile);
            self::assertStringContainsString('changed:', $log);
            self::assertStringContainsString('trigger.php', $log);
            self::assertStringContainsString('restart #1', $log);

            self::assertTrue($this->waitServer($port));
            $response = $this->requestHealth($port);
            self::assertIsString($response);
            self::assertStringContainsString('200 OK', $response);

            posix_kill($handle['pid'], SIGTERM);
            self::assertSame(0, $this->waitProcess($handle['process'], 5.0));
            self::assertTrue($this->waitUntil(fn (): bool => !$this->isAlive($secondPid), 3.0));
            self::assertTrue($this->waitUntil(fn (): bool => !$this->isAlive($firstPid), 3.0));
        } finally {
            if ($handle !== null) {
                $this->cleanupProcess($handle);
            }

            $log = is_file($stdoutFile) ? (string) file_get_contents($stdoutFile) : '';

            foreach (array_merge($existing, $extractPids($log)) as $pid) {
                if ($this->isAlive($pid)) {
                    @posix_kill($pid, SIGKILL);
                }
            }
        }
    }


}
