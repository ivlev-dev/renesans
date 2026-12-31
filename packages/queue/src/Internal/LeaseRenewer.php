<?php

declare(strict_types=1);

namespace Renesans\Queue\Internal;

use InvalidArgumentException;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Future;
use Renesans\Queue\ClockInterface;
use Renesans\Queue\QueueLeaseRenewalInterface;
use Renesans\Queue\QueueMessage;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class LeaseRenewer
{
    private const float MIN_SYNC_INTERVAL_SECONDS = 0.05;

    private const float MAX_SYNC_INTERVAL_SECONDS = 5.0;

    private const float SYNC_INTERVAL_DIVISOR = 5.0;

    private static int $nextSchedulerId = 0;

    /**
     * @var array<int, array{renewer: LeaseRenewer, due: float, interval: float}>
     */
    private static array $scheduled = [];

    /** @var (\Closure(): void)|null */
    private static ?\Closure $signalHandler = null;

    /** @var mixed */
    private static mixed $previousSignalHandler = null;

    private static ?bool $previousAsyncSignals = null;

    private static ?int $timerPid = null;

    /** @var resource|null */
    private static mixed $timerSocket = null;

    private static bool $shutdownRegistered = false;

    private ?CancellationSource $cancellation = null;

    /** @var Future<mixed>|null */
    private ?Future $future = null;

    private bool $started = false;

    private bool $signalMode = false;

    private float $renewalInterval = 1.0;

    private int $schedulerId = 0;

    /** @var (\Closure(\Throwable): void)|null */
    private readonly ?\Closure $onError;

    public function __construct(
        private readonly QueueLeaseRenewalInterface $driver,
        private readonly QueueMessage $message,
        private readonly ClockInterface $clock,
        private readonly int $visibilityTimeout,
        ?callable $onError = null,
    ) {
        if ($this->visibilityTimeout < 1) {
            throw new InvalidArgumentException('Visibility timeout must be at least 1 second');
        }

        $this->onError = $onError === null ? null : \Closure::fromCallable($onError);
    }

    public function start(): void
    {
        if ($this->started) {
            return;
        }

        $this->started = true;

        if (Coroutine::getCurrent() === null) {
            $this->startScheduledRenewal();

            return;
        }

        $interval = max(0.02, min($this->visibilityTimeout / 10.0, 5.0));
        $this->renewalInterval = $interval;
        $source = new CancellationSource();
        $token = $source->getToken();
        $this->cancellation = $source;
        $driver = $this->driver;
        $message = $this->message;
        $clock = $this->clock;
        $timeout = $this->visibilityTimeout;
        $onError = $this->onError;

        $this->future = async(static function () use (
            $interval,
            $token,
            $driver,
            $message,
            $clock,
            $timeout,
            $onError,
        ): void {
            try {
                while (!$token->isCancelled()) {
                    delay($interval, $token);

                    try {
                        $driver->renew($message, $clock->now(), $timeout);
                    } catch (\Throwable $error) {
                        self::reportError($onError, $error);
                    }
                }
            } catch (OperationCancelledException) {
                return;
            } catch (\Throwable $error) {
                self::reportError($onError, $error);

                return;
            }
        });
    }

    public function stop(): void
    {
        if (!$this->started) {
            return;
        }

        if ($this->signalMode) {
            $this->stopScheduledRenewal();

            return;
        }

        $this->started = false;
        $cancellation = $this->cancellation;
        $future = $this->future;
        $this->cancellation = null;
        $this->future = null;

        if ($cancellation !== null) {
            try {
                $cancellation->cancel();
            } catch (\Throwable $error) {
                self::reportError($this->onError, $error);
            }
        }

        if ($future !== null) {
            try {
                $future->await();
            } catch (OperationCancelledException) {
                $this->future = null;
            } catch (\Throwable $error) {
                self::reportError($this->onError, $error);
            }
        }
    }

    public function getRenewalInterval(): float
    {
        return $this->renewalInterval;
    }

    public static function hasPendingSignal(): bool
    {
        return self::$pendingSignal;
    }

    public static function dispatchPending(): void
    {
        self::$pendingSignal = false;

        if (self::$scheduled === []) {
            return;
        }

        $now = microtime(true);

        foreach (array_keys(self::$scheduled) as $id) {
            $entry = self::$scheduled[$id];

            if ($now < $entry['due']) {
                continue;
            }

            self::$scheduled[$id]['due'] = $now + $entry['interval'];
            $entry['renewer']->renewLease();
        }

        self::updateTimerDeadline();
    }

    public function __destruct()
    {
        if ($this->signalMode) {
            $this->stopScheduledRenewal();
        }
    }

    private function startScheduledRenewal(): void
    {
        $this->signalMode = true;
        $this->renewalInterval = max(
            self::MIN_SYNC_INTERVAL_SECONDS,
            min($this->visibilityTimeout * (1.0 / self::SYNC_INTERVAL_DIVISOR), self::MAX_SYNC_INTERVAL_SECONDS),
        );
        $this->schedulerId = ++self::$nextSchedulerId;
        self::$scheduled[$this->schedulerId] = [
            'renewer' => $this,
            'due' => microtime(true) + $this->renewalInterval,
            'interval' => $this->renewalInterval,
        ];
        self::installSignalHandler();
        self::startTimerProcess();
        self::updateTimerDeadline();
    }

    private function stopScheduledRenewal(): void
    {
        $this->signalMode = false;
        $this->started = false;
        unset(self::$scheduled[$this->schedulerId]);
        $this->schedulerId = 0;

        if (self::$scheduled === []) {
            self::stopTimerAndReleaseSignalHandler();

            return;
        }

        self::updateTimerDeadline();
    }

    private function renewLease(): void
    {
        if (!$this->started || !$this->signalMode) {
            return;
        }

        try {
            $this->driver->renew($this->message, $this->clock->now(), $this->visibilityTimeout);
        } catch (\Throwable $error) {
            self::reportError($this->onError, $error);
        }
    }

    private static function installSignalHandler(): void
    {
        if (self::$signalHandler !== null) {
            return;
        }

        if (
            !\function_exists('pcntl_signal')
            || !\function_exists('pcntl_async_signals')
            || !\function_exists('pcntl_signal_get_handler')
            || !\defined('SIGUSR2')
        ) {
            return;
        }

        self::$previousAsyncSignals = \pcntl_async_signals();
        \pcntl_async_signals(true);
        self::$previousSignalHandler = \pcntl_signal_get_handler(\SIGUSR2);
        $handler = static function (): void {
            self::$pendingSignal = true;
        };
        self::$signalHandler = $handler;
        \pcntl_signal(\SIGUSR2, $handler);
    }

    private static function stopTimerAndReleaseSignalHandler(): void
    {
        if (
            !\defined('SIGUSR2')
            || !\function_exists('pcntl_signal')
            || !\function_exists('pcntl_sigprocmask')
        ) {
            self::stopTimerProcess();
            self::leaveSafeSignalHandler();

            return;
        }

        $oldMask = [];
        $blocked = false;

        try {
            $blocked = \pcntl_sigprocmask(\SIG_BLOCK, [\SIGUSR2], $oldMask);
        } catch (\Throwable) {
            \error_clear_last();
        }

        if (!$blocked) {
            self::stopTimerProcess();
            self::leaveSafeSignalHandler();

            return;
        }

        try {
            self::stopTimerProcess();
            self::discardPendingSignalAndRestoreHandler($oldMask);
        } finally {
            try {
                \pcntl_sigprocmask(\SIG_SETMASK, $oldMask);
            } catch (\Throwable) {
                \error_clear_last();
            }
        }
    }

    /**
     * @param array<int, int> $oldMask
     */
    private static function discardPendingSignalAndRestoreHandler(array $oldMask): void
    {
        $handler = self::$signalHandler;
        $current = \function_exists('pcntl_signal_get_handler')
            ? \pcntl_signal_get_handler(\SIGUSR2)
            : null;
        $ownsHandler = $handler !== null && $current === $handler;

        \pcntl_signal(\SIGUSR2, \SIG_IGN);
        self::$pendingSignal = false;
        \pcntl_sigprocmask(\SIG_SETMASK, $oldMask);

        if ($ownsHandler) {
            $previous = self::$previousSignalHandler;
            $restore = \is_int($previous) || \is_callable($previous) ? $previous : \SIG_DFL;
            \pcntl_signal(\SIGUSR2, $restore);
        } elseif (\is_int($current) || \is_callable($current)) {
            \pcntl_signal(\SIGUSR2, $current);
        }

        self::$signalHandler = null;
        self::$previousSignalHandler = null;

        if (self::$previousAsyncSignals !== null) {
            \pcntl_async_signals(self::$previousAsyncSignals);
            self::$previousAsyncSignals = null;
        }
    }

    private static function leaveSafeSignalHandler(): void
    {
        if (self::$signalHandler === null) {
            return;
        }

        self::$pendingSignal = false;

        if (\function_exists('pcntl_signal') && \function_exists('pcntl_signal_get_handler') && \defined('SIGUSR2')) {
            $current = \pcntl_signal_get_handler(\SIGUSR2);

            if ($current === self::$signalHandler) {
                \pcntl_signal(\SIGUSR2, static function (): void {
                });
            }
        }

        if (self::$previousAsyncSignals !== null) {
            \pcntl_async_signals(self::$previousAsyncSignals);
            self::$previousAsyncSignals = null;
        }

        self::$previousSignalHandler = null;
        self::$signalHandler = null;
    }

    private static bool $pendingSignal = false;

    private static function startTimerProcess(): void
    {
        if (self::$timerPid !== null) {
            return;
        }

        if (
            !\function_exists('pcntl_fork')
            || !\function_exists('pcntl_waitpid')
            || !\function_exists('posix_kill')
            || !\function_exists('posix_getpid')
            || !\function_exists('stream_socket_pair')
            || !\defined('SIGUSR2')
        ) {
            return;
        }

        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        } finally {
            \restore_error_handler();
        }

        if ($pair === false) {
            return;
        }

        [$parentSocket, $childSocket] = $pair;
        $parentPid = \getmypid();

        if (!\is_int($parentPid)) {
            return;
        }

        $pid = \pcntl_fork();

        if ($pid === -1) {
            self::quietBool(static fn (): bool => \fclose($parentSocket));
            self::quietBool(static fn (): bool => \fclose($childSocket));

            return;
        }

        if ($pid === 0) {
            self::quietBool(static fn (): bool => \fclose($parentSocket));
            self::quietBool(static fn (): bool => \stream_set_blocking($childSocket, false));
            $deadline = null;

            while (true) {
                $chunk = self::quietMixed(static fn (): mixed => \fread($childSocket, 1024));

                if (\is_string($chunk) && $chunk !== '') {
                    foreach (\explode("\n", \trim($chunk)) as $line) {
                        $line = \trim($line);

                        if ($line === '') {
                            continue;
                        }

                        if ($line === 'stop') {
                            \posix_kill(\posix_getpid(), 9);
                            exit(0);
                        }

                        if (\is_numeric($line)) {
                            $deadline = (float) $line;
                        }
                    }
                }

                if ($deadline !== null && \microtime(true) >= $deadline) {
                    $deadline = null;
                    \posix_kill($parentPid, \SIGUSR2);
                }

                \usleep(10000);
            }
        }

        self::quietBool(static fn (): bool => \fclose($childSocket));
        self::quietBool(static fn (): bool => \stream_set_blocking($parentSocket, false));
        self::$timerPid = $pid;
        self::$timerSocket = $parentSocket;

        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            \register_shutdown_function(static function (): void {
                self::stopTimerProcess();
            });
        }
    }

    private static function stopTimerProcess(): void
    {
        $socket = self::$timerSocket;
        $pid = self::$timerPid;
        self::$timerSocket = null;
        self::$timerPid = null;

        if (\is_resource($socket)) {
            try {
                self::quietBool(static fn (): mixed => \fwrite($socket, "stop\n"));
            } catch (\Throwable) {
                \error_clear_last();
            }

            self::quietBool(static fn (): bool => \fclose($socket));
        }

        if ($pid !== null && \function_exists('posix_kill')) {
            try {
                \posix_kill($pid, 9);
            } catch (\Throwable) {
                \error_clear_last();
            }

            if (\function_exists('pcntl_waitpid')) {
                try {
                    $status = 0;
                    \pcntl_waitpid($pid, $status);
                } catch (\Throwable) {
                    \error_clear_last();
                }
            }
        }
    }

    private static function updateTimerDeadline(): void
    {
        $socket = self::$timerSocket;

        if (!\is_resource($socket) || self::$scheduled === []) {
            return;
        }

        $entries = \array_values(self::$scheduled);
        $deadline = $entries[0]['due'];

        foreach ($entries as $entry) {
            if ($entry['due'] < $deadline) {
                $deadline = $entry['due'];
            }
        }

        try {
            self::quietBool(static fn (): mixed => \fwrite($socket, \sprintf("%.9f\n", $deadline)));
        } catch (\Throwable) {
            \error_clear_last();
        }
    }

    private static function reportError(?\Closure $onError, \Throwable $error): void
    {
        if ($onError === null) {
            error_log(sprintf('Queue lease renewal failed: %s', $error->getMessage()));

            return;
        }

        try {
            $onError($error);
        } catch (\Throwable $callbackError) {
            error_log(sprintf('Queue lease renewal error handler failed: %s', $callbackError->getMessage()));
        }
    }

    private static function quietBool(callable $operation): bool
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            return (bool) $operation();
        } finally {
            \restore_error_handler();
        }
    }

    private static function quietMixed(callable $operation): mixed
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            \restore_error_handler();
        }
    }
}
