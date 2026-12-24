<?php

declare(strict_types=1);

namespace Renesans\DevServer\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\DevServer\ChildProcess;
use Renesans\DevServer\Tests\Support\TempDirectory;

final class ChildProcessTest extends TestCase
{
    private TempDirectory $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDirectory('process-');
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    private function waitUntil(callable $condition, float $timeoutSeconds = 2.0): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }

            usleep(10000);
        }

        return (bool) $condition();
    }

    #[Test]
    public function itRunsListCommandAndReturnsExitCode(): void
    {
        $process = new ChildProcess([PHP_BINARY, '-r', 'exit(7);']);
        $code = $process->wait();

        self::assertSame(7, $code);
        self::assertSame(7, $process->getExitCode());
        self::assertFalse($process->isRunning());
        $process->close();
    }

    #[Test]
    public function itRunsStringCommandThroughShell(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('exit(3);');
        $process = new ChildProcess($command);

        try {
            self::assertSame(3, $process->wait());
        } finally {
            $process->close();
        }
    }

    #[Test]
    public function itReportsPidAndRunningStateThenStops(): void
    {
        $process = new ChildProcess([PHP_BINARY, '-r', 'while (true) { usleep(100000); }']);

        try {
            self::assertTrue($process->isRunning());
            $pid = $process->getPid();
            self::assertIsInt($pid);
            self::assertGreaterThan(0, $pid);

            $code = $process->stop(1.0);
            self::assertFalse($process->isRunning());
            self::assertFalse(posix_kill($pid, 0) && $this->isAliveNotZombie($pid));
        } finally {
            $process->close();
        }
    }

    private function isAliveNotZombie(int $pid): bool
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

    #[Test]
    public function itSendsConfiguredTerminationSignalAndWaitsForGracefulExit(): void
    {
        $signalFile = $this->temp->path('signal.txt');
        $pidFile = $this->temp->path('pid.txt');
        $code = sprintf(
            <<<'PHP'
pcntl_async_signals(true);
pcntl_signal(SIGTERM, function (int $signal): void {
    file_put_contents(%s, (string) $signal);
    exit(0);
});
file_put_contents(%s, (string) getmypid());
while (true) { usleep(100000); }
PHP,
            var_export($signalFile, true),
            var_export($pidFile, true),
        );
        $process = new ChildProcess([PHP_BINARY, '-r', $code]);

        try {
            self::assertTrue($this->waitUntil(static fn (): bool => is_file($pidFile)));
            $started = microtime(true);
            $exitCode = $process->stop(2.0);

            self::assertSame(0, $exitCode);
            self::assertLessThan(1.5, microtime(true) - $started);
            self::assertSame('15', file_get_contents($signalFile));
        } finally {
            $process->close();
        }
    }

    #[Test]
    public function itFallsBackToSigkillWhenProcessIgnoresSigterm(): void
    {
        $pidFile = $this->temp->path('pid.txt');
        $code = sprintf(
            <<<'PHP'
pcntl_async_signals(true);
pcntl_signal(SIGTERM, SIG_IGN);
file_put_contents(%s, (string) getmypid());
while (true) { usleep(100000); }
PHP,
            var_export($pidFile, true),
        );
        $process = new ChildProcess([PHP_BINARY, '-r', $code]);

        try {
            self::assertTrue($this->waitUntil(static fn (): bool => is_file($pidFile)));
            $pid = $process->getPid();
            self::assertIsInt($pid);

            $started = microtime(true);
            $process->stop(0.25);
            $elapsed = microtime(true) - $started;

            self::assertGreaterThanOrEqual(0.2, $elapsed);
            self::assertLessThan(2.0, $elapsed);
            self::assertFalse($process->isRunning());
            self::assertFalse($this->isAliveNotZombie($pid));
        } finally {
            $process->close();
        }
    }

    #[Test]
    public function itRunsInOwnProcessGroupAndSigkillTerminatesDescendants(): void
    {
        $parentFile = $this->temp->path('parent.txt');
        $grandchildFile = $this->temp->path('grandchild.txt');
        $groupFile = $this->temp->path('group.txt');
        $code = sprintf(
            <<<'PHP'
pcntl_async_signals(true);
pcntl_signal(SIGTERM, SIG_IGN);
file_put_contents(%s, (string) getmypid());
file_put_contents(%s, posix_getpgrp() . ':' . getmypid());
$child = pcntl_fork();
if ($child === 0) {
    pcntl_signal(SIGTERM, SIG_IGN);
    file_put_contents(%s, (string) getmypid());
    while (true) { usleep(100000); }
}
while (true) { usleep(100000); }
PHP,
            var_export($parentFile, true),
            var_export($groupFile, true),
            var_export($grandchildFile, true),
        );
        $process = new ChildProcess([PHP_BINARY, '-r', $code]);
        $grandchildPid = null;

        try {
            self::assertTrue($this->waitUntil(static fn (): bool => is_file($grandchildFile)));
            self::assertTrue($this->waitUntil(static fn (): bool => is_file($groupFile)));
            $grandchildPid = (int) file_get_contents($grandchildFile);
            self::assertGreaterThan(0, $grandchildPid);
            self::assertTrue($this->isAliveNotZombie($grandchildPid));

            $parentPid = $process->getPid();
            self::assertIsInt($parentPid);
            self::assertSame($parentPid . ':' . $parentPid, file_get_contents($groupFile));

            $process->stop(0.25);

            self::assertFalse($process->isRunning());
            self::assertTrue($this->waitUntil(fn (): bool => !$this->isAliveNotZombie($grandchildPid)));
        } finally {
            if (is_int($grandchildPid) && $this->isAliveNotZombie($grandchildPid)) {
                @posix_kill($grandchildPid, SIGKILL);
            }
            $process->close();
        }
    }

    #[Test]
    public function itSendsSignalsToRunningProcess(): void
    {
        $signalFile = $this->temp->path('usr1.txt');
        $pidFile = $this->temp->path('pid.txt');
        $code = sprintf(
            <<<'PHP'
pcntl_async_signals(true);
pcntl_signal(SIGUSR1, function (int $signal): void {
    file_put_contents(%s, (string) $signal);
});
file_put_contents(%s, (string) getmypid());
while (true) { usleep(100000); }
PHP,
            var_export($signalFile, true),
            var_export($pidFile, true),
        );
        $process = new ChildProcess([PHP_BINARY, '-r', $code]);

        try {
            self::assertTrue($this->waitUntil(static fn (): bool => is_file($pidFile)));
            self::assertTrue($process->sendSignal(SIGUSR1));
            self::assertTrue($this->waitUntil(static fn (): bool => is_file($signalFile)));
            self::assertSame((string) SIGUSR1, file_get_contents($signalFile));
            $process->stop(1.0);
            self::assertFalse($process->sendSignal(SIGUSR1));
        } finally {
            $process->close();
        }
    }

    #[Test]
    public function itMergesEnvironmentAndInheritsParentVariables(): void
    {
        $resultFile = $this->temp->path('env.txt');
        $code = sprintf(
            'file_put_contents(%s, (getenv("CHILD_OVERRIDE") ?: "") . "|" . (getenv("PARENT_ONLY") ?: ""));',
            var_export($resultFile, true),
        );
        putenv('PARENT_ONLY=from-parent');
        putenv('CHILD_OVERRIDE=from-parent');

        try {
            $process = new ChildProcess(
                [PHP_BINARY, '-r', $code],
                null,
                ['CHILD_OVERRIDE' => 'overridden'],
                true,
            );
            self::assertSame(0, $process->wait());
            $process->close();
            self::assertSame('overridden|from-parent', file_get_contents($resultFile));
        } finally {
            putenv('PARENT_ONLY');
            putenv('CHILD_OVERRIDE');
        }
    }

    #[Test]
    public function itCanRunWithoutInheritedEnvironment(): void
    {
        $resultFile = $this->temp->path('isolated.txt');
        $code = sprintf(
            'file_put_contents(%s, (getenv("ONLY_CHILD") ?: "") . "|" . (getenv("PARENT_ONLY") ? "set" : "unset"));',
            var_export($resultFile, true),
        );
        putenv('PARENT_ONLY=from-parent');

        try {
            $process = new ChildProcess(
                [PHP_BINARY, '-r', $code],
                null,
                ['ONLY_CHILD' => 'yes'],
                false,
            );
            self::assertSame(0, $process->wait());
            $process->close();
            self::assertSame('yes|unset', file_get_contents($resultFile));
        } finally {
            putenv('PARENT_ONLY');
        }
    }

    #[Test]
    public function itRunsInConfiguredWorkingDirectory(): void
    {
        $resultFile = $this->temp->path('cwd.txt');
        $code = sprintf('file_put_contents(%s, getcwd() ?: "");', var_export($resultFile, true));
        $process = new ChildProcess(
            [PHP_BINARY, '-r', $code],
            $this->temp->path(),
        );

        try {
            self::assertSame(0, $process->wait());
        } finally {
            $process->close();
        }

        self::assertSame(realpath($this->temp->path()), file_get_contents($resultFile));
    }

    #[Test]
    public function itRejectsEmptyCommand(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Command cannot be empty');

        new ChildProcess('');
    }

    #[Test]
    public function itRejectsEmptyArrayCommand(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Command cannot be empty');

        new ChildProcess([]);
    }

    #[Test]
    public function itRejectsEmptyArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Command arguments must be non-empty strings');

        new ChildProcess([PHP_BINARY, '']);
    }

    #[Test]
    public function itRejectsMissingWorkingDirectory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Working directory does not exist');

        new ChildProcess([PHP_BINARY, '-v'], $this->temp->path('missing'));
    }

    #[Test]
    public function itRejectsNonResourceOutput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('stdout must be a stream resource or null');

        (new \ReflectionClass(ChildProcess::class))->newInstanceArgs(
            [[PHP_BINARY, '-v'], null, [], true, 'not-resource'],
        );
    }

    #[Test]
    public function itRejectsNegativeStopTimeout(): void
    {
        $process = new ChildProcess([PHP_BINARY, '-r', 'usleep(50000);']);

        try {
            $this->expectException(InvalidArgumentException::class);
            $process->stop(-1.0);
        } finally {
            $process->close();
        }
    }
}
