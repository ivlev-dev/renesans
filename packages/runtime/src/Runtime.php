<?php

declare(strict_types=1);

namespace Renesans\Runtime;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

final class Runtime
{
    private const LOOP_SLEEP_US = 10000;

    private const IDLE_SLEEP_US = 50000;

    private const STOPPING_WAIT_RETRY_SECONDS = 0.05;

    private const MANAGED_SIGNALS = [\SIGTERM, \SIGINT, \SIGHUP, \SIGUSR1];

    private const MAX_PIPE_LINE_BYTES = 65536;

    private const MAX_PIPE_READ_CHUNKS = 16;

    /** @var (\Closure(int): mixed)|null */
    private readonly ?\Closure $workerFactory;

    /** @var (\Closure(mixed): WorkerInterface)|null */
    private readonly ?\Closure $workerAdapter;

    /** @var list<string>|null */
    private readonly ?array $workerCommand;

    private readonly RuntimeOptions $options;

    /** @var (\Closure(string, string, array<string, mixed>): void)|null */
    private readonly ?\Closure $logger;

    /** @var array<int, WorkerProcess> */
    private array $workers = [];

    /** @var array<int, resource> */
    private array $pipes = [];

    /** @var array<int, string> */
    private array $pipeBuffers = [];

    /** @var array<int, int> */
    private array $restartCounts = [];

    /** @var array<int, float> */
    private array $pendingStarts = [];

    /** @var array<int, float> */
    private array $pendingRetire = [];

    private int $generation = 1;

    private bool $running = false;

    private bool $shuttingDown = false;

    private int $exitCode = 0;

    private int $shutdownSignal = 0;

    private bool $reloadSignal = false;

    private bool $reloadTlsSignal = false;

    private bool $reloadActive = false;

    private bool $pendingReload = false;

    private float $reloadDeadline = 0.0;

    /** @var array<int, int> */
    private array $reloadAttempts = [];

    /** @var array<int, true> */
    private array $failedReloadSlots = [];

    /** @var array<int, bool> */
    private array $suppressedRestartSlots = [];

    private float $memoryCheckAt = 0.0;

    /**
     * @param callable(int): mixed|string|list<string> $worker
     * @param LoggerInterface|callable(string, string, array<string, mixed>): void|null $logger
     * @param (callable(mixed): mixed)|null $workerAdapter необязательный адаптер результата фабрики (например, HttpServer/TcpServer -> WorkerInterface)
     */
    public function __construct(
        callable|string|array $worker,
        ?RuntimeOptions $options = null,
        LoggerInterface|callable|null $logger = null,
        ?callable $workerAdapter = null,
    ) {
        $this->workerAdapter = $workerAdapter === null ? null : \Closure::fromCallable($workerAdapter);
        if (\is_string($worker)) {
            if (\trim($worker) === '') {
                throw new InvalidArgumentException('Worker command cannot be empty');
            }

            $this->workerCommand = ['/bin/sh', '-c', $worker];
            $this->workerFactory = null;
        } elseif (\is_array($worker)) {
            if ($worker === []) {
                throw new InvalidArgumentException('Worker command must be a non-empty list of non-empty strings');
            }

            foreach ($worker as $part) {
                if (!\is_string($part) || $part === '') {
                    throw new InvalidArgumentException('Worker command must be a non-empty list of non-empty strings');
                }
            }

            /** @var list<non-empty-string> $worker */
            $this->workerCommand = $worker;
            $this->workerFactory = null;
        } else {
            $this->workerFactory = \Closure::fromCallable($worker);
            $this->workerCommand = null;
        }

        $this->options = $options ?? new RuntimeOptions();

        if ($logger instanceof LoggerInterface) {
            $this->logger = static function (string $level, string $message, array $context) use ($logger): void {
                $logger->log($level, $message, $context);
            };
        } elseif ($logger !== null) {
            $this->logger = \Closure::fromCallable($logger);
        } else {
            $this->logger = null;
        }
    }

    public function getOptions(): RuntimeOptions
    {
        return $this->options;
    }

    public function getGeneration(): int
    {
        return $this->generation;
    }

    /**
     * @return list<WorkerProcess>
     */
    public function getWorkers(): array
    {
        return \array_values($this->workers);
    }

    public function run(): int
    {
        if ($this->running) {
            throw new \LogicException('Runtime is already running');
        }

        $this->running = true;
        $this->shuttingDown = false;
        $this->exitCode = 0;
        $this->shutdownSignal = 0;
        $this->reloadSignal = false;
        $this->reloadTlsSignal = false;
        $this->reloadActive = false;
        $this->pendingReload = false;
        $this->reloadDeadline = 0.0;
        $this->reloadAttempts = [];
        $this->failedReloadSlots = [];
        $this->suppressedRestartSlots = [];
        $this->workers = [];
        $this->restartCounts = [];
        $this->pendingStarts = [];
        $this->pendingRetire = [];
        $this->generation = 1;
        $this->memoryCheckAt = 0.0;

        $signalState = $this->installSignals();

        try {
            for ($slot = 0; $slot < $this->options->workers; $slot++) {
                $this->spawnWorker($slot, $this->generation);
            }

            while (true) {
                $this->processSignals();

                $this->readPipes();
                $this->reapWorkers();

                if ($this->shuttingDown) {
                    $this->enforceStopDeadlines();

                    if ($this->workers === []) {
                        break;
                    }

                    $this->sleepLoop();
                    continue;
                }

                $this->enforceReloadDeadline();
                $this->processPendingStarts();
                $this->processPendingRetire();
                $this->enforceStopDeadlines();
                $this->enforceStartupDeadlines();
                $this->checkMemory();
                $this->checkReloadCompletion();

                if ($this->workers === [] && $this->pendingStarts === []) {
                    $this->requestShutdown(1);
                }

                $this->sleepLoop();
            }
        } finally {
            $this->cleanupWorkers();
            $this->closeAllPipes();
            $this->restoreSignals($signalState);
            $this->running = false;
        }

        return $this->exitCode;
    }

    public function stop(int $exitCode = 0): void
    {
        $this->shutdownSignal = \SIGTERM;
        $this->exitCode = $exitCode;
    }

    private function processSignals(): void
    {
        if ($this->shutdownSignal !== 0 && !$this->shuttingDown) {
            $signal = $this->shutdownSignal;
            $this->shutdownSignal = 0;
            $this->log('info', 'received signal, stopping', ['signal' => $signal]);
            $this->requestShutdown($this->exitCode);
        }

        if ($this->reloadSignal && !$this->shuttingDown) {
            $this->reloadSignal = false;
            $this->handleReload();
        }

        if ($this->reloadTlsSignal && !$this->shuttingDown) {
            $this->reloadTlsSignal = false;
            $this->reloadTlsInPlace();
        }
    }

    private function requestShutdown(int $exitCode): void
    {
        if ($this->shuttingDown) {
            return;
        }

        $this->shuttingDown = true;
        $this->exitCode = $exitCode;
        $this->pendingStarts = [];
        $this->pendingRetire = [];
        $now = \microtime(true);

        foreach ($this->workers as $worker) {
            if ($worker->getStatus() === WorkerStatus::Exited) {
                continue;
            }

            $worker->setStatus(WorkerStatus::Stopping);
            $worker->setStopDeadline($now + $this->options->gracefulTimeout);
            $this->signalWorker($worker, \SIGTERM);
        }

        $this->log('info', 'stopping workers', ['count' => \count($this->workers)]);
    }

    private function handleReload(): void
    {
        if ($this->shuttingDown) {
            return;
        }

        if ($this->reloadActive) {
            $this->pendingReload = true;

            return;
        }

        $this->beginReload();
    }

    private function beginReload(): void
    {
        $now = \microtime(true);
        $this->generation++;
        $this->reloadActive = true;
        $this->pendingReload = false;
        $this->reloadDeadline = $now + $this->options->reloadTimeout;
        $this->reloadAttempts = [];
        $this->failedReloadSlots = [];
        $this->suppressedRestartSlots = [];
        $this->pendingStarts = [];
        $this->pendingRetire = [];
        $this->log('info', 'reload started', ['generation' => $this->generation]);

        for ($slot = 0; $slot < $this->options->workers; $slot++) {
            $this->spawnWorker($slot, $this->generation);
        }

        $this->checkReloadCompletion();
    }

    private function checkReloadCompletion(): void
    {
        if (!$this->reloadActive || $this->shuttingDown) {
            return;
        }

        foreach ($this->workers as $worker) {
            if (
                $worker->getGeneration() < $this->generation
                && !isset($this->failedReloadSlots[$worker->getId()])
            ) {
                return;
            }
        }

        if ($this->pendingStarts !== [] || $this->pendingRetire !== []) {
            return;
        }

        for ($slot = 0; $slot < $this->options->workers; $slot++) {
            if (isset($this->failedReloadSlots[$slot])) {
                continue;
            }

            $target = $this->findTargetWorker($slot);

            if ($target === null || !$target->isReady()) {
                return;
            }
        }

        $this->reloadActive = false;
        $this->reloadDeadline = 0.0;
        $this->reloadAttempts = [];
        $this->failedReloadSlots = [];
        $this->suppressedRestartSlots = [];
        $this->log('info', 'reload complete', ['generation' => $this->generation]);

        if ($this->pendingReload) {
            $this->pendingReload = false;
            $this->beginReload();
        }
    }

    private function reloadTlsInPlace(): void
    {
        $signaled = 0;

        foreach ($this->workers as $worker) {
            if ($worker->getStatus() !== WorkerStatus::Ready) {
                continue;
            }

            $this->signalWorker($worker, \SIGUSR1);
            $signaled++;
        }

        $this->log('info', 'tls reload signaled', ['workers' => $signaled]);
    }

    private function spawnWorker(int $slot, int $generation): void
    {
        $pair = $this->createPipe();
        [$read, $write] = $pair;
        $pid = \pcntl_fork();

        if ($pid === -1) {
            \fclose($read);
            \fclose($write);

            throw new RuntimeException('Failed to fork worker process');
        }

        if ($pid === 0) {
            \fclose($read);
            $this->runChild($slot, $generation, $write);
        }

        \fclose($write);
        \stream_set_blocking($read, false);

        $now = \microtime(true);
        $worker = new WorkerProcess($slot, $pid, $generation, $now);
        $worker->setStartupDeadline($now + $this->options->startupTimeout);
        $this->workers[$pid] = $worker;
        $this->pipes[$pid] = $read;
        $this->pipeBuffers[$pid] = '';
        $this->log('info', 'worker started', [
            'worker' => $slot,
            'pid' => $pid,
            'generation' => $generation,
        ]);
    }

    /**
     * @param resource $write
     */
    private function runChild(int $slot, int $generation, mixed $write): never
    {
        foreach ($this->pipes as $pipe) {
            if (\is_resource($pipe)) {
                \fclose($pipe);
            }
        }

        $this->pipes = [];
        $this->pipeBuffers = [];
        $this->workers = [];
        $this->resetChildSignals();

        if (\function_exists('posix_setsid')) {
            self::quietInt(fn (): int => \posix_setsid());
        } elseif (\function_exists('posix_setpgid')) {
            self::quietBool(fn (): bool => \posix_setpgid(0, 0));
        }

        \putenv('RENESANS_WORKER_ID=' . $slot);
        \putenv('RENESANS_WORKER_GENERATION=' . $generation);

        if ($this->workerFactory === null) {
            $this->runCommandChild($slot, $generation, $write);
        }

        try {
            $worker = $this->createWorker(\Closure::fromCallable($this->workerFactory)($slot));
            $worker->start();
        } catch (Throwable $error) {
            self::writePipe($write, "ERR " . \str_replace("\n", ' ', $error->getMessage()) . "\n");
            \fclose($write);
            \fwrite(\STDERR, '[runtime] worker start failed: ' . $error->getMessage() . \PHP_EOL);
            exit(1);
        }

        self::writePipe($write, "READY\n");
        \fclose($write);

        try {
            $worker->run();
            exit(0);
        } catch (Throwable $error) {
            \fwrite(\STDERR, '[runtime] worker failed: ' . $error->getMessage() . \PHP_EOL);
            exit(1);
        }
    }

    /**
     * @param resource $write
     */
    private function runCommandChild(int $slot, int $generation, mixed $write): never
    {
        $command = $this->workerCommand ?? [];
        $readyFile = self::readyFilePath((int) \getmypid(), $slot);
        self::quietBool(fn (): bool => \unlink($readyFile));
        \putenv('RENESANS_READY_FILE=' . $readyFile);

        if (\function_exists('pcntl_async_signals')) {
            \pcntl_async_signals(true);
        }

        foreach (self::MANAGED_SIGNALS as $signal) {
            self::quietBool(fn (): bool => \pcntl_signal($signal, static function (): void {
            }));
        }

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = (static function () use (&$pipes, $command, $descriptors): mixed {
            set_error_handler(static function (): bool {
                return true;
            });

            try {
                return \proc_open($command, $descriptors, $pipes);
            } finally {
                restore_error_handler();
            }
        })();

        if (!\is_resource($process)) {
            self::quietBool(fn (): bool => \unlink($readyFile));
            self::writePipe($write, "ERR failed to start worker command\n");
            \fclose($write);
            exit(127);
        }

        $pipesOut = [];
        foreach ($pipes as $index => $pipe) {
            if (\is_resource($pipe)) {
                \stream_set_blocking($pipe, false);
                $pipesOut[$index] = $pipe;
            }
        }

        $readySent = false;
        $errorSent = false;
        $lastError = null;
        $lineBuffers = [1 => '', 2 => ''];
        $startedAt = \microtime(true);
        $fallbackSeconds = $this->options->commandReadyFallback;
        $fallbackAt = $fallbackSeconds !== null ? $startedAt + $fallbackSeconds : null;
        $lastSocketCheck = 0.0;
        $commandPid = null;
        $exitCode = 0;

        while (true) {
            $status = \proc_get_status($process);
            $commandPid ??= $status['pid'] > 0 ? (int) $status['pid'] : null;
            $this->pumpCommandPipes($pipesOut, $lineBuffers, $write, $lastError, $readySent, $errorSent);

            if (!$status['running']) {
                $exitCode = $status['exitcode'] >= 0 ? (int) $status['exitcode'] : 0;
                break;
            }

            if (!$readySent) {
                if (\is_file($readyFile)) {
                    $content = \trim((string) self::quietStringOrFalse(fn (): string|false => \file_get_contents($readyFile)));
                    self::quietBool(fn (): bool => \unlink($readyFile));

                    if (\str_starts_with($content, 'ERR ')) {
                        $lastError = \substr($content, 4);
                        $this->sendCommandError($write, $lastError, $errorSent);
                    } else {
                        self::writePipe($write, "READY\n");
                        $readySent = true;
                    }
                }

                if (!$readySent) {
                    $now = \microtime(true);
                    if ($now - $lastSocketCheck >= 0.05 && $commandPid !== null) {
                        $lastSocketCheck = $now;

                        if (self::commandHasListeningSocket($commandPid)) {
                            self::writePipe($write, "READY\n");
                            $readySent = true;
                        }
                    }
                }

                if (!$readySent && $fallbackAt !== null && \microtime(true) >= $fallbackAt) {
                    $this->log('warning', 'command worker marked ready without confirmation', [
                        'worker' => $slot,
                        'pid' => (int) \getmypid(),
                        'generation' => $generation,
                        'fallback_seconds' => $fallbackSeconds,
                    ]);
                    self::writePipe($write, "READY\n");
                    $readySent = true;
                }
            }

            \usleep(5000);
        }

        $this->pumpCommandPipes($pipesOut, $lineBuffers, $write, $lastError, $readySent, $errorSent);

        foreach ($pipesOut as $pipe) {
            if (\is_resource($pipe)) {
                self::quietBool(fn (): bool => \fclose($pipe));
            }
        }

        $closedCode = self::quietInt(fn (): int => \proc_close($process));
        if ($exitCode === 0 && $closedCode !== -1) {
            $exitCode = $closedCode;
        }

        self::quietBool(fn (): bool => \unlink($readyFile));

        if (!$readySent) {
            $message = $lastError ?? ('command exited with code ' . $exitCode . ' before becoming ready');
            $this->sendCommandError($write, $message, $errorSent);
        }

        \fclose($write);
        exit($exitCode);
    }

    /**
     * @param array<int, resource> $pipes
     * @param array<int, string> $lineBuffers
     * @param resource $write
     */
    private function pumpCommandPipes(
        array &$pipes,
        array &$lineBuffers,
        mixed $write,
        ?string &$lastError,
        bool &$readySent,
        bool &$errorSent,
    ): void {
        foreach ([1 => \STDOUT, 2 => \STDERR] as $index => $target) {
            $pipe = $pipes[$index] ?? null;

            if (!\is_resource($pipe)) {
                unset($pipes[$index]);
                continue;
            }

            while (true) {
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
                $chunk = @\fread($pipe, 8192);

                if ($chunk === false || $chunk === '') {
                    break;
                }

                self::quietIntOrFalse(fn (): int|false => \fwrite($target, $chunk));
                $lineBuffers[$index] .= $chunk;
                $this->scanCommandLines($lineBuffers[$index], $write, $lastError, $readySent, $errorSent);
            }

            if (\feof($pipe)) {
                if ($lineBuffers[$index] !== '') {
                    $lineBuffers[$index] .= "\n";
                    $this->scanCommandLines($lineBuffers[$index], $write, $lastError, $readySent, $errorSent);
                }

                self::quietBool(fn (): bool => \fclose($pipe));
                unset($pipes[$index]);
            } elseif (\strlen($lineBuffers[$index]) > self::MAX_PIPE_LINE_BYTES) {
                $lineBuffers[$index] = \substr($lineBuffers[$index], -self::MAX_PIPE_LINE_BYTES);
            }
        }
    }

    /**
     * @param resource $write
     */
    private function scanCommandLines(
        string &$buffer,
        mixed $write,
        ?string &$lastError,
        bool &$readySent,
        bool &$errorSent,
    ): void {
        while (($position = \strpos($buffer, "\n")) !== false) {
            $line = \trim(\substr($buffer, 0, $position));
            $buffer = \substr($buffer, $position + 1);

            if ($line === '') {
                continue;
            }

            if ($line === 'READY' && !$readySent) {
                self::writePipe($write, "READY\n");
                $readySent = true;
                continue;
            }

            if (\str_starts_with($line, 'ERR ')) {
                $lastError = \substr($line, 4);
                $this->sendCommandError($write, $lastError, $errorSent);
                continue;
            }

            if (self::isPortConflictError($line)) {
                $lastError = $line;
                $this->sendCommandError($write, $line, $errorSent);
            }
        }
    }

    /**
     * @param resource $write
     */
    private function sendCommandError(mixed $write, string $message, bool &$errorSent): void
    {
        if ($errorSent) {
            return;
        }

        $errorSent = true;
        self::writePipe($write, 'ERR ' . \str_replace("\n", ' ', $message) . "\n");
    }

    private static function readyFilePath(int $pid, int $slot): string
    {
        return \sys_get_temp_dir() . '/renesans-runtime-ready-' . $pid . '-' . $slot . '.ready';
    }

    private static function commandHasListeningSocket(int $pid): bool
    {
        if (!\is_dir('/proc')) {
            return false;
        }

        $inodes = [];

        foreach (['/proc/net/tcp', '/proc/net/tcp6'] as $table) {
            $contents = self::quietStringOrFalse(fn (): string|false => \file_get_contents($table));
            if (!\is_string($contents)) {
                continue;
            }

            foreach (\explode("\n", $contents) as $line) {
                if ($line === '' || \str_starts_with($line, '  sl')) {
                    continue;
                }

                $fields = \preg_split('/\s+/', \trim($line));
                if (!\is_array($fields) || \count($fields) < 10 || $fields[3] !== '0A') {
                    continue;
                }

                if (\ctype_digit($fields[9])) {
                    $inodes[$fields[9]] = true;
                }
            }
        }

        $unixContents = self::quietStringOrFalse(fn (): string|false => \file_get_contents('/proc/net/unix'));

        if (\is_string($unixContents)) {
            foreach (\explode("\n", $unixContents) as $line) {
                if ($line === '' || \str_starts_with($line, 'Num')) {
                    continue;
                }

                $fields = \preg_split('/\s+/', \trim($line));

                if (!\is_array($fields) || \count($fields) < 7 || $fields[3] !== '00010000') {
                    continue;
                }

                if (\ctype_digit($fields[6])) {
                    $inodes[$fields[6]] = true;
                }
            }
        }

        if ($inodes === []) {
            return false;
        }

        $queue = [$pid];
        $seen = [];
        $scanned = 0;

        while ($queue !== [] && $scanned < 64) {
            $current = \array_shift($queue);
            if (isset($seen[$current])) {
                continue;
            }

            $seen[$current] = true;
            $scanned++;

            $children = self::quietStringOrFalse(fn (): string|false => \file_get_contents('/proc/' . $current . '/task/' . $current . '/children'));
            if (\is_string($children)) {
                foreach (\preg_split('/\s+/', \trim($children)) ?: [] as $child) {
                    if (\ctype_digit($child)) {
                        $queue[] = (int) $child;
                    }
                }
            }

            $fds = self::quietMixed(fn (): mixed => \glob('/proc/' . $current . '/fd/*'));
            if (!\is_array($fds)) {
                continue;
            }

            foreach ($fds as $fdPath) {
                $target = self::quietStringOrFalse(fn (): string|false => \readlink($fdPath));
                if (!\is_string($target) || !\str_starts_with($target, 'socket:[')) {
                    continue;
                }

                $inode = \substr($target, 8, -1);
                if (isset($inodes[$inode])) {
                    return true;
                }
            }
        }

        return false;
    }

    private function createWorker(mixed $result): WorkerInterface
    {
        if ($result instanceof WorkerInterface) {
            return $result;
        }

        if ($this->workerAdapter !== null) {
            $adapted = ($this->workerAdapter)($result);

            if ($adapted instanceof WorkerInterface) {
                return $adapted;
            }

            throw new RuntimeException('Worker adapter must return WorkerInterface');
        }

        throw new RuntimeException(
            'Worker factory must return WorkerInterface or be paired with a worker adapter callback (fourth constructor argument)',
        );
    }

    private function readPipes(): void
    {
        $pids = \array_keys($this->pipes);

        foreach ($pids as $pid) {
            $pipe = $this->pipes[$pid] ?? null;

            if (!\is_resource($pipe)) {
                $this->closePipe($pid);

                continue;
            }

            $chunks = 0;

            while ($chunks < self::MAX_PIPE_READ_CHUNKS) {
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
                $chunk = @\fread($pipe, 8192);

                if ($chunk === false || $chunk === '') {
                    break;
                }

                $chunks++;
                $this->pipeBuffers[$pid] = ($this->pipeBuffers[$pid] ?? '') . $chunk;

                if (\strlen($this->pipeBuffers[$pid]) > self::MAX_PIPE_LINE_BYTES && \strpos($this->pipeBuffers[$pid], "\n") === false) {
                    $this->handlePipeOverflow($pid);
                    continue 2;
                }
            }

            $buffer = $this->pipeBuffers[$pid] ?? '';
            $overflow = false;

            while (($position = \strpos($buffer, "\n")) !== false) {
                if ($position > self::MAX_PIPE_LINE_BYTES) {
                    $overflow = true;
                    break;
                }

                $line = \trim(\substr($buffer, 0, $position));
                $buffer = \substr($buffer, $position + 1);

                if ($line !== '') {
                    $this->handlePipeLine($pid, $line);
                }
            }

            if ($overflow || \strlen($buffer) > self::MAX_PIPE_LINE_BYTES) {
                $this->handlePipeOverflow($pid);
                continue;
            }

            $this->pipeBuffers[$pid] = $buffer;

            if (\feof($pipe)) {
                $this->closePipe($pid);
            }
        }
    }

    private function handlePipeOverflow(int $pid): void
    {
        $worker = $this->workers[$pid] ?? null;

        if ($worker instanceof WorkerProcess) {
            $worker->setLastError('IPC buffer limit exceeded');
            $this->log('error', 'worker IPC buffer limit exceeded', [
                'worker' => $worker->getId(),
                'pid' => $pid,
            ]);
            $this->signalWorker($worker, \SIGKILL);
        }

        $this->closePipe($pid);
    }

    private function handlePipeLine(int $pid, string $line): void
    {
        $worker = $this->workers[$pid] ?? null;

        if ($worker === null) {
            return;
        }

        if ($line === 'READY') {
            if ($worker->getStatus() === WorkerStatus::Starting) {
                $worker->setStatus(WorkerStatus::Ready);
                $this->log('info', 'worker ready', [
                    'worker' => $worker->getId(),
                    'pid' => $pid,
                    'generation' => $worker->getGeneration(),
                ]);

                if ($worker->getGeneration() === $this->generation) {
                    $this->stopRetiringInSlot($worker->getId());
                }

                $this->checkReloadCompletion();
            }

            return;
        }

        if (\str_starts_with($line, 'ERR ')) {
            $message = \substr($line, 4);
            $worker->setLastError($message);
            $this->log('error', 'worker error', [
                'worker' => $worker->getId(),
                'pid' => $pid,
                'message' => $message,
            ]);
        }
    }

    private function processPendingRetire(): void
    {
        $now = \microtime(true);

        foreach ($this->pendingRetire as $slot => $at) {
            if ($at > $now) {
                continue;
            }

            unset($this->pendingRetire[$slot]);
            $this->stopRetiringInSlot($slot);
            $this->checkReloadCompletion();
        }
    }

    private function stopRetiringInSlot(int $slot): bool
    {
        $now = \microtime(true);
        $stopped = false;

        foreach ($this->workers as $worker) {
            if (
                $worker->getId() !== $slot
                || $worker->getGeneration() >= $this->generation
                || $worker->isStopping()
                || $worker->getStatus() === WorkerStatus::Exited
            ) {
                continue;
            }

            $worker->setStatus(WorkerStatus::Stopping);
            $worker->setStopDeadline($now + $this->options->gracefulTimeout);
            $this->signalWorker($worker, \SIGTERM);
            $stopped = true;
            $this->log('info', 'stopping retiring worker', [
                'worker' => $slot,
                'pid' => $worker->getPid(),
                'generation' => $worker->getGeneration(),
            ]);
        }

        return $stopped;
    }

    private function reapWorkers(): void
    {
        while (true) {
            $status = 0;
            $pid = \pcntl_waitpid(-1, $status, \WNOHANG);

            if ($pid <= 0) {
                break;
            }

            $worker = $this->workers[$pid] ?? null;

            if ($worker === null) {
                continue;
            }

            unset($this->workers[$pid]);
            $this->closePipe($pid);
            $worker->setStatus(WorkerStatus::Exited);

            $exitCode = self::decodeExitCode($status);
            $this->log('info', 'worker exited', [
                'worker' => $worker->getId(),
                'pid' => $pid,
                'code' => $exitCode,
                'generation' => $worker->getGeneration(),
            ]);

            $this->handleWorkerExit($worker, $exitCode);
        }
    }

    private function handleWorkerExit(WorkerProcess $worker, int $exitCode): void
    {
        if ($this->shuttingDown) {
            return;
        }

        $slot = $worker->getId();

        if ($worker->getGeneration() < $this->generation) {
            if ($this->suppressedRestartSlots[$slot] ?? false) {
                $this->restoreSuppressedSlot($slot);
            }

            $this->checkReloadCompletion();

            return;
        }

        if ($this->suppressedRestartSlots[$slot] ?? false) {
            if ($this->hasActiveOlderWorkerInSlot($slot)) {
                if ($worker->getGeneration() === $this->generation) {
                    return;
                }
            } else {
                unset($this->suppressedRestartSlots[$slot]);
            }
        }

        if ($worker->isMemoryRestart()) {
            $this->log('warning', 'restarting worker after memory limit', [
                'worker' => $slot,
                'memory_mb' => \round($worker->getMemoryMb(), 2),
            ]);
            $this->pendingStarts[$slot] = \microtime(true);

            return;
        }

        if ($this->reloadActive && $worker->getGeneration() === $this->generation) {
            if (self::isPortConflictError($worker->getLastError())) {
                $this->stopRetiringInSlot($slot);
            }

            $this->reloadAttempts[$slot] = ($this->reloadAttempts[$slot] ?? 0) + 1;
            $attempts = $this->reloadAttempts[$slot];
            $now = \microtime(true);
            $deadlineReached = $this->reloadDeadline > 0.0 && $now >= $this->reloadDeadline;

            if ($deadlineReached) {
                $this->abortReload('timeout');

                return;
            }

            if ($attempts >= $this->options->maxReloadAttempts) {
                $this->failedReloadSlots[$slot] = true;

                if (\count($this->failedReloadSlots) >= $this->options->workers) {
                    $this->abortReload('max_attempts');

                    return;
                }

                $this->suppressFailedSlot($slot);
                $this->log('error', 'reload slot failed after maximum attempts', [
                    'worker' => $slot,
                    'attempts' => $attempts,
                ]);
                $this->checkReloadCompletion();

                return;
            }
        }

        $uptime = \microtime(true) - $worker->getStartedAt();

        if ($this->options->restartResetSeconds > 0.0 && $uptime >= $this->options->restartResetSeconds) {
            $this->restartCounts[$slot] = 0;
        }

        $restarts = $this->restartCounts[$slot] ?? 0;

        if ($this->options->maxRestarts !== null && $restarts >= $this->options->maxRestarts) {
            $this->log('critical', 'maximum restarts reached', [
                'worker' => $slot,
                'max_restarts' => $this->options->maxRestarts,
            ]);
            $this->requestShutdown(1);

            return;
        }

        $this->restartCounts[$slot] = $restarts + 1;
        $delay = $this->computeBackoff($restarts);
        $this->pendingStarts[$slot] = \microtime(true) + $delay;
        $this->log('warning', 'worker crashed, scheduling restart', [
            'worker' => $slot,
            'code' => $exitCode,
            'restart' => $restarts + 1,
            'delay' => $delay,
        ]);
    }

    private function processPendingStarts(): void
    {
        $now = \microtime(true);

        foreach ($this->pendingStarts as $slot => $startAt) {
            if ($startAt > $now) {
                continue;
            }

            if ($this->findTargetWorker($slot) !== null) {
                unset($this->pendingStarts[$slot]);

                continue;
            }

            if ($this->hasStoppingOlderWorkerInSlot($slot)) {
                $this->pendingStarts[$slot] = $now + self::STOPPING_WAIT_RETRY_SECONDS;

                continue;
            }

            unset($this->pendingStarts[$slot]);
            $this->spawnWorker($slot, $this->generation);
        }
    }

    private function enforceStopDeadlines(): void
    {
        $now = \microtime(true);

        foreach ($this->workers as $worker) {
            if ($worker->getStatus() !== WorkerStatus::Stopping || $worker->isKillSent()) {
                continue;
            }

            if ($worker->getStopDeadline() <= 0.0 || $now < $worker->getStopDeadline()) {
                continue;
            }

            $worker->markKillSent();
            $this->signalWorker($worker, \SIGKILL);
            $this->log('warning', 'worker did not stop in time, killed', [
                'worker' => $worker->getId(),
                'pid' => $worker->getPid(),
            ]);
        }
    }

    private function enforceStartupDeadlines(): void
    {
        $now = \microtime(true);

        foreach ($this->workers as $worker) {
            if ($worker->getStatus() !== WorkerStatus::Starting || $worker->isKillSent()) {
                continue;
            }

            $deadline = $worker->getStartupDeadline();

            if ($deadline <= 0.0) {
                $deadline = $worker->getStartedAt() + $this->options->startupTimeout;
            }

            if ($now < $deadline) {
                continue;
            }

            $slot = $worker->getId();
            $worker->setStatus(WorkerStatus::Stopping);
            $worker->setStopDeadline($now + $this->options->gracefulTimeout);
            $worker->markKillSent();
            $this->signalWorker($worker, \SIGKILL);
            $this->log('error', 'worker startup timed out, killed', [
                'worker' => $slot,
                'pid' => $worker->getPid(),
            ]);
        }
    }

    private function enforceReloadDeadline(): void
    {
        if (!$this->reloadActive || $this->shuttingDown) {
            return;
        }

        if ($this->reloadDeadline <= 0.0 || \microtime(true) < $this->reloadDeadline) {
            return;
        }

        $this->abortReload('timeout');
    }

    private function abortReload(string $reason): void
    {
        if (!$this->reloadActive) {
            return;
        }

        $this->reloadActive = false;
        $this->pendingReload = false;
        $this->reloadDeadline = 0.0;
        $attempts = \array_sum($this->reloadAttempts);
        $this->reloadAttempts = [];
        $this->failedReloadSlots = [];
        $this->suppressFailedReloadSlots();

        $this->log('error', $reason === 'timeout' ? 'reload timed out' : 'reload aborted after maximum attempts', [
            'generation' => $this->generation,
            'reason' => $reason,
            'attempts' => $attempts,
        ]);
    }

    private function suppressFailedReloadSlots(): void
    {
        for ($slot = 0; $slot < $this->options->workers; $slot++) {
            $this->suppressFailedSlot($slot);
        }
    }

    private function suppressFailedSlot(int $slot): void
    {
        $now = \microtime(true);
        $oldActive = $this->hasActiveOlderWorkerInSlot($slot);
        $current = $this->findTargetWorker($slot);

        if ($oldActive && ($current === null || !$current->isReady())) {
            $this->suppressedRestartSlots[$slot] = true;
            unset($this->pendingStarts[$slot], $this->pendingRetire[$slot]);

            foreach ($this->workers as $worker) {
                if ($worker->getId() !== $slot || $worker->getGeneration() !== $this->generation) {
                    continue;
                }

                if ($worker->isReady() || $worker->getStatus() === WorkerStatus::Exited) {
                    continue;
                }

                if ($worker->getStatus() !== WorkerStatus::Stopping) {
                    $worker->setStatus(WorkerStatus::Stopping);
                    $worker->setStopDeadline($now);
                }

                if (!$worker->isKillSent()) {
                    $worker->markKillSent();
                    $this->signalWorker($worker, \SIGKILL);
                }
            }

            return;
        }

        if (!$oldActive && $current === null && !isset($this->pendingStarts[$slot])) {
            $this->pendingStarts[$slot] = $now;
        }
    }

    private function restoreSuppressedSlot(int $slot): void
    {
        unset($this->suppressedRestartSlots[$slot]);

        if ($this->shuttingDown) {
            return;
        }

        if ($this->findTargetWorker($slot) === null) {
            $this->pendingStarts[$slot] = \microtime(true);
        }
    }

    private function hasActiveOlderWorkerInSlot(int $slot): bool
    {
        foreach ($this->workers as $worker) {
            if (
                $worker->getId() === $slot
                && $worker->getGeneration() < $this->generation
                && !$worker->isStopping()
                && $worker->getStatus() !== WorkerStatus::Exited
            ) {
                return true;
            }
        }

        return false;
    }

    private function hasStoppingOlderWorkerInSlot(int $slot): bool
    {
        foreach ($this->workers as $worker) {
            if (
                $worker->getId() === $slot
                && $worker->getGeneration() < $this->generation
                && $worker->isStopping()
                && $worker->getStatus() !== WorkerStatus::Exited
            ) {
                return true;
            }
        }

        return false;
    }

    private static function isPortConflictError(?string $error): bool
    {
        if ($error === null) {
            return false;
        }

        $normalized = \strtolower($error);

        foreach (['address already in use', 'eaddrinuse', 'failed to bind', 'bind failed'] as $needle) {
            if (\str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function checkMemory(): void
    {
        $limit = $this->options->memoryLimitMb;

        if ($limit === null) {
            return;
        }

        $now = \microtime(true);

        if ($now < $this->memoryCheckAt) {
            return;
        }

        $this->memoryCheckAt = $now + $this->options->memoryCheckInterval;

        foreach ($this->workers as $worker) {
            if ($worker->getStatus() !== WorkerStatus::Ready || $worker->isStopping()) {
                continue;
            }

            $memoryMb = self::readProcessMemoryMb($worker->getPid());
            $worker->setMemoryMb($memoryMb);

            if ($memoryMb <= $limit) {
                continue;
            }

            $worker->markMemoryRestart();
            $worker->setStatus(WorkerStatus::Stopping);
            $worker->setStopDeadline($now + $this->options->gracefulTimeout);
            $this->signalWorker($worker, \SIGTERM);
            $this->log('warning', 'worker exceeded memory limit', [
                'worker' => $worker->getId(),
                'pid' => $worker->getPid(),
                'memory_mb' => \round($memoryMb, 2),
                'limit_mb' => $limit,
            ]);
        }
    }

    private function findTargetWorker(int $slot): ?WorkerProcess
    {
        foreach ($this->workers as $worker) {
            if (
                $worker->getId() === $slot
                && $worker->getGeneration() === $this->generation
                && $worker->getStatus() !== WorkerStatus::Exited
            ) {
                return $worker;
            }
        }

        return null;
    }

    private function signalWorker(WorkerProcess $worker, int $signal): void
    {
        $pid = $worker->getPid();
        $sent = self::quietBool(fn (): bool => \posix_kill(-$pid, $signal));

        if (!$sent) {
            self::quietBool(fn (): bool => \posix_kill($pid, $signal));
        }
    }

    private function computeBackoff(int $restartsSoFar): float
    {
        if ($this->options->restartBackoff <= 0.0) {
            return 0.0;
        }

        $exponent = \min($restartsSoFar, 30);
        $delay = $this->options->restartBackoff * (2 ** $exponent);

        return \min($this->options->maxRestartBackoff, $delay);
    }

    private static function decodeExitCode(int $status): int
    {
        if (\pcntl_wifexited($status)) {
            return (int) \pcntl_wexitstatus($status);
        }

        if (\pcntl_wifsignaled($status)) {
            return 128 + \pcntl_wtermsig($status);
        }

        return -1;
    }

    private static function readProcessMemoryMb(int $pid): float
    {
        $statusFile = '/proc/' . $pid . '/status';

        if (!\is_readable($statusFile)) {
            return 0.0;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $contents = @\file_get_contents($statusFile);

        if (!\is_string($contents)) {
            return 0.0;
        }

        if (\str_starts_with($contents, 'VmRSS:')) {
            $lineStart = 0;
        } else {
            $position = \strpos($contents, "\nVmRSS:");

            if ($position === false) {
                return 0.0;
            }

            $lineStart = $position + 1;
        }

        $length = \strlen($contents);
        $valueStart = $lineStart + 6;

        while ($valueStart < $length && ($contents[$valueStart] === ' ' || $contents[$valueStart] === "\t")) {
            $valueStart++;
        }

        $digits = \strspn($contents, '0123456789', $valueStart);

        if ($digits === 0) {
            return 0.0;
        }

        $value = (int) \substr($contents, $valueStart, $digits);

        return $value / 1024.0;
    }

    private function sleepLoop(): void
    {
        $sleepUs = self::IDLE_SLEEP_US;
        $now = \microtime(true);

        if ($this->reloadActive) {
            $sleepUs = self::LOOP_SLEEP_US;
        }

        foreach ($this->pendingStarts as $startAt) {
            $sleepUs = \min($sleepUs, \max(1, (int) (($startAt - $now) * 1_000_000)));
        }

        foreach ($this->pendingRetire as $retireAt) {
            $sleepUs = \min($sleepUs, \max(1, (int) (($retireAt - $now) * 1_000_000)));
        }

        if ($this->options->memoryLimitMb !== null && $this->memoryCheckAt > $now) {
            $sleepUs = \min($sleepUs, \max(1, (int) (($this->memoryCheckAt - $now) * 1_000_000)));
        }

        foreach ($this->workers as $worker) {
            $status = $worker->getStatus();

            if ($status === WorkerStatus::Starting) {
                $sleepUs = \min($sleepUs, self::LOOP_SLEEP_US);

                continue;
            }

            if ($status === WorkerStatus::Stopping && !$worker->isKillSent()) {
                $deadline = $worker->getStopDeadline();

                if ($deadline > 0.0) {
                    $sleepUs = \min($sleepUs, \max(1, (int) (($deadline - $now) * 1_000_000)));
                }
            }
        }

        \usleep(\max(1, $sleepUs));
    }

    private function cleanupWorkers(): void
    {
        $workers = $this->workers;
        $this->workers = [];

        foreach ($workers as $worker) {
            $pid = $worker->getPid();

            if ($worker->getStatus() !== WorkerStatus::Exited) {
                if (!self::quietBool(fn (): bool => \posix_kill(-$pid, \SIGKILL))) {
                    self::quietBool(fn (): bool => \posix_kill($pid, \SIGKILL));
                }
            }

            $status = 0;
            \pcntl_waitpid($pid, $status, 0);
        }
    }

    private function closePipe(int $pid): void
    {
        $pipe = $this->pipes[$pid] ?? null;

        if (\is_resource($pipe)) {
            \fclose($pipe);
        }

        unset($this->pipes[$pid], $this->pipeBuffers[$pid]);
    }

    private function closeAllPipes(): void
    {
        foreach (\array_keys($this->pipes) as $pid) {
            $this->closePipe($pid);
        }
    }

    /**
     * @return array{resource, resource}
     */
    private function createPipe(): array
    {
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $pair = @\stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);

        if ($pair === false) {
            throw new RuntimeException('Failed to create worker IPC pipe');
        }

        return [$pair[0], $pair[1]];
    }

    /**
     * @param resource $write
     */
    private static function writePipe(mixed $write, string $message): void
    {
        if (!\is_resource($write)) {
            return;
        }

        $offset = 0;
        $length = \strlen($message);

        while ($offset < $length) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @\fwrite($write, \substr($message, $offset));

            if ($written === false || $written === 0) {
                return;
            }

            $offset += $written;
        }
    }

    private function resetChildSignals(): void
    // Process/signal may already have exited or be unavailable; failure is handled by caller.
    {
        @\pcntl_async_signals(false);

        // Process/signal may already have exited or be unavailable; failure is handled by caller.
        foreach ([...self::MANAGED_SIGNALS, \SIGCHLD] as $signal) {
            @\pcntl_signal($signal, \SIG_DFL);
        }
    }

    /**
     * @return array{async: bool, handlers: array<int, mixed>}
     */
    private function installSignals(): array
    {
        $previousAsync = \pcntl_async_signals();
        \pcntl_async_signals(true);
        $handlers = [];

        foreach ([...self::MANAGED_SIGNALS, \SIGCHLD] as $signal) {
            $handlers[$signal] = \pcntl_signal_get_handler($signal);
        }

        foreach ([\SIGTERM, \SIGINT] as $signal) {
            \pcntl_signal($signal, function (int $received): void {
                $this->shutdownSignal = $received;
            });
        }

        \pcntl_signal(\SIGHUP, function (): void {
            $this->reloadSignal = true;
        });

        \pcntl_signal(\SIGUSR1, function (): void {
            $this->reloadTlsSignal = true;
        });

        \pcntl_signal(\SIGCHLD, static function (): void {
        });

        return ['async' => $previousAsync, 'handlers' => $handlers];
    }

    /**
     * @param array{async: bool, handlers: array<int, mixed>} $state
     */
    private function restoreSignals(array $state): void
    {
        foreach ($state['handlers'] as $signal => $handler) {
            // Process/signal may already have exited or be unavailable; failure is handled by caller.
            if (\is_int($handler) || \is_callable($handler)) {
                @\pcntl_signal($signal, $handler);
                // Process/signal may already have exited or be unavailable; failure is handled by caller.
            } else {
                @\pcntl_signal($signal, \SIG_DFL);
            }
        }

        \pcntl_async_signals($state['async']);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger === null) {
            return;
        }

        ($this->logger)($level, $message, $context);
    }

    private static function quietBool(callable $operation): bool
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return (bool) $operation();
        } finally {
            restore_error_handler();
        }
    }

    private static function quietInt(callable $operation): int
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_int($result) ? $result : 0;
        } finally {
            restore_error_handler();
        }
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_int($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }

    private static function quietMixed(callable $operation): mixed
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private static function quietStringOrFalse(callable $operation): string|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_string($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
