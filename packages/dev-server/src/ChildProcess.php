<?php

declare(strict_types=1);

namespace Renesans\DevServer;

use InvalidArgumentException;
use RuntimeException;

final class ChildProcess implements ProcessInterface
{
    private const string GROUP_BOOTSTRAP = <<<'PHP'
$sid = function_exists('posix_setsid') ? @posix_setsid() : false;
if (($sid === false || $sid < 0) && function_exists('posix_setpgid')) {
    @posix_setpgid(0, 0);
}
$command = $argv[1] ?? null;
if (!is_string($command) || $command === '' || !function_exists('pcntl_exec')) {
    exit(127);
}
pcntl_exec($command, array_slice($argv, 2));
exit(127);
PHP;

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

    private ?int $processGroupId = null;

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

        foreach ($env as $name => $value) {
            if (!self::isString($name) || $name === '' || !self::isString($value)) {
                throw new InvalidArgumentException('Environment variables must have non-empty string names and string values');
            }
        }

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
        $isolatedGroup = self::supportsProcessGroups();
        $launchCommand = $isolatedGroup ? self::wrapInProcessGroup($command) : $command;

        $pipes = [];
        // Process/signal may already have exited or be unavailable; failure is handled by caller.
        $process = @proc_open($launchCommand, $descriptors, $pipes, $workingDirectory, $processEnv);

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

        if ($isolatedGroup && $this->pid !== null) {
            $this->processGroupId = $this->pid;
        }
    }

    private static function supportsProcessGroups(): bool
    {
        return (function_exists('posix_setsid') || function_exists('posix_setpgid'))
            && function_exists('pcntl_exec');
    }

    /**
     * @param string|list<string> $command
     * @return list<string>
     */
    private static function wrapInProcessGroup(string|array $command): array
    {
        $arguments = ['--'];

        if (is_string($command)) {
            $arguments[] = '/bin/sh';
            $arguments[] = '-c';
            $arguments[] = $command;
        } else {
            foreach ($command as $part) {
                $arguments[] = $part;
            }
        }

        return [PHP_BINARY, '-r', self::GROUP_BOOTSTRAP, ...$arguments];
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
            if (!self::isString($part) || $part === '') {
                throw new InvalidArgumentException('Command arguments must be non-empty strings');
            }
        }
    }

    private static function isString(mixed $value): bool
    {
        return is_string($value);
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

        return $this->signalProcess($signal);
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
        if (!is_finite($timeoutSeconds) || $timeoutSeconds < 0.0) {
            throw new InvalidArgumentException('Timeout must be a finite number greater than or equal to 0');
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

        if ($this->process === null) {
            $this->close();

            return $this->exitCode ?? -1;
        }

        $this->signalProcess($signal);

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

        if ($this->running && is_resource($this->process)) {
            $this->signalProcess(SIGKILL);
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

        if (is_resource($this->process)) {
            if ($this->running) {
                $this->signalProcess(SIGKILL);
            }

            // Process/signal may already have exited or be unavailable; failure is handled by caller.
            @proc_close($this->process);
        }

        $this->process = null;
        $this->processGroupId = null;
        $this->running = false;
        $this->closed = true;
    }

    private function signalProcess(int $signal): bool
    {
        $group = $this->processGroupId;

        if ($group !== null && function_exists('posix_kill') && $this->trySignalGroup($group, $signal)) {
            return true;
        }

        if (!is_resource($this->process)) {
            return false;
        }

        return proc_terminate($this->process, $signal);
    }

    private function trySignalGroup(int $group, int $signal): bool
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return posix_kill(-$group, $signal);
        } finally {
            restore_error_handler();
        }
    }

    public function __destruct()
    {
        if ($this->closed) {
            return;
        }

        if ($this->running && is_resource($this->process)) {
            $this->signalProcess(SIGKILL);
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
