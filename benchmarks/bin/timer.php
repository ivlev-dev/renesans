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

// Same nominal delay for every runtime: OpenSwoole takes integer milliseconds, the PHP loops
// take float seconds. 1..100 ms either way, so the drain floor of ~100 ms is shared.
$delaySeconds = static fn (int $i): float => (1 + ($i % 100)) / 1000;
$delayMillis = static fn (int $i): int => 1 + ($i % 100);

$fired = 0;

try {
    // Capability probe outside the measured region: a per-iteration method_exists() would only
    // ever be paid by Renesans and would skew the comparison.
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

    $start = hrtime(true);

    if ($mode === 'cancel') {
        match ($runtime) {
            'revolt' => (static function () use ($ops, $delaySeconds, $makeCallback): void {
                $loop = Revolt\EventLoop::getDriver();
                for ($i = 0; $i < $ops; $i++) {
                    $loop->cancel($loop->delay($delaySeconds($i), $makeCallback()));
                }
                $loop->run();
            })(),
            'workerman' => (static function () use ($ops, $delaySeconds, $makeCallback): void {
                $loop = new Workerman\Events\Fiber();
                Workerman\Timer::init($loop);
                for ($i = 0; $i < $ops; $i++) {
                    $loop->offDelay(Workerman\Timer::add($delaySeconds($i), $makeCallback(), [], false));
                }
                $loop->run();
            })(),
            'openswoole' => (static function () use ($ops, $delayMillis, $makeCallback): void {
                for ($i = 0; $i < $ops; $i++) {
                    OpenSwoole\Timer::clear(OpenSwoole\Timer::after($delayMillis($i), $makeCallback()));
                }
                OpenSwoole\Event::wait();
            })(),
            'renesans' => (static function () use ($ops, $delaySeconds, $makeCallback): void {
                for ($i = 0; $i < $ops; $i++) {
                    Renesans\EventLoop\Loop::delay($delaySeconds($i), $makeCallback())->cancel();
                }
                Renesans\EventLoop\Loop::run();
            })(),
        };

        $seconds = (hrtime(true) - $start) / 1e9;
        if ($fired !== 0) {
            throw new RuntimeException("Cancelled timers still fired: {$fired} of {$ops}");
        }

        Result::emit($benchmark, $runtime, $ops, $seconds, [
            'note' => 'schedule + immediate cancel, no callback may run',
        ]);
        exit(0);
    }

    $fired = 0;
    $fired = 0;
    match ($runtime) {
        'revolt' => (static function () use ($ops, $delaySeconds, $makeCallback): void {
            for ($i = 0; $i < $ops; $i++) {
                Revolt\EventLoop::delay($delaySeconds($i), $makeCallback());
            }
            Revolt\EventLoop::run();
        })(),
        'workerman' => (static function () use ($ops, $delaySeconds, $makeCallback): void {
            $loop = new Workerman\Events\Fiber();
            Workerman\Timer::init($loop);
            for ($i = 0; $i < $ops; $i++) {
                Workerman\Timer::add($delaySeconds($i), $makeCallback(), [], false);
            }
            $loop->run();
        })(),
        'openswoole' => (static function () use ($ops, $delayMillis, $makeCallback): void {
            for ($i = 0; $i < $ops; $i++) {
                OpenSwoole\Timer::after($delayMillis($i), $makeCallback());
            }
            OpenSwoole\Event::wait();
        })(),
        'renesans' => (static function () use ($ops, $delaySeconds, $makeCallback): void {
            for ($i = 0; $i < $ops; $i++) {
                Renesans\EventLoop\Loop::delay($delaySeconds($i), $makeCallback());
            }
            Renesans\EventLoop\Loop::run();
        })(),
    };

    $seconds = (hrtime(true) - $start) / 1e9;
    if ($fired !== $ops) {
        throw new RuntimeException("Expected {$ops} timer callbacks, got {$fired}");
    }

    Result::emit($benchmark, $runtime, $ops, $seconds, [
        'fired' => $fired,
        'note' => 'delays 1-100 ms, loop exits when the queue drains, ~100 ms of that is idle wait',
    ]);
} catch (Throwable $e) {
    Result::skipped($benchmark, $runtime, $e->getMessage());
    exit(0);
}
