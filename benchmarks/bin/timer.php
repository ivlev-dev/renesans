<?php

declare(strict_types=1);

use Renesans\Benchmarks\Result;
use Renesans\Benchmarks\Runtime;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = Result::parseOptions($argv);
$runtime = Result::stringOption($options, 'runtime', 'revolt');
$ops = Result::intOption($options, 'ops', 100_000);
$mode = Result::stringOption($options, 'mode', 'fire');

if ($mode !== 'fire' && $mode !== 'cancel') {
    Result::skipped('timer', $runtime, "unknown mode: {$mode}");
    exit(0);
}

$benchmark = $mode === 'cancel' ? 'timer_cancel' : 'timer';

if (!Runtime::isAvailable($runtime)) {
    Result::skipped($benchmark, $runtime, Runtime::unavailableReason($runtime));
    exit(0);
}

if ($ops === 0) {
    Result::emit($benchmark, $runtime, 0, 0.0, ['note' => 'nothing scheduled']);
    exit(0);
}

$delaySeconds = static fn (int $i): float => (1 + ($i % 100)) / 1000;
$delayMillis = static fn (int $i): int => 1 + ($i % 100);

$fired = 0;

try {
    if ($mode === 'cancel' && $runtime === 'renesans') {
        $probe = Renesans\EventLoop\Loop::delay(3600.0, static function (): void {});
        if (!is_object($probe) || !method_exists($probe, 'cancel')) {
            Result::skipped($benchmark, $runtime, 'Renesans\\EventLoop timer cancel() is not available');
            exit(0);
        }
        $probe->cancel();
    }

    $makeCallback = static function () use (&$fired): Closure {
        return static function () use (&$fired): void {
            $fired++;
        };
    };

    $scheduleSeconds = 0.0;
    $drainSeconds = 0.0;
    $start = hrtime(true);
    $GLOBALS['timerStart'] = $start;

    if ($mode === 'cancel') {
        match ($runtime) {
            'revolt' => (static function () use ($ops, $delaySeconds, $makeCallback, &$scheduleSeconds): void {
                $loop = Revolt\EventLoop::getDriver();
                for ($i = 0; $i < $ops; $i++) {
                    $loop->cancel($loop->delay($delaySeconds($i), $makeCallback()));
                }
                $scheduleSeconds = (hrtime(true) - $GLOBALS['timerStart']) / 1e9;
                $loop->run();
            })(),
            'workerman' => (static function () use ($ops, $delaySeconds, $makeCallback, &$scheduleSeconds): void {
                $loop = new Workerman\Events\Fiber();
                Workerman\Timer::init($loop);
                for ($i = 0; $i < $ops; $i++) {
                    $loop->offDelay(Workerman\Timer::add($delaySeconds($i), $makeCallback(), [], false));
                }
                $scheduleSeconds = (hrtime(true) - $GLOBALS['timerStart']) / 1e9;
                $loop->run();
            })(),
            'openswoole' => (static function () use ($ops, $delayMillis, $makeCallback, &$scheduleSeconds): void {
                for ($i = 0; $i < $ops; $i++) {
                    OpenSwoole\Timer::clear(OpenSwoole\Timer::after($delayMillis($i), $makeCallback()));
                }
                $scheduleSeconds = (hrtime(true) - $GLOBALS['timerStart']) / 1e9;
                OpenSwoole\Event::wait();
            })(),
            'renesans' => (static function () use ($ops, $delaySeconds, $makeCallback, &$scheduleSeconds): void {
                for ($i = 0; $i < $ops; $i++) {
                    Renesans\EventLoop\Loop::delay($delaySeconds($i), $makeCallback())->cancel();
                }
                $scheduleSeconds = (hrtime(true) - $GLOBALS['timerStart']) / 1e9;
                Renesans\EventLoop\Loop::run();
            })(),
        };

        $seconds = (hrtime(true) - $start) / 1e9;
        $drainSeconds = max(0.0, $seconds - $scheduleSeconds);
        if ($fired !== 0) {
            throw new RuntimeException("Cancelled timers still fired: {$fired} of {$ops}");
        }
        $scheduleSafe = max($scheduleSeconds, PHP_FLOAT_EPSILON);
        $drainSafe = max($drainSeconds, PHP_FLOAT_EPSILON);

        Result::emit($benchmark, $runtime, $ops, $seconds, [
            'note' => 'schedule + immediate cancel, no callback may run; schedule and drain split',
            'schedule_seconds' => round($scheduleSeconds, 6),
            'drain_seconds' => round($drainSeconds, 6),
            'schedule_ops_per_sec' => round($ops / $scheduleSafe, 2),
            'drain_ops_per_sec' => $drainSeconds > 0.0 ? round($ops / $drainSafe, 2) : null,
            'floor_adjusted_ops_per_sec' => round($ops / $scheduleSafe, 2),
            'floor_seconds_estimate' => 0.0,
        ]);
        exit(0);
    }

    $fired = 0;
    match ($runtime) {
        'revolt' => (static function () use ($ops, $delaySeconds, $makeCallback, &$scheduleSeconds): void {
            for ($i = 0; $i < $ops; $i++) {
                Revolt\EventLoop::delay($delaySeconds($i), $makeCallback());
            }
            $scheduleSeconds = (hrtime(true) - $GLOBALS['timerStart']) / 1e9;
            Revolt\EventLoop::run();
        })(),
        'workerman' => (static function () use ($ops, $delaySeconds, $makeCallback, &$scheduleSeconds): void {
            $loop = new Workerman\Events\Fiber();
            Workerman\Timer::init($loop);
            for ($i = 0; $i < $ops; $i++) {
                Workerman\Timer::add($delaySeconds($i), $makeCallback(), [], false);
            }
            $scheduleSeconds = (hrtime(true) - $GLOBALS['timerStart']) / 1e9;
            $loop->run();
        })(),
        'openswoole' => (static function () use ($ops, $delayMillis, $makeCallback, &$scheduleSeconds): void {
            for ($i = 0; $i < $ops; $i++) {
                OpenSwoole\Timer::after($delayMillis($i), $makeCallback());
            }
            $scheduleSeconds = (hrtime(true) - $GLOBALS['timerStart']) / 1e9;
            OpenSwoole\Event::wait();
        })(),
        'renesans' => (static function () use ($ops, $delaySeconds, $makeCallback, &$scheduleSeconds): void {
            for ($i = 0; $i < $ops; $i++) {
                Renesans\EventLoop\Loop::delay($delaySeconds($i), $makeCallback());
            }
            $scheduleSeconds = (hrtime(true) - $GLOBALS['timerStart']) / 1e9;
            Renesans\EventLoop\Loop::run();
        })(),
    };

    $seconds = (hrtime(true) - $start) / 1e9;
    $drainSeconds = max(0.0, $seconds - $scheduleSeconds);
    if ($fired !== $ops) {
        throw new RuntimeException("Expected {$ops} timer callbacks, got {$fired}");
    }
    $scheduleSafe = max($scheduleSeconds, PHP_FLOAT_EPSILON);
    $drainSafe = max($drainSeconds, PHP_FLOAT_EPSILON);

    Result::emit($benchmark, $runtime, $ops, $seconds, [
        'fired' => $fired,
        'note' => 'delays 1-100 ms; schedule and drain phases separated, raw ops includes ~100 ms idle drain floor',
        'schedule_seconds' => round($scheduleSeconds, 6),
        'drain_seconds' => round($drainSeconds, 6),
        'schedule_ops_per_sec' => round($ops / $scheduleSafe, 2),
        'drain_ops_per_sec' => round($ops / $drainSafe, 2),
        'floor_adjusted_ops_per_sec' => round($ops / $scheduleSafe, 2),
        'floor_seconds_estimate' => 0.1,
    ]);
} catch (Throwable $e) {
    Result::skipped($benchmark, $runtime, $e->getMessage());
    exit(0);
}
