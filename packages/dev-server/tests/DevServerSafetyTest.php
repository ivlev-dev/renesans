<?php

declare(strict_types=1);

namespace Renesans\DevServer\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\DevServer\ChildProcess;
use Renesans\DevServer\DevServer;
use Renesans\DevServer\DevServerOptions;
use Renesans\DevServer\FileChange;
use Renesans\DevServer\FileChangeBatch;
use Renesans\DevServer\FileChangeType;
use Renesans\DevServer\FileWatcherInterface;
use Renesans\DevServer\InotifyWatcher;
use Renesans\DevServer\PathFilter;
use Renesans\DevServer\ProcessInterface;
use Renesans\DevServer\Tests\Support\TempDirectory;

final class DevServerSafetyTest extends TestCase
{
    private TempDirectory $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDirectory('dev-safety-');
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    #[Test]
    public function singleFileWatchSurvivesAtomicReplaceAndDeleteRecreate(): void
    {
        $file = $this->temp->write('bootstrap.php', '<?php');
        $watcher = new InotifyWatcher([$file], [], ['php'], 20);

        try {
            $tempFile = $file . '.tmp';
            \file_put_contents($tempFile, '<?php // replaced');
            \rename($tempFile, $file);
            $first = $watcher->nextBatch(2.0);
            self::assertNotNull($first);
            self::assertContains($file, $first->paths());

            \file_put_contents($file, '<?php // changed again');
            $second = $watcher->nextBatch(2.0);
            self::assertNotNull($second);
            self::assertContains($file, $second->paths());

            \unlink($file);
            $third = $watcher->nextBatch(2.0);
            self::assertNotNull($third);
            self::assertContains($file, $third->paths());

            \file_put_contents($file, '<?php // recreated');
            $fourth = $watcher->nextBatch(2.0);
            self::assertNotNull($fourth);
            self::assertContains($file, $fourth->paths());

            \file_put_contents($file, '<?php // final');
            $fifth = $watcher->nextBatch(2.0);
            self::assertNotNull($fifth);
            self::assertContains($file, $fifth->paths());
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function rootDirectoryWatchSurvivesDeleteAndRecreate(): void
    {
        $root = $this->temp->mkdir('watched');
        $this->temp->write('watched/a.php', '<?php');
        $watcher = new InotifyWatcher([$root], [], ['php'], 20);

        try {
            \unlink($root . '/a.php');
            \rmdir($root);
            $deleted = $watcher->nextBatch(2.0);
            self::assertNotNull($deleted);
            self::assertContains($root, $deleted->paths());

            \mkdir($root, 0700, true);
            $added = $watcher->nextBatch(2.0);
            self::assertNotNull($added);
            self::assertContains($root, $added->paths());

            \file_put_contents($root . '/b.php', '<?php');
            $created = $watcher->nextBatch(2.0);
            self::assertNotNull($created);
            self::assertContains($root . '/b.php', $created->paths());

            \file_put_contents($root . '/b.php', '<?php // changed');
            $changed = $watcher->nextBatch(2.0);
            self::assertNotNull($changed);
            self::assertContains($root . '/b.php', $changed->paths());
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function externalSymlinkIsNotTraversed(): void
    {
        $project = $this->temp->mkdir('project');
        $external = $this->temp->mkdir('external');
        \symlink($external, $project . '/link');
        $watcher = new InotifyWatcher([$project], [], ['php'], 20);

        try {
            \file_put_contents($external . '/outside.php', '<?php');
            self::assertNull($watcher->nextBatch(0.15));

            \file_put_contents($project . '/inside.php', '<?php');
            $batch = $watcher->nextBatch(2.0);
            self::assertNotNull($batch);
            self::assertSame([$project . '/inside.php'], $batch->paths());
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function queueOverflowProducesSyntheticChange(): void
    {
        $root = $this->temp->mkdir('overflow');
        $watcher = new InotifyWatcher([$root], [], ['php'], 20);

        try {
            $method = new \ReflectionMethod(InotifyWatcher::class, 'processEvent');
            $change = $method->invoke($watcher, -1, \IN_Q_OVERFLOW, '');
            self::assertInstanceOf(FileChange::class, $change);
            self::assertSame($root, $change->path);
        } finally {
            $watcher->close();
        }
    }

    #[Test]
    public function signalInterruptionDoesNotFinishDebounceEarly(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill') || !\defined('SIGUSR1')) {
            $this->markTestSkipped('pcntl/posix are required');
        }

        $file = $this->temp->write('debounce.php', '<?php');
        $watcher = new InotifyWatcher([$this->temp->path()], [], ['php'], 250);
        $previous = \pcntl_signal_get_handler(\SIGUSR1);
        \pcntl_signal(\SIGUSR1, static function (): void {
        });

        try {
            \file_put_contents($file, '<?php // change');
            $child = \pcntl_fork();

            if ($child === 0) {
                \usleep(40000);
                \posix_kill(\posix_getppid(), \SIGUSR1);
                exit(0);
            }

            $started = \microtime(true);
            $batch = $watcher->nextBatch(2.0);
            $elapsed = \microtime(true) - $started;
            self::assertNotNull($batch);
            self::assertContains($file, $batch->paths());
            self::assertGreaterThanOrEqual(0.2, $elapsed);

            if ($child > 0) {
                $status = 0;
                \pcntl_waitpid($child, $status, 0);
            }
        } finally {
            \pcntl_signal(\SIGUSR1, self::signalHandlerOrDefault($previous));
            $watcher->close();
        }
    }

    private static function signalHandlerOrDefault(mixed $handler): int|callable
    {
        return \is_int($handler) || \is_callable($handler) ? $handler : \SIG_DFL;
    }

    #[Test]
    public function devServerCanRunAgainAfterWatcherWasClosed(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix are required');
        }

        $watchDir = $this->temp->mkdir('watch');
        $this->temp->write('watch/a.php', '<?php');
        $fakeWatcher = new class () implements FileWatcherInterface {
            public ?DevServer $server = null;

            private int $calls = 0;

            public function nextBatch(float $timeoutSeconds): ?FileChangeBatch
            {
                $this->calls++;

                if ($this->calls === 1) {
                    return new FileChangeBatch([new FileChange('/virtual/a.php', FileChangeType::Modified)]);
                }

                $this->server?->stop();

                return null;
            }

            public function close(): void
            {
            }
        };
        $factory = static fn (string|array $command, DevServerOptions $options): ProcessInterface => new class () implements ProcessInterface {
            private bool $running = true;

            private ?int $exitCode = null;

            public function isRunning(): bool
            {
                return $this->running;
            }

            public function getPid(): int
            {
                return 9999;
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
        $server = new DevServer(
            [\PHP_BINARY, '-r', 'usleep(1000);'],
            new DevServerOptions(watchPaths: [$watchDir], debounceMs: 20),
            static function (string $message): void {
            },
            $fakeWatcher,
            $factory,
        );
        $fakeWatcher->server = $server;
        self::assertSame(0, $server->run());

        $child = \pcntl_fork();

        if ($child === 0) {
            \usleep(60000);
            \posix_kill(\posix_getppid(), \SIGTERM);
            exit(0);
        }

        try {
            self::assertSame(0, (new \ReflectionMethod($server, 'run'))->invoke($server));
        } finally {
            if ($child > 0) {
                $status = 0;
                \pcntl_waitpid($child, $status, 0);
            }
        }
    }

    #[Test]
    public function optionsAndFiltersRejectNonFiniteAndInvalidInputs(): void
    {
        foreach ([\NAN, \INF, -\INF, 0.0] as $timeout) {
            try {
                new DevServerOptions(stopTimeoutSeconds: $timeout);
                self::fail('Accepted invalid stop timeout');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            (new \ReflectionClass(DevServerOptions::class))->newInstanceArgs([[123]]);
            self::fail('Accepted non-string watch path');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            (new \ReflectionClass(DevServerOptions::class))->newInstanceArgs([
                [],
                ['vendor', 'node_modules', '.git', '.phpunit.cache'],
                ['php'],
                150,
                0,
                5.0,
                \SIGTERM,
                null,
                ['KEY' => 123],
            ]);
            self::fail('Accepted non-string env value');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            new PathFilter(['/app'], ['[z-a]']);
            self::fail('Accepted invalid glob range');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            (new \ReflectionClass(ChildProcess::class))->newInstanceArgs([[\PHP_BINARY, 123]]);
            self::fail('Accepted non-string command argument');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $process = new ChildProcess([\PHP_BINARY, '-r', 'usleep(10000);']);

        try {
            $process->stop(\INF);
            self::fail('Accepted infinite stop timeout');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        } finally {
            $process->close();
        }
    }
}
