<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Health;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthCheckResult;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\HealthStatus;

final class HealthTimeoutTest extends TestCase
{
    /** @var mixed */
    private mixed $originalHandler = null;

    private ?bool $originalAsyncSignals = null;

    protected function setUp(): void
    {
        if (function_exists('pcntl_signal') && defined('SIGALRM')) {
            $this->originalAsyncSignals = pcntl_async_signals();
            $this->originalHandler = pcntl_signal_get_handler(SIGALRM);
        }
    }

    protected function tearDown(): void
    {
        if (function_exists('pcntl_signal') && defined('SIGALRM')) {
            pcntl_alarm(0);

            if (is_int($this->originalHandler) || is_callable($this->originalHandler)) {
                pcntl_signal(SIGALRM, $this->originalHandler);
            }

            if ($this->originalAsyncSignals !== null) {
                pcntl_async_signals($this->originalAsyncSignals);
            }
        }
    }

    private function sleepingCheck(string $name, float $seconds): HealthCheckInterface
    {
        return new class ($name, $seconds) implements HealthCheckInterface {
            public function __construct(private readonly string $name, private readonly float $seconds)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function check(): HealthCheckResult
            {
                usleep((int) round($this->seconds * 1_000_000));

                return HealthCheckResult::ok();
            }
        };
    }

    #[Test]
    public function defaultFiveSecondTimeoutIsEnforcedForHungCheck(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGALRM')) {
            self::markTestSkipped('pcntl SIGALRM is not available');
        }

        $registry = new HealthRegistry();
        $registry->register($this->sleepingCheck('hung', 10.0));
        $started = hrtime(true);

        $report = $registry->runAll();

        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        self::assertLessThan(9.0, $elapsed);
        self::assertGreaterThan(4.0, $elapsed);
        self::assertTrue($report->isFail());
        self::assertSame('Health check timed out', $report->checks['hung']->message);
    }

    #[Test]
    public function subSecondTimeoutInterruptsBlockingCheckWithoutWaitingForGranularity(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGALRM')) {
            self::markTestSkipped('pcntl SIGALRM is not available');
        }

        $check = new class () implements HealthCheckInterface {
            public bool $completed = false;

            public function name(): string
            {
                return 'hung';
            }

            public function check(): HealthCheckResult
            {
                usleep(5_000_000);
                $this->completed = true;

                return HealthCheckResult::ok();
            }
        };
        $registry = new HealthRegistry(0.05);
        $registry->register($check);
        $started = hrtime(true);

        $report = $registry->runAll();

        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        self::assertFalse($check->completed);
        self::assertLessThan(4.9, $elapsed);
        self::assertTrue($report->isFail());
        self::assertSame('Health check timed out', $report->checks['hung']->message);
    }

    #[Test]
    public function restoresPreviousSignalHandlerAndAsyncStateAfterRun(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGALRM')) {
            self::markTestSkipped('pcntl SIGALRM is not available');
        }

        $calls = 0;
        $custom = static function () use (&$calls): void {
            $calls++;
        };
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, $custom);

        $registry = new HealthRegistry();
        $registry->register(new class () implements HealthCheckInterface {
            public function name(): string
            {
                return 'fast';
            }

            public function check(): HealthCheckResult
            {
                return HealthCheckResult::ok();
            }
        });

        $report = $registry->runAll();

        self::assertSame(HealthStatus::Ok, $report->status);
        self::assertSame($custom, pcntl_signal_get_handler(SIGALRM));
        self::assertTrue(pcntl_async_signals());

        $pid = getmypid();

        if (is_int($pid)) {
            posix_kill($pid, SIGALRM);
            usleep(10_000);
        }

        self::assertSame(1, $calls);
    }

    #[Test]
    public function repeatedTimeoutCloseToDeadlineIsDisarmedWithoutTerminatingProcess(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGALRM')) {
            self::markTestSkipped('pcntl SIGALRM is not available');
        }

        $registry = new HealthRegistry(0.05);

        for ($round = 0; $round < 12; $round++) {
            $registry = new HealthRegistry(0.05);
            $registry->register($this->sleepingCheck('near-' . $round, 0.045));
            $report = $registry->runAll();
            self::assertNotSame('', $report->status->value);
        }

        $calls = 0;
        $custom = static function () use (&$calls): void {
            $calls++;
        };
        pcntl_signal(SIGALRM, $custom);
        $after = new HealthRegistry(0.05);
        $after->register(new class () implements HealthCheckInterface {
            public function name(): string
            {
                return 'after';
            }

            public function check(): HealthCheckResult
            {
                return HealthCheckResult::ok();
            }
        });
        $report = $after->runAll(0.05);
        self::assertSame(HealthStatus::Ok, $report->status);
        self::assertSame($custom, pcntl_signal_get_handler(SIGALRM));

        $pid = getmypid();

        if (is_int($pid)) {
            posix_kill($pid, SIGALRM);
            usleep(10_000);
        }

        self::assertSame(1, $calls);
    }

    #[Test]
    public function pendingTimeoutSignalIsDiscardedBeforeHandlerRestore(): void
    {
        if (
            !function_exists('pcntl_signal')
            || !function_exists('pcntl_fork')
            || !function_exists('pcntl_sigprocmask')
            || !defined('SIGALRM')
        ) {
            self::markTestSkipped('pcntl signals/fork/sigprocmask are not available');
        }

        $oldMask = [];
        self::assertTrue(pcntl_sigprocmask(SIG_BLOCK, [SIGALRM], $oldMask));

        try {
            $registry = new HealthRegistry(0.05);
            $registry->register($this->sleepingCheck('over', 0.08));
            $report = $registry->runAll();
            self::assertTrue($report->isFail());
        } finally {
            pcntl_sigprocmask(SIG_SETMASK, $oldMask);
        }

        $registry = new HealthRegistry(0.05);
        $registry->register($this->sleepingCheck('next', 0.001));
        self::assertSame(HealthStatus::Ok, $registry->runAll()->status);
    }

    #[Test]
    public function oneSlowCheckFailsReportAndNextCheckStillRuns(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGALRM')) {
            self::markTestSkipped('pcntl SIGALRM is not available');
        }

        $registry = new HealthRegistry(0.05);
        $registry->register($this->sleepingCheck('slow', 2.0));
        $registry->register(new class () implements HealthCheckInterface {
            public function name(): string
            {
                return 'ok';
            }

            public function check(): HealthCheckResult
            {
                return HealthCheckResult::ok('fine');
            }
        });
        $started = hrtime(true);

        $report = $registry->runAll();

        self::assertLessThan(0.5, (hrtime(true) - $started) / 1_000_000_000);
        self::assertSame(HealthStatus::Fail, $report->status);
        self::assertSame('Health check timed out', $report->checks['slow']->message);
        self::assertSame(HealthStatus::Ok, $report->checks['ok']->status);
    }
}
