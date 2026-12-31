<?php

declare(strict_types=1);

namespace Renesans\Observability\Health;

use InvalidArgumentException;
use Renesans\Observability\Health\Internal\HealthCheckTimeoutException;
use Throwable;

final class HealthRegistry
{
    public const float DEFAULT_TIMEOUT_SECONDS = 5.0;

    /**
     * @var array<string, HealthCheckInterface>
     */
    private array $checks = [];

    private static int $handlerRefs = 0;

    /** @var mixed */
    private static mixed $previousHandler = null;

    private static ?bool $previousAsyncSignals = null;

    /** @var (\Closure(): void)|null */
    private static ?\Closure $installedHandler = null;

    private static bool $timeoutArmed = false;

    public function __construct(private readonly ?float $defaultTimeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS)
    {
        if ($defaultTimeoutSeconds !== null
            && (!is_finite($defaultTimeoutSeconds) || $defaultTimeoutSeconds <= 0.0)
        ) {
            throw new InvalidArgumentException('Health check timeout must be a finite positive number or null');
        }
    }

    public function register(HealthCheckInterface $check): self
    {
        $name = trim($check->name());

        if ($name === '') {
            throw new InvalidArgumentException('Health check name must not be empty');
        }

        if (isset($this->checks[$name])) {
            throw new InvalidArgumentException("Health check '$name' is already registered");
        }

        $this->checks[$name] = $check;

        return $this;
    }

    /**
     * @return list<HealthCheckInterface>
     */
    public function checks(): array
    {
        return array_values($this->checks);
    }

    public function runAll(?float $timeoutSeconds = null): HealthReport
    {
        $timeout = $timeoutSeconds ?? $this->defaultTimeoutSeconds;

        if ($timeout !== null && (!is_finite($timeout) || $timeout <= 0.0)) {
            throw new InvalidArgumentException('Health check timeout must be a finite positive number or null');
        }

        $results = [];
        $status = HealthStatus::Ok;
        $useSignals = $timeout !== null && $this->checks !== [] && self::canUseSignals();

        if ($useSignals) {
            self::acquireSignalHandler();
        }

        try {
            foreach ($this->checks as $name => $check) {
                $startedAt = hrtime(true);
                $result = $this->runCheck($check, $timeout, $startedAt, $useSignals);
                $results[$name] = $result;

                if ($result->status === HealthStatus::Fail) {
                    $status = HealthStatus::Fail;
                } elseif ($result->status === HealthStatus::Degraded && $status === HealthStatus::Ok) {
                    $status = HealthStatus::Degraded;
                }
            }
        } finally {
            if ($useSignals) {
                self::releaseSignalHandler();
            }
        }

        return new HealthReport($status, $results);
    }

    private static function canUseSignals(): bool
    {
        return function_exists('pcntl_signal')
            && function_exists('pcntl_alarm')
            && function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal_get_handler')
            && defined('SIGALRM');
    }

    private static function acquireSignalHandler(): void
    {
        if (self::$handlerRefs > 0) {
            self::$handlerRefs++;

            return;
        }

        self::$previousAsyncSignals = pcntl_async_signals();
        pcntl_async_signals(true);
        self::$previousHandler = pcntl_signal_get_handler(SIGALRM);
        $handler = self::$installedHandler ??= static function (): void {
            if (!self::$timeoutArmed) {
                return;
            }

            self::$timeoutArmed = false;

            throw new HealthCheckTimeoutException('Health check timed out');
        };
        pcntl_signal(SIGALRM, $handler);
        self::$handlerRefs = 1;
    }

    private static function releaseSignalHandler(): void
    {
        if (self::$handlerRefs <= 0) {
            return;
        }

        self::$handlerRefs--;

        if (self::$handlerRefs > 0) {
            return;
        }

        self::$timeoutArmed = false;
        pcntl_alarm(0);

        if (
            !defined('SIGALRM')
            || !function_exists('pcntl_sigprocmask')
        ) {
            self::leaveSafeSignalHandler();

            return;
        }

        $oldMask = [];
        $blocked = false;

        try {
            $blocked = pcntl_sigprocmask(SIG_BLOCK, [SIGALRM], $oldMask);
        } catch (Throwable) {
            error_clear_last();
        }

        if (!$blocked) {
            self::leaveSafeSignalHandler();

            return;
        }

        try {
            self::discardPendingAlarmAndRestoreHandler($oldMask);
        } finally {
            try {
                pcntl_sigprocmask(SIG_SETMASK, $oldMask);
            } catch (Throwable) {
                error_clear_last();
            }
        }
    }

    /**
     * @param array<int, int> $oldMask
     */
    private static function discardPendingAlarmAndRestoreHandler(array $oldMask): void
    {
        $handler = self::$installedHandler;
        $current = function_exists('pcntl_signal_get_handler')
            ? pcntl_signal_get_handler(SIGALRM)
            : null;
        $ownsHandler = $handler !== null && $current === $handler;

        pcntl_signal(SIGALRM, SIG_IGN);
        pcntl_sigprocmask(SIG_SETMASK, $oldMask);

        if ($ownsHandler) {
            $previous = self::$previousHandler;
            $restore = is_int($previous) || is_callable($previous) ? $previous : SIG_DFL;
            pcntl_signal(SIGALRM, $restore);
        } elseif (is_int($current) || is_callable($current)) {
            pcntl_signal(SIGALRM, $current);
        }

        if (self::$previousAsyncSignals !== null) {
            pcntl_async_signals(self::$previousAsyncSignals);
            self::$previousAsyncSignals = null;
        }

        self::$previousHandler = null;
    }

    private static function leaveSafeSignalHandler(): void
    {
        self::$timeoutArmed = false;

        if (self::$previousAsyncSignals !== null) {
            pcntl_async_signals(self::$previousAsyncSignals);
            self::$previousAsyncSignals = null;
        }

        self::$previousHandler = null;
    }

    private function armTimeout(float $timeout): ?int
    {
        self::$timeoutArmed = true;

        if ($timeout >= 1.0 && $timeout === floor($timeout)) {
            pcntl_alarm((int) $timeout);

            return null;
        }

        if (
            function_exists('pcntl_fork')
            && function_exists('pcntl_waitpid')
            && function_exists('posix_kill')
            && function_exists('posix_getpid')
        ) {
            $parentPid = getmypid();

            if (!is_int($parentPid)) {
                pcntl_alarm(max(1, (int) ceil($timeout)));

                return null;
            }

            $childPid = pcntl_fork();

            if ($childPid === 0) {
                usleep(max(1000, (int) round($timeout * 1_000_000)));
                posix_kill($parentPid, SIGALRM);
                posix_kill(posix_getpid(), 9);
                exit(0);
            }

            if ($childPid > 0) {
                return $childPid;
            }
        }

        pcntl_alarm(max(1, (int) ceil($timeout)));

        return null;
    }

    private function disarmTimeout(?int $childPid): void
    {
        self::$timeoutArmed = false;
        pcntl_alarm(0);

        if ($childPid !== null && $childPid > 0) {
            try {
                posix_kill($childPid, 9);
            } catch (Throwable) {
                error_clear_last();
            }

            try {
                $status = 0;
                pcntl_waitpid($childPid, $status);
            } catch (Throwable) {
                error_clear_last();
            }
        }
    }

    private function runCheck(
        HealthCheckInterface $check,
        ?float $timeout,
        int $startedAt,
        bool $useSignals,
    ): HealthCheckResult {
        $timedOut = false;
        $childPid = null;

        try {
            if ($useSignals && $timeout !== null) {
                $childPid = $this->armTimeout($timeout);
            }

            $result = $check->check();
        } catch (HealthCheckTimeoutException) {
            $timedOut = true;
            $result = HealthCheckResult::fail('Health check timed out');
        } catch (Throwable) {
            $result = HealthCheckResult::fail('Health check failed');
        } finally {
            if ($useSignals && $timeout !== null) {
                $this->disarmTimeout($childPid);
            }
        }

        $duration = (hrtime(true) - $startedAt) / 1_000_000_000;

        if ($timedOut || ($timeout !== null && $duration > $timeout)) {
            return HealthCheckResult::fail('Health check timed out', [], $duration);
        }

        return $result;
    }
}
