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

    private int $reloadAttempts = 0;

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
        $this->reloadAttempts = 0;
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
        $this->reloadAttempts = 0;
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
            if ($worker->getGeneration() < $this->generation) {
                return;
            }
        }

        if ($this->pendingStarts !== [] || $this->pendingRetire !== []) {
            return;
        }

        for ($slot = 0; $slot < $this->options->workers; $slot++) {
            $target = $this->findTargetWorker($slot);

            if ($target === null || !$target->isReady()) {
                return;
            }
        }

        $this->reloadActive = false;
        $this->reloadDeadline = 0.0;
        $this->reloadAttempts = 0;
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

        \putenv('RENESANS_WORKER_ID=' . $slot);
        \putenv('RENESANS_WORKER_GENERATION=' . $generation);

        if ($this->workerFactory === null) {
            self::writePipe($write, "READY\n");
            \fclose($write);

            $command = $this->workerCommand ?? [];

            if ($command !== []) {
                // Process/signal may already have exited or be unavailable; failure is handled by caller.
                $executable = \array_shift($command);
                @\pcntl_exec($executable, $command);
            }

            \fwrite(\STDERR, '[runtime] failed to exec worker command' . \PHP_EOL);
            exit(127);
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

            while (true) {
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
                $chunk = @\fread($pipe, 8192);

                if ($chunk === false || $chunk === '') {
                    break;
                }

                $this->pipeBuffers[$pid] = ($this->pipeBuffers[$pid] ?? '') . $chunk;
            }

            $buffer = $this->pipeBuffers[$pid] ?? '';

            while (($position = \strpos($buffer, "\n")) !== false) {
                $line = \trim(\substr($buffer, 0, $position));
                $buffer = \substr($buffer, $position + 1);

                if ($line !== '') {
                    $this->handlePipeLine($pid, $line);
                }
            }

            $this->pipeBuffers[$pid] = $buffer;

            if (\feof($pipe)) {
                $this->closePipe($pid);
            }
        }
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
                if ($this->workerFactory === null) {
                    $this->pendingRetire[$worker->getId()] = \microtime(true) + 0.15;
                } else {
                    $this->stopRetiringInSlot($worker->getId());
                    $this->checkReloadCompletion();
                }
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

            $this->reloadAttempts++;
            $now = \microtime(true);
            $deadlineReached = $this->reloadDeadline > 0.0 && $now >= $this->reloadDeadline;

            if ($deadlineReached || $this->reloadAttempts >= $this->options->maxReloadAttempts) {
                $this->abortReload($deadlineReached ? 'timeout' : 'max_attempts');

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

            if (
                $this->reloadActive
                && $worker->getGeneration() === $this->generation
                && $this->stopRetiringInSlot($slot)
            ) {
                $reloadRemaining = $this->reloadDeadline - $now;

                if ($reloadRemaining > 0.0) {
                    $grace = \min($this->options->startupTimeout, $reloadRemaining);
                    $worker->setStartupDeadline($now + $grace);

                    continue;
                }
            }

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
        $attempts = $this->reloadAttempts;
        $this->reloadAttempts = 0;
        $this->suppressFailedReloadSlots();

        $this->log('error', $reason === 'timeout' ? 'reload timed out' : 'reload aborted after maximum attempts', [
            'generation' => $this->generation,
            'reason' => $reason,
            'attempts' => $attempts,
        ]);
    }

    private function suppressFailedReloadSlots(): void
    {
        $now = \microtime(true);

        for ($slot = 0; $slot < $this->options->workers; $slot++) {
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

                continue;
            }

            if (!$oldActive && $current === null && !isset($this->pendingStarts[$slot])) {
                $this->pendingStarts[$slot] = $now;
            }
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
    // Process/signal may already have exited or be unavailable; failure is handled by caller.
    {
        @\posix_kill($worker->getPid(), $signal);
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

            // Process/signal may already have exited or be unavailable; failure is handled by caller.
            if ($worker->getStatus() !== WorkerStatus::Exited) {
                @\posix_kill($pid, \SIGKILL);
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
}
