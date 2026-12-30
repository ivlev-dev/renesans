<?php

declare(strict_types=1);

namespace Renesans\DevServer;

use Closure;
use InvalidArgumentException;
use Throwable;

final class DevServer
{
    /**
     * @var Closure(string): void
     */
    private readonly Closure $writer;

    /**
     * @var Closure(string|list<string>, DevServerOptions): ProcessInterface
     */
    private readonly Closure $processFactory;

    private ?ProcessInterface $process = null;

    private ?FileWatcherInterface $watcher;

    private ?int $stopSignal = null;

    private bool $restartRequested = false;

    private int $starts = 0;

    private int $restarts = 0;

    /**
     * @param string|list<string> $command
     * @param (callable(string): void)|null $output
     * @param (callable(string|list<string>, DevServerOptions): ProcessInterface)|null $processFactory
     */
    public function __construct(
        private readonly string|array $command,
        private readonly DevServerOptions $options,
        ?callable $output = null,
        ?FileWatcherInterface $watcher = null,
        ?callable $processFactory = null,
    ) {
        if (is_string($command)) {
            if (trim($command) === '') {
                throw new InvalidArgumentException('Command cannot be empty');
            }
        } else {
            if ($command === []) {
                throw new InvalidArgumentException('Command cannot be empty');
            }

            foreach ($command as $part) {
                if (!self::isString($part) || $part === '') {
                    throw new InvalidArgumentException('Command arguments must be non-empty strings');
                }
            }
        }

        $writer = $output ?? static function (string $message): void {
            fwrite(\STDERR, $message . \PHP_EOL);
        };
        $this->writer = $writer instanceof Closure ? $writer : Closure::fromCallable($writer);

        $this->processFactory = $processFactory === null
            ? static function (string|array $cmd, DevServerOptions $opts): ProcessInterface {
                /** @var string|list<string> $cmd */
                return new ChildProcess(
                    $cmd,
                    $opts->workingDirectory,
                    $opts->env,
                    $opts->inheritEnv,
                );
            }
        : ($processFactory instanceof Closure ? $processFactory : Closure::fromCallable($processFactory));

        $this->watcher = $watcher;
    }

    public function run(): int
    {
        $paths = $this->options->watchPaths;

        if ($paths === []) {
            $cwd = getcwd();
            $paths = [$cwd === false ? '.' : $cwd];
        }

        $watcher = $this->watcher ?? new InotifyWatcher(
            $paths,
            $this->options->ignorePatterns,
            $this->options->extensions,
            $this->options->debounceMs,
        );
        $this->watcher = $watcher;

        $this->stopSignal = null;
        $this->restartRequested = false;
        $this->starts = 0;
        $this->restarts = 0;
        $this->process = null;

        $signalState = $this->installSignals();
        $exitCode = 0;

        try {
            if ($this->options->restartOnStart) {
                $this->startChild();
            } else {
                $this->log('waiting for changes...');
            }

            while ($this->stopSignal === null) {
                if ($this->restartRequested) {
                    $this->restartRequested = false;
                    $this->log('received SIGHUP, restarting...');

                    if (!$this->restartProcess('SIGHUP')) {
                        $exitCode = 1;

                        break;
                    }

                    continue;
                }

                $process = $this->process;

                if ($process !== null && !$process->isRunning()) {
                    $code = $process->wait();
                    $this->log(sprintf('process exited with code %d', $code));
                    $process->close();
                    $this->process = null;

                    if ($this->options->restartOnCrash && $this->stopSignal === null) {
                        if (!$this->restartProcess('crash')) {
                            $exitCode = 1;

                            break;
                        }

                        continue;
                    }

                    $this->log('waiting for file changes...');
                }

                $batch = $watcher->nextBatch(0.2);

                if ($this->stopSignal !== null) {
                    break;
                }

                if ($this->restartRequested) {
                    continue;
                }

                if ($batch === null || $batch->isEmpty()) {
                    continue;
                }

                foreach ($batch->changes as $change) {
                    $kind = $change->isDirectory ? $change->type->value . ', directory' : $change->type->value;
                    $this->log(sprintf('changed: %s (%s)', $change->path, $kind));
                }

                $this->log('restarting...');

                if (!$this->restartProcess('file change')) {
                    $exitCode = 1;

                    break;
                }
            }

            if ($this->stopSignal !== null) {
                $this->log(sprintf('received signal %d, stopping...', $this->stopSignal));
            }

            $this->stopChild();
            $this->log('stopped');
        } finally {
            if ($this->process !== null) {
                try {
                    $this->process->stop($this->options->stopTimeoutSeconds, $this->options->signal);
                    $this->process->close();
                } catch (Throwable) {
                    // Best-effort child process shutdown in finally; cleanup continues below.
                }

                $this->process = null;
            }

            $watcher->close();
            $this->watcher = null;
            $this->restoreSignals($signalState);
        }

        return $exitCode;
    }

    public function stop(): void
    {
        $this->stopSignal = $this->stopSignal ?? SIGTERM;
    }

    public function getRestartCount(): int
    {
        return $this->restarts;
    }

    public function getPid(): ?int
    {
        return $this->process?->getPid();
    }

    private static function isString(mixed $value): bool
    {
        return is_string($value);
    }

    private function startChild(): void
    {
        $factory = $this->processFactory;
        $process = $factory($this->command, $this->options);
        $this->process = $process;
        $this->starts++;

        $pid = $process->getPid();
        $this->log(sprintf('started process (pid %s)', $pid === null ? 'unknown' : (string) $pid));
    }

    private function restartProcess(string $reason): bool
    {
        $isRestart = $this->starts > 0;

        if (
            $isRestart
            && $this->options->maxRestarts !== null
            && $this->restarts >= $this->options->maxRestarts
        ) {
            $this->log(sprintf('maximum restarts (%d) reached, exiting', $this->options->maxRestarts));

            return false;
        }

        if ($isRestart && $this->options->clearScreen) {
            ($this->writer)("\033[2J\033[H");
        }

        if ($this->options->restartDelayMs > 0) {
            $this->sleepInterruptible($this->options->restartDelayMs / 1000.0);
        }

        $this->stopChild();

        if ($isRestart) {
            $this->restarts++;
            $this->log(sprintf('restart #%d (%s)', $this->restarts, $reason));
        } else {
            $this->log('starting process...');
        }

        $this->startChild();

        return true;
    }

    private function stopChild(): void
    {
        if ($this->process === null) {
            return;
        }

        $process = $this->process;
        $this->process = null;
        $process->stop($this->options->stopTimeoutSeconds, $this->options->signal);
        $process->close();
    }

    private function sleepInterruptible(float $seconds): void
    {
        $deadline = microtime(true) + $seconds;

        while ($this->stopSignal === null) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0.0) {
                break;
            }

            usleep((int) max(1, $remaining * 1_000_000));
        }
    }

    private function log(string $message): void
    {
        ($this->writer)('[dev-server] ' . $message);
    }

    /**
     * @return array{async: bool, handlers: array<int, mixed>}
     */
    private function installSignals(): array
    {
        $previousAsync = pcntl_async_signals();
        pcntl_async_signals(true);

        $handlers = [];

        foreach ([SIGINT, SIGTERM] as $signal) {
            $handlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (int $received): void {
                $this->stopSignal = $received;
            });
        }

        $handlers[SIGHUP] = pcntl_signal_get_handler(SIGHUP);
        pcntl_signal(SIGHUP, function (): void {
            $this->restartRequested = true;
        });

        return ['async' => $previousAsync, 'handlers' => $handlers];
    }

    /**
     * @param array{async: bool, handlers: array<int, mixed>} $state
     */
    private function restoreSignals(array $state): void
    {
        foreach ($state['handlers'] as $signal => $handler) {
            if (is_int($handler) || is_callable($handler)) {
                pcntl_signal($signal, $handler);
            } else {
                pcntl_signal($signal, SIG_DFL);
            }
        }

        pcntl_async_signals($state['async']);
    }
}
