<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Queue\ClockInterface;
use Renesans\Queue\Internal\LeaseRenewer;
use Renesans\Queue\QueueLeaseRenewalInterface;
use Renesans\Queue\QueueMessage;

final class LeaseRenewerSchedulerTest extends TestCase
{
    /** @var mixed */
    private mixed $originalUsr2Handler = null;

    private ?bool $originalAsyncSignals = null;

    protected function setUp(): void
    {
        if (function_exists('pcntl_signal') && defined('SIGUSR2')) {
            $this->originalAsyncSignals = pcntl_async_signals();
            $this->originalUsr2Handler = pcntl_signal_get_handler(SIGUSR2);
        }
    }

    protected function tearDown(): void
    {
        if (function_exists('pcntl_signal')) {
            pcntl_alarm(0);

            if (defined('SIGUSR2') && (is_int($this->originalUsr2Handler) || is_callable($this->originalUsr2Handler))) {
                pcntl_signal(SIGUSR2, $this->originalUsr2Handler);
            }

            if ($this->originalAsyncSignals !== null) {
                pcntl_async_signals($this->originalAsyncSignals);
            }
        }
    }

    private function message(string $id): QueueMessage
    {
        return new QueueMessage(
            id: $id,
            queue: 'default',
            jobClass: 'test.job',
            availableAt: 1000,
            createdAt: 1000,
        );
    }

    #[Test]
    public function multipleSyncRenewersShareSignalHandlerAndDispatchWithoutIoInHandler(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGUSR2')) {
            self::markTestSkipped('pcntl SIGUSR2 is not available');
        }

        $customCalls = 0;
        $customHandler = static function () use (&$customCalls): void {
            $customCalls++;
        };
        pcntl_async_signals(true);
        pcntl_signal(SIGUSR2, $customHandler);

        $clock = new class () implements ClockInterface {
            public function now(): int
            {
                return 1000;
            }
        };
        $firstDriver = new class () implements QueueLeaseRenewalInterface {
            /** @var list<string> */
            public array $renewed = [];

            public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
            {
                $this->renewed[] = $message->id;

                return $now + $visibilityTimeout;
            }
        };
        $secondDriver = new class () implements QueueLeaseRenewalInterface {
            /** @var list<string> */
            public array $renewed = [];

            public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
            {
                $this->renewed[] = $message->id;

                return $now + $visibilityTimeout;
            }
        };

        $first = new LeaseRenewer($firstDriver, $this->message('first'), $clock, 1);
        $second = new LeaseRenewer($secondDriver, $this->message('second'), $clock, 1);
        $first->start();
        $second->start();

        self::assertLessThan(1.0, $first->getRenewalInterval());
        self::assertLessThan(1.0, $second->getRenewalInterval());
        self::assertSame($first->getRenewalInterval(), $second->getRenewalInterval());

        $pid = getmypid();

        if (is_int($pid)) {
            posix_kill($pid, SIGUSR2);
            usleep(10_000);
        }

        self::assertSame([], $firstDriver->renewed);
        self::assertSame([], $secondDriver->renewed);
        self::assertSame(0, $customCalls);
        self::assertTrue(LeaseRenewer::hasPendingSignal());

        $waitUntil = microtime(true) + $first->getRenewalInterval() + 0.05;

        while (microtime(true) < $waitUntil) {
            usleep(10_000);
        }

        LeaseRenewer::dispatchPending();
        LeaseRenewer::dispatchPending();

        self::assertSame(['first'], $firstDriver->renewed);
        self::assertSame(['second'], $secondDriver->renewed);
        self::assertSame(0, $customCalls);

        $first->stop();
        self::assertNotSame($customHandler, pcntl_signal_get_handler(SIGUSR2));

        $second->stop();
        self::assertSame($customHandler, pcntl_signal_get_handler(SIGUSR2));

        $pid = getmypid();

        if (is_int($pid)) {
            posix_kill($pid, SIGUSR2);
            usleep(10_000);
        }
        self::assertSame(1, $customCalls);
    }

    #[Test]
    public function stopDoesNotOverwriteForeignSignalHandler(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGUSR2')) {
            self::markTestSkipped('pcntl SIGUSR2 is not available');
        }

        $clock = new class () implements ClockInterface {
            public function now(): int
            {
                return 1000;
            }
        };
        $driver = new class () implements QueueLeaseRenewalInterface {
            public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
            {
                return $now + $visibilityTimeout;
            }
        };
        $renewer = new LeaseRenewer($driver, $this->message('job'), $clock, 2);
        $renewer->start();

        $foreign = static function (): void {
        };
        pcntl_signal(SIGUSR2, $foreign);
        $renewer->stop();

        self::assertSame($foreign, pcntl_signal_get_handler(SIGUSR2));
        pcntl_signal(SIGUSR2, is_int($this->originalUsr2Handler) || is_callable($this->originalUsr2Handler) ? $this->originalUsr2Handler : SIG_DFL);
    }

    #[Test]
    public function syncIntervalStaysStrictlyBelowVisibilityTimeout(): void
    {
        $clock = new class () implements ClockInterface {
            public function now(): int
            {
                return 1000;
            }
        };
        $driver = new class () implements QueueLeaseRenewalInterface {
            public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
            {
                return $now + $visibilityTimeout;
            }
        };

        foreach ([1 => 0.2, 2 => 0.4, 5 => 1.0, 30 => 5.0, 300 => 5.0] as $timeout => $expected) {
            $renewer = new LeaseRenewer($driver, $this->message('job-' . $timeout), $clock, $timeout);
            $renewer->start();
            self::assertEqualsWithDelta($expected, $renewer->getRenewalInterval(), 0.0001);
            self::assertLessThan((float) $timeout, $renewer->getRenewalInterval());
            $renewer->stop();
        }
    }

    #[Test]
    public function repeatedStartStopAtDeadlineBoundaryNeverTerminatesProcess(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_fork') || !defined('SIGUSR2')) {
            self::markTestSkipped('pcntl signals/fork are not available');
        }

        $clock = new class () implements ClockInterface {
            public function now(): int
            {
                return 1000;
            }
        };
        $driver = new class () implements QueueLeaseRenewalInterface {
            public int $calls = 0;

            public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
            {
                $this->calls++;

                return $now + $visibilityTimeout;
            }
        };

        for ($round = 0; $round < 12; $round++) {
            $renewer = new LeaseRenewer($driver, $this->message('boundary-' . $round), $clock, 1);
            $renewer->start();
            $interval = $renewer->getRenewalInterval();
            $delay = $round % 2 === 0
                ? max(0.0, $interval - 0.05)
                : $interval;
            usleep((int) round($delay * 1_000_000));
            $renewer->stop();
        }

        $customCalls = 0;
        $custom = static function () use (&$customCalls): void {
            $customCalls++;
        };
        pcntl_signal(SIGUSR2, $custom);
        $renewer = new LeaseRenewer($driver, $this->message('after-boundary'), $clock, 1);
        $renewer->start();
        $renewer->stop();
        self::assertSame($custom, pcntl_signal_get_handler(SIGUSR2));

        $pid = getmypid();

        if (is_int($pid)) {
            posix_kill($pid, SIGUSR2);
            usleep(10_000);
        }

        self::assertSame(1, $customCalls);
    }

    #[Test]
    public function pendingTimerSignalIsDiscardedBeforeHandlerRestore(): void
    {
        if (
            !function_exists('pcntl_signal')
            || !function_exists('pcntl_fork')
            || !function_exists('pcntl_sigprocmask')
            || !defined('SIGUSR2')
        ) {
            self::markTestSkipped('pcntl signals/fork/sigprocmask are not available');
        }

        $oldMask = [];
        self::assertTrue(pcntl_sigprocmask(SIG_BLOCK, [SIGUSR2], $oldMask));

        try {
            $clock = new class () implements ClockInterface {
                public function now(): int
                {
                    return 1000;
                }
            };
            $driver = new class () implements QueueLeaseRenewalInterface {
                public int $calls = 0;

                public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
                {
                    $this->calls++;

                    return $now + $visibilityTimeout;
                }
            };
            $renewer = new LeaseRenewer($driver, $this->message('pending'), $clock, 1);
            $renewer->start();
            $interval = $renewer->getRenewalInterval();
            usleep((int) round($interval * 1_000_000) + 50_000);
            $renewer->stop();
        } finally {
            pcntl_sigprocmask(SIG_SETMASK, $oldMask);
        }

        self::assertFalse(LeaseRenewer::hasPendingSignal());

        $driver2 = new class () implements QueueLeaseRenewalInterface {
            public int $calls = 0;

            public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
            {
                $this->calls++;

                return $now + $visibilityTimeout;
            }
        };
        $next = new LeaseRenewer($driver2, $this->message('next'), $clock, 1);
        $next->start();
        self::assertLessThan(1.0, $next->getRenewalInterval());
        $next->stop();
    }

    #[Test]
    public function timerProcessSignalsSchedulerWithoutRunningIoInSignalHandler(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_fork') || !defined('SIGUSR2')) {
            self::markTestSkipped('pcntl signals/fork are not available');
        }

        pcntl_async_signals(true);
        $clock = new class () implements ClockInterface {
            public function now(): int
            {
                return 1000;
            }
        };
        $driver = new class () implements QueueLeaseRenewalInterface {
            public int $calls = 0;

            public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
            {
                $this->calls++;

                return $now + $visibilityTimeout;
            }
        };
        $renewer = new LeaseRenewer($driver, $this->message('timer-job'), $clock, 1);
        $renewer->start();
        $deadline = microtime(true) + 1.5;
        $signalled = false;

        try {
            while (microtime(true) < $deadline) {
                if (LeaseRenewer::hasPendingSignal()) {
                    $signalled = true;
                    break;
                }

                usleep(10_000);
            }

            self::assertTrue($signalled);
            self::assertSame(0, $driver->calls);

            LeaseRenewer::dispatchPending();
            self::assertSame(1, $driver->calls);
        } finally {
            $renewer->stop();
        }
    }
}
