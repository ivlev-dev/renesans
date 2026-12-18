<?php

declare(strict_types=1);

namespace Renesans\Runtime\Tests;

use PHPUnit\Framework\TestCase;

abstract class RuntimeTestCase extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    /** @var list<resource> */
    private array $processes = [];

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (\is_resource($process)) {
                $status = \proc_get_status($process);

                if ($status['running']) {
                    @\posix_kill($status['pid'], \SIGKILL);
                }

                @\proc_close($process);
            }
        }

        $this->processes = [];

        foreach ($this->tempDirs as $dir) {
            self::removeDirectory($dir);
        }

        $this->tempDirs = [];

        parent::tearDown();
    }

    protected function tempDir(): string
    {
        $dir = \sys_get_temp_dir() . '/renesans-runtime-' . \bin2hex(\random_bytes(6));

        if (!@\mkdir($dir, 0700, true) && !\is_dir($dir)) {
            throw new \RuntimeException('Unable to create temp dir');
        }

        $this->tempDirs[] = $dir;

        return $dir;
    }

    protected function fixture(string $name): string
    {
        return __DIR__ . '/Fixtures/' . $name;
    }

    protected function freePort(): int
    {
        $socket = @\stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($socket === false) {
            throw new \RuntimeException('Unable to allocate port');
        }

        $name = \stream_socket_get_name($socket, false);
        @\fclose($socket);

        if ($name === false) {
            throw new \RuntimeException('Unable to read allocated port');
        }

        return (int) \substr($name, \strrpos($name, ':') + 1);
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{process: resource, pid: int, stdout: string, stderr: string}
     */
    protected function spawnPhp(array $args, array $env = [], ?string $dir = null): array
    {
        $dir ??= $this->tempDir();
        $stdout = $dir . '/stdout-' . \bin2hex(\random_bytes(4)) . '.log';
        $stderr = $dir . '/stderr-' . \bin2hex(\random_bytes(4)) . '.log';
        $command = \array_merge([\PHP_BINARY], $args);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdout, 'a'],
            2 => ['file', $stderr, 'a'],
        ];
        $baseEnv = \getenv();
        $processEnv = \is_array($baseEnv) ? $baseEnv : [];
        $processEnv['RENESANS_TEST_DIR'] = $dir;

        foreach ($env as $name => $value) {
            $processEnv[$name] = $value;
        }

        $process = \proc_open($command, $descriptors, $pipes, null, $processEnv);

        if (!\is_resource($process)) {
            throw new \RuntimeException('Failed to start process');
        }

        if (isset($pipes[0]) && \is_resource($pipes[0])) {
            @\fclose($pipes[0]);
        }

        $status = \proc_get_status($process);

        if (!\is_int($status['pid']) || $status['pid'] <= 0) {
            throw new \RuntimeException('Failed to read process pid');
        }

        $this->processes[] = $process;

        return [
            'process' => $process,
            'pid' => $status['pid'],
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     * @return array{process: resource, pid: int, stdout: string, stderr: string}
     */
    protected function spawnRuntime(string $mode, string $logFile, string $target, array $argv = [], array $env = []): array
    {
        $args = [
            $this->fixture('run_runtime.php'),
            $mode,
            $logFile,
            $target,
            ...$argv,
        ];

        return $this->spawnPhp($args, $env);
    }

    /**
     * @param resource $process
     */
    protected function waitProcess(mixed $process, float $timeout = 4.0): int
    {
        $deadline = \microtime(true) + $timeout;

        while (true) {
            $status = \proc_get_status($process);

            if (!$status['running']) {
                return \is_int($status['exitcode']) ? $status['exitcode'] : -1;
            }

            if (\microtime(true) >= $deadline) {
                $this->fail('Process did not exit in time');
            }

            \usleep(5000);
        }
    }

    protected function waitUntil(callable $condition, float $timeout = 4.0, string $message = 'Condition was not met'): void
    {
        $deadline = \microtime(true) + $timeout;

        while (true) {
            if ($condition()) {
                return;
            }

            if (\microtime(true) >= $deadline) {
                $this->fail($message);
            }

            \usleep(5000);
        }
    }

    protected function processAlive(int $pid): bool
    {
        $stat = '/proc/' . $pid . '/stat';

        if (!\is_readable($stat)) {
            return false;
        }

        $contents = @\file_get_contents($stat);

        if (!\is_string($contents)) {
            return false;
        }

        $close = \strrpos($contents, ')');

        if ($close === false) {
            return false;
        }

        $state = \substr($contents, $close + 2, 1);

        return $state !== 'Z';
    }

    /**
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    protected function readLog(string $logFile): array
    {
        if (!\is_file($logFile)) {
            return [];
        }

        $lines = \file($logFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);

        if (!\is_array($lines)) {
            return [];
        }

        $entries = [];

        foreach ($lines as $line) {
            $decoded = \json_decode($line, true);

            if (!\is_array($decoded)) {
                continue;
            }

            $level = $decoded['level'] ?? '';
            $message = $decoded['message'] ?? '';
            $context = $decoded['context'] ?? [];

            if (!\is_string($level) || !\is_string($message) || !\is_array($context)) {
                continue;
            }

            /** @var array<string, mixed> $context */
            $entries[] = ['level' => $level, 'message' => $message, 'context' => $context];
        }

        return $entries;
    }

    protected function logContains(string $logFile, string $message): bool
    {
        foreach ($this->readLog($logFile) as $entry) {
            if ($entry['message'] === $message) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    protected function readLines(string $file): array
    {
        if (!\is_file($file)) {
            return [];
        }

        $lines = \file($file, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);

        return \is_array($lines) ? \array_values($lines) : [];
    }

    /**
     * @return array{status: int, body: string}
     */
    protected function httpGet(string $address, string $path = '/', float $timeout = 1.0): array
    {
        $errno = 0;
        $errstr = '';
        $stream = @\stream_socket_client('tcp://' . $address, $errno, $errstr, $timeout);

        if ($stream === false) {
            throw new \RuntimeException(\sprintf('Connect failed: [%d] %s', $errno, $errstr));
        }

        \stream_set_timeout($stream, (int) \ceil($timeout));
        \fwrite($stream, "GET {$path} HTTP/1.1\r\nHost: {$address}\r\nConnection: close\r\n\r\n");
        $raw = \stream_get_contents($stream);
        @\fclose($stream);

        if (!\is_string($raw) || $raw === '') {
            throw new \RuntimeException('Empty HTTP response');
        }

        $separator = \strpos($raw, "\r\n\r\n");

        if ($separator === false) {
            throw new \RuntimeException('Malformed HTTP response');
        }

        $head = \substr($raw, 0, $separator);
        $body = \substr($raw, $separator + 4);

        if (\preg_match('/^HTTP\/\d+\.\d+\s+(\d{3})/m', $head, $matches) !== 1) {
            throw new \RuntimeException('Malformed HTTP status');
        }

        return ['status' => (int) $matches[1], 'body' => $body];
    }

    protected function waitForHttp(string $address, float $timeout = 4.0): void
    {
        $deadline = \microtime(true) + $timeout;
        $lastError = '';

        while (true) {
            try {
                $response = $this->httpGet($address, '/', 0.5);

                if ($response['status'] === 200) {
                    return;
                }

                $lastError = 'status ' . $response['status'];
            } catch (\Throwable $error) {
                $lastError = $error->getMessage();
            }

            if (\microtime(true) >= $deadline) {
                $this->fail('HTTP server did not become ready: ' . $lastError);
            }

            \usleep(20000);
        }
    }

    /**
     * @return array{status: int, body: string}
     */
    protected function requestJson(string $address, string $path = '/'): array
    {
        $response = $this->httpGet($address, $path);

        if ($response['status'] !== 200) {
            throw new \RuntimeException('Unexpected status ' . $response['status']);
        }

        return $response;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }

        $items = \scandir($dir);

        if (\is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }

                $path = $dir . '/' . $item;

                if (\is_dir($path)) {
                    self::removeDirectory($path);
                } elseif (\is_file($path) || \is_link($path)) {
                    @\unlink($path);
                }
            }
        }

        @\rmdir($dir);
    }
}
