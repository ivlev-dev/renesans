<?php

declare(strict_types=1);

namespace Renesans\DevServer\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\DevServer\DevServer;
use Renesans\DevServer\DevServerOptions;
use Renesans\DevServer\FileChange;
use Renesans\DevServer\FileChangeBatch;
use Renesans\DevServer\FileChangeType;
use Renesans\DevServer\FileWatcherInterface;
use Renesans\DevServer\ProcessInterface;
use Renesans\DevServer\Tests\Support\TempDirectory;

final class DevServerTest extends TestCase
{
    private TempDirectory $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDirectory('supervisor-');
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    private function waitUntil(callable $condition, float $timeoutSeconds = 4.0): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }

            usleep(20000);
        }

        return (bool) $condition();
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

        $state = substr($stat, $end + 2, 1);

        return $state !== 'Z';
    }

    /**
     * @param array<string, mixed> $config
     */
    private function writeSupervisorScript(string $path, array $config): string
    {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $exported = var_export($config, true);
        $script = <<<PHP
<?php

declare(strict_types=1);

require {$this->stringify($autoload)};

\$config = {$exported};

\$options = new \\Renesans\\DevServer\\DevServerOptions(
    watchPaths: \$config['watchPaths'],
    ignorePatterns: \$config['ignorePatterns'] ?? [],
    extensions: \$config['extensions'] ?? ['php'],
    debounceMs: \$config['debounceMs'] ?? 30,
    restartDelayMs: \$config['restartDelayMs'] ?? 0,
    stopTimeoutSeconds: \$config['stopTimeoutSeconds'] ?? 1.0,
    workingDirectory: \$config['workingDirectory'] ?? null,
    env: \$config['env'] ?? [],
    restartOnStart: \$config['restartOnStart'] ?? true,
    maxRestarts: \$config['maxRestarts'] ?? null,
    restartOnCrash: \$config['restartOnCrash'] ?? false,
);

\$log = \$config['log'];

\$server = new \\Renesans\\DevServer\\DevServer(
    \$config['command'],
    \$options,
    static function (string \$message) use (\$log): void {
        file_put_contents(\$log, \$message . "\\n", FILE_APPEND);
    },
);

exit(\$server->run());
PHP;
        file_put_contents($path, $script);

        return $path;
    }

    private function stringify(string $value): string
    {
        return var_export($value, true);
    }

    /**
     * @return array{process: resource, pid: int, stdout: string, stderr: string}
     */
    private function spawnSupervisor(string $script, string $stdout, string $stderr): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $stdout, 'w'],
            2 => ['file', $stderr, 'w'],
        ];
        $pipes = [];
        $process = proc_open([PHP_BINARY, $script], $descriptors, $pipes);

        self::assertIsResource($process);
        $status = proc_get_status($process);
        $pid = $status['pid'];
        self::assertGreaterThan(0, $pid);

        return ['process' => $process, 'pid' => $pid, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @param resource $process
     */
    private function waitProcess($process, float $timeoutSeconds = 5.0): ?int
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $status = proc_get_status($process);

        while ($status['running'] && microtime(true) < $deadline) {
            usleep(20000);
            $status = proc_get_status($process);
        }

        if ($status['running']) {
            return null;
        }

        return $status['exitcode'];
    }

    /**
     * @return list<int>
     */
    private function readPids(string $pidFile): array
    {
        if (!is_file($pidFile)) {
            return [];
        }

        $lines = file($pidFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            return [];
        }

        $pids = [];

        foreach ($lines as $line) {
            if (ctype_digit($line)) {
                $pids[] = (int) $line;
            }
        }

        return $pids;
    }

    #[Test]
    public function itRestartsChildOnFileChangeAndSighupAndStopsOnSigterm(): void
    {
        $watchDir = $this->temp->mkdir('watch');
        $this->temp->write('watch/initial.php', '<?php');
        $pidFile = $this->temp->path('pids.log');
        $logFile = $this->temp->path('supervisor.log');
        $childCode = sprintf(
            'file_put_contents(%s, (string) getmypid() . PHP_EOL, FILE_APPEND); while (true) { usleep(100000); }',
            var_export($pidFile, true),
        );
        $script = $this->writeSupervisorScript($this->temp->path('supervisor.php'), [
            'command' => [PHP_BINARY, '-r', $childCode],
            'watchPaths' => [$watchDir],
            'extensions' => ['php'],
            'debounceMs' => 30,
            'stopTimeoutSeconds' => 1.0,
            'log' => $logFile,
        ]);
        $supervisor = $this->spawnSupervisor(
            $script,
            $this->temp->path('stdout.log'),
            $this->temp->path('stderr.log'),
        );
        $pids = [];

        try {
            self::assertTrue($this->waitUntil(fn (): bool => count($this->readPids($pidFile)) >= 1));
            $pids = $this->readPids($pidFile);
            $firstPid = $pids[0];

            file_put_contents($this->temp->path('watch/changed.php'), '<?php');

            self::assertTrue($this->waitUntil(fn (): bool => count($this->readPids($pidFile)) >= 2));
            $pids = $this->readPids($pidFile);
            $secondPid = $pids[1];
            self::assertNotSame($firstPid, $secondPid);
            self::assertTrue($this->waitUntil(fn (): bool => !$this->isAlive($firstPid), 2.0));

            $log = (string) file_get_contents($logFile);
            self::assertStringContainsString('[dev-server] changed:', $log);
            self::assertStringContainsString('changed.php', $log);
            self::assertStringContainsString('restart #1', $log);

            posix_kill($supervisor['pid'], SIGHUP);

            self::assertTrue($this->waitUntil(fn (): bool => count($this->readPids($pidFile)) >= 3));
            $pids = $this->readPids($pidFile);
            $thirdPid = $pids[2];
            self::assertNotSame($secondPid, $thirdPid);
            self::assertTrue($this->waitUntil(fn (): bool => !$this->isAlive($secondPid), 2.0));
            self::assertStringContainsString('restart #2', (string) file_get_contents($logFile));

            posix_kill($supervisor['pid'], SIGTERM);
            $exitCode = $this->waitProcess($supervisor['process'], 4.0);

            self::assertSame(0, $exitCode);
            self::assertTrue($this->waitUntil(fn (): bool => !$this->isAlive($thirdPid), 2.0));

            $log = (string) file_get_contents($logFile);
            self::assertStringContainsString('received signal', $log);
            self::assertStringContainsString('stopped', $log);
        } finally {
            $status = proc_get_status($supervisor['process']);

            if ($status['running']) {
                posix_kill($supervisor['pid'], SIGKILL);
                $this->waitProcess($supervisor['process'], 1.0);
            }

            proc_close($supervisor['process']);

            foreach ($this->readPids($pidFile) as $pid) {
                if ($this->isAlive($pid)) {
                    posix_kill($pid, SIGKILL);
                }
            }
        }
    }

    #[Test]
    public function itRestartsCrashedProcessUntilMaxRestartsIsReached(): void
    {
        $logFile = $this->temp->path('crash.log');
        $script = $this->writeSupervisorScript($this->temp->path('supervisor.php'), [
            'command' => [PHP_BINARY, '-r', 'exit(5);'],
            'watchPaths' => [$this->temp->path()],
            'debounceMs' => 10,
            'restartOnCrash' => true,
            'maxRestarts' => 2,
            'restartDelayMs' => 5,
            'log' => $logFile,
        ]);
        $supervisor = $this->spawnSupervisor(
            $script,
            $this->temp->path('stdout.log'),
            $this->temp->path('stderr.log'),
        );

        try {
            $exitCode = $this->waitProcess($supervisor['process'], 6.0);

            self::assertSame(1, $exitCode);
            $log = (string) file_get_contents($logFile);
            self::assertStringContainsString('process exited with code 5', $log);
            self::assertStringContainsString('restart #1 (crash)', $log);
            self::assertStringContainsString('restart #2 (crash)', $log);
            self::assertStringContainsString('maximum restarts (2) reached', $log);
            self::assertSame(3, substr_count($log, 'started process'));
        } finally {
            $status = proc_get_status($supervisor['process']);

            if ($status['running']) {
                posix_kill($supervisor['pid'], SIGKILL);
                $this->waitProcess($supervisor['process'], 1.0);
            }

            proc_close($supervisor['process']);
        }
    }

    #[Test]
    public function itWaitsForChangesAfterCrashWhenCrashRestartIsDisabled(): void
    {
        $watchDir = $this->temp->mkdir('watch');
        $pidFile = $this->temp->path('pids.log');
        $logFile = $this->temp->path('waiting.log');
        $childCode = sprintf(
            'file_put_contents(%s, (string) getmypid() . PHP_EOL, FILE_APPEND); exit(0);',
            var_export($pidFile, true),
        );
        $script = $this->writeSupervisorScript($this->temp->path('supervisor.php'), [
            'command' => [PHP_BINARY, '-r', $childCode],
            'watchPaths' => [$watchDir],
            'debounceMs' => 20,
            'restartOnCrash' => false,
            'log' => $logFile,
        ]);
        $supervisor = $this->spawnSupervisor(
            $script,
            $this->temp->path('stdout.log'),
            $this->temp->path('stderr.log'),
        );
        $pids = [];

        try {
            self::assertTrue($this->waitUntil(
                fn (): bool => is_file($logFile)
                    && str_contains((string) file_get_contents($logFile), 'waiting for file changes'),
            ));
            self::assertTrue($this->waitUntil(fn (): bool => count($this->readPids($pidFile)) === 1));
            $pids = $this->readPids($pidFile);
            $status = proc_get_status($supervisor['process']);
            self::assertTrue($status['running']);

            file_put_contents($this->temp->path('watch/trigger.php'), '<?php');

            self::assertTrue($this->waitUntil(fn (): bool => count($this->readPids($pidFile)) >= 2));
            $pids = $this->readPids($pidFile);
            self::assertNotSame($pids[0], $pids[1]);
            self::assertStringContainsString('restart #1 (file change)', (string) file_get_contents($logFile));

            posix_kill($supervisor['pid'], SIGTERM);
            self::assertSame(0, $this->waitProcess($supervisor['process'], 4.0));
        } finally {
            $status = proc_get_status($supervisor['process']);

            if ($status['running']) {
                posix_kill($supervisor['pid'], SIGKILL);
                $this->waitProcess($supervisor['process'], 1.0);
            }

            proc_close($supervisor['process']);

            foreach ($this->readPids($pidFile) as $pid) {
                if ($this->isAlive($pid)) {
                    posix_kill($pid, SIGKILL);
                }
            }
        }
    }

    #[Test]
    public function itUsesInjectedWatcherAndProcessFactory(): void
    {
        $logs = [];
        $startedPids = [];
        $createdProcesses = [];

        $watcher = new class () implements FileWatcherInterface {
            public bool $closed = false;

            public ?DevServer $server = null;

            private int $calls = 0;

            public function nextBatch(float $timeoutSeconds): ?FileChangeBatch
            {
                $this->calls++;

                if ($this->calls === 1) {
                    return new FileChangeBatch([
                        new FileChange('/virtual/changed.php', FileChangeType::Modified),
                    ]);
                }

                $this->server?->stop();

                return null;
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };

        $factory = static function (string|array $command, DevServerOptions $options) use (&$startedPids, &$createdProcesses): ProcessInterface {
            $pid = 1000 + count($createdProcesses) + 1;
            $startedPids[] = $pid;
            $process = new class ($pid) implements ProcessInterface {
                private bool $running = true;

                private ?int $exitCode = null;

                public function __construct(private readonly int $pid)
                {
                }

                public function isRunning(): bool
                {
                    return $this->running;
                }

                public function getPid(): int
                {
                    return $this->pid;
                }

                public function sendSignal(int $signal): bool
                {
                    return $this->running;
                }

                public function stop(float $timeoutSeconds, ?int $signal = null): int
                {
                    $this->running = false;
                    $this->exitCode = 0;

                    return 0;
                }

                public function wait(): int
                {
                    return $this->exitCode ?? 0;
                }

                public function getExitCode(): ?int
                {
                    return $this->exitCode;
                }

                public function close(): void
                {
                    $this->running = false;
                }
            };
            $createdProcesses[] = $process;

            return $process;
        };

        $options = new DevServerOptions(
            watchPaths: [$this->temp->path()],
            debounceMs: 10,
        );

        $server = new DevServer(
            [PHP_BINARY, '-r', 'exit(0);'],
            $options,
            static function (string $message) use (&$logs): void {
                $logs[] = $message;
            },
            $watcher,
            $factory,
        );

        $watcher->server = $server;

        $exitCode = $server->run();

        self::assertSame(0, $exitCode);
        self::assertSame(1, $server->getRestartCount());
        self::assertSame([1001, 1002], $startedPids);
        self::assertCount(2, $createdProcesses);
        self::assertTrue($watcher->closed);
        self::assertNull($server->getPid());
        self::assertContains('[dev-server] changed: /virtual/changed.php (modified)', $logs);
        self::assertContains('[dev-server] restart #1 (file change)', $logs);
        self::assertContains('[dev-server] stopped', $logs);
    }

    #[Test]
    public function itRejectsEmptyCommand(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServer('', new DevServerOptions());
    }

    #[Test]
    public function itRejectsEmptyArrayCommand(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServer([], new DevServerOptions());
    }

    #[Test]
    public function itRejectsEmptyCommandArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DevServer([PHP_BINARY, ''], new DevServerOptions());
    }

    #[Test]
    public function itThrowsForMissingWatchPathOnRun(): void
    {
        $server = new DevServer(
            [PHP_BINARY, '-r', 'usleep(1000);'],
            new DevServerOptions(watchPaths: [$this->temp->path('missing')]),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Watch path does not exist');

        $server->run();
    }
}
