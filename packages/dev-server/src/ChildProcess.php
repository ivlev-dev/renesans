<?php

declare(strict_types=1);

namespace Renesans\DevServer;

use InvalidArgumentException;
use RuntimeException;

final class ChildProcess implements ProcessInterface
{
    /**
     * @var resource|null
     */
    private mixed $process = null;

    /**
     * @var list<resource>
     */
    private array $pipes = [];

    private bool $running = false;

    private bool $closed = false;

    private ?int $pid = null;

    private ?int $exitCode = null;

    private bool $statusFinal = false;

    /**
     * @param string|list<string> $command
     * @param array<string, string> $env
     * @param resource|null $stdout
     * @param resource|null $stderr
     */
    public function __construct(
        private readonly string|array $command,
        ?string $workingDirectory = null,
        array $env = [],
        bool $inheritEnv = true,
        mixed $stdout = null,
        mixed $stderr = null,
    ) {
        self::validateCommand($command);

        if ($workingDirectory !== null && !is_dir($workingDirectory)) {
            throw new InvalidArgumentException(sprintf('Working directory does not exist: %s', $workingDirectory));
        }

        $descriptors = [
            0 => ['pipe', 'r'],
        ];

        if ($stdout !== null) {
            if (!is_resource($stdout)) {
                throw new InvalidArgumentException('stdout must be a stream resource or null');
            }

            $descriptors[1] = $stdout;
        }

        if ($stderr !== null) {
            if (!is_resource($stderr)) {
                throw new InvalidArgumentException('stderr must be a stream resource or null');
            }

            $descriptors[2] = $stderr;
        }

        $processEnv = self::buildEnv($env, $inheritEnv);

        $pipes = [];
        // Process/signal may already have exited or be unavailable; failure is handled by caller.
        $process = @proc_open($command, $descriptors, $pipes, $workingDirectory, $processEnv);

        if (!is_resource($process)) {
            throw new RuntimeException('Failed to start process');
        }

        $this->process = $process;

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
            unset($pipes[0]);
        }

        $remainingPipes = [];

        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                $remainingPipes[] = $pipe;
            }
        }

        $this->pipes = $remainingPipes;
        $this->refresh();
    }

    /**
     * @param string|list<string> $command
     */
    private static function validateCommand(string|array $command): void
    {
        if (is_string($command)) {
            if (trim($command) === '') {
                throw new InvalidArgumentException('Command cannot be empty');
            }

            return;
        }

        if ($command === []) {
            throw new InvalidArgumentException('Command cannot be empty');
        }

        foreach ($command as $part) {
            if ($part === '') {
                throw new InvalidArgumentException('Command arguments must be non-empty strings');
            }
        }
    }

    /**
     * @param array<string, string> $env
     * @return array<string, string>|null
     */
    private static function buildEnv(array $env, bool $inheritEnv): ?array
    {
        if ($env === []) {
            return $inheritEnv ? null : [];
        }

        $merged = $inheritEnv ? getenv() : [];

        foreach ($env as $name => $value) {
            $merged[$name] = $value;
        }

        return $merged;
    }

    public function isRunning(): bool
    {
        $this->refresh();

        return $this->running;
    }

    public function getPid(): ?int
    {
        $this->refresh();

        return $this->pid;
    }

    public function getExitCode(): ?int
    {
        $this->refresh();

        return $this->exitCode;
    }

    public function sendSignal(int $signal): bool
    {
        if ($signal <= 0) {
            throw new InvalidArgumentException('Signal must be a positive integer');
        }

        $this->refresh();

        if (!$this->running || $this->process === null) {
            return false;
        }

        // Process/signal may already have exited or be unavailable; failure is handled by caller.
        return @proc_terminate($this->process, $signal);
    }

    public function wait(): int
    {
        $delay = 500;

        while (true) {
            $this->refresh();

            if (!$this->running) {
                break;
            }

            usleep($delay);
            $delay = min($delay * 2, 5000);
        }

        return $this->exitCode ?? -1;
    }

    public function stop(float $timeoutSeconds, ?int $signal = null): int
    {
        if ($timeoutSeconds < 0.0) {
            throw new InvalidArgumentException('Timeout must be greater than or equal to 0');
        }

        if ($this->closed) {
            return $this->exitCode ?? -1;
        }

        $this->refresh();

        if (!$this->running) {
            $this->close();

            return $this->exitCode ?? -1;
        }

        $signal ??= SIGTERM;

        if ($signal <= 0) {
            throw new InvalidArgumentException('Signal must be a positive integer');
        }

        $process = $this->process;

        if ($process === null) {
            $this->close();

            return $this->exitCode ?? -1;
            // Process/signal may already have exited or be unavailable; failure is handled by caller.
        }

        @proc_terminate($process, $signal);

        $deadline = microtime(true) + $timeoutSeconds;
        $delay = 500;

        while (true) {
            $this->refresh();

            if (!$this->running) {
                break;
            }

            $remaining = $deadline - microtime(true);

            if ($remaining <= 0.0) {
                break;
            }

            usleep((int) min($delay, max(1.0, $remaining * 1_000_000)));
            $delay = min($delay * 2, 5000);
        }

        // Process/signal may already have exited or be unavailable; failure is handled by caller.
        if ($this->running && is_resource($this->process)) {
            @proc_terminate($this->process, SIGKILL);
            $delay = 500;

            while (true) {
                $this->refresh();

                if (!$this->running) {
                    break;
                }

                usleep($delay);
                $delay = min($delay * 2, 5000);
            }
        }

        $this->close();

        return $this->exitCode ?? -1;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        $this->pipes = [];

        // Process/signal may already have exited or be unavailable; failure is handled by caller.
        if (is_resource($this->process)) {
            @proc_close($this->process);
        }

        $this->process = null;
        $this->running = false;
        $this->closed = true;
    }

    public function __destruct()
    {
        if ($this->closed) {
            return;
        }

        // Process/signal may already have exited or be unavailable; failure is handled by caller.
        if ($this->running && is_resource($this->process)) {
            @proc_terminate($this->process, SIGKILL);
        }

        $this->close();
    }

    private function refresh(): void
    {
        if ($this->closed || !is_resource($this->process)) {
            $this->running = false;

            return;
        }

        if ($this->statusFinal) {
            $this->running = false;

            return;
        }

        $status = proc_get_status($this->process);

        if ($this->pid === null && $status['pid'] > 0) {
            $this->pid = $status['pid'];
        }

        if ($status['running']) {
            $this->running = true;

            return;
        }

        $this->running = false;
        $this->statusFinal = true;

        if ($this->exitCode === null) {
            $this->exitCode = $status['exitcode'];
        }
    }
}
