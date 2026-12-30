<?php

declare(strict_types=1);

use Renesans\Benchmarks\Result;
use Renesans\Benchmarks\Runtime;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = Result::parseOptions($argv);
$runtime = Result::stringOption($options, 'runtime', 'openswoole');
$coroutines = Result::intOption($options, 'coroutines', 1_000);
$rounds = Result::intOption($options, 'rounds', 100);

if (!Runtime::isAvailable($runtime)) {
    Result::skipped('coroutine', $runtime, Runtime::unavailableReason($runtime));
    exit(0);
}

if ($coroutines === 0 || $rounds === 0) {
    Result::emit('coroutine', $runtime, 0, 0.0, ['note' => 'nothing scheduled']);
    exit(0);
}

$ops = $coroutines * $rounds;

$notes = [
    'revolt' => 'Revolt has no coroutines: Fiber start/resume baseline scheduled with EventLoop::defer',
    'workerman' => 'Workerman\\Coroutine (Fiber driver) resumed from Revolt loop callbacks',
    'openswoole' => 'OpenSwoole native C coroutine, one Coroutine::sleep(0) per round',
    'renesans' => 'Renesans\\Coroutine async() + delay(0) on Renesans\\EventLoop',
];
$mechanisms = [
    'revolt' => ['mechanism' => 'fiber_defer_baseline', 'semantics_normalized' => false],
    'workerman' => ['mechanism' => 'fiber_coroutine_suspend_resume', 'semantics_normalized' => false],
    'openswoole' => ['mechanism' => 'native_coroutine_sleep_zero', 'semantics_normalized' => false],
    'renesans' => ['mechanism' => 'coroutine_delay_zero_queue', 'semantics_normalized' => false],
];

try {
    $ticks = 0;
    $completed = 0;
    $start = hrtime(true);

    match ($runtime) {
        'revolt' => (static function () use ($coroutines, $rounds, &$ticks, &$completed): void {
            $fibers = [];
            for ($i = 0; $i < $coroutines; $i++) {
                $fibers[$i] = new Fiber(static function () use ($rounds, &$ticks, &$completed): void {
                    for ($r = 0; $r < $rounds; $r++) {
                        $ticks++;
                        Fiber::suspend();
                    }
                    $completed++;
                });
            }
            $step = null;
            $step = static function (int $index) use (&$fibers, &$step): void {
                $fiber = $fibers[$index];
                if (!$fiber->isStarted()) {
                    $fiber->start();
                } else {
                    $fiber->resume();
                }
                if (!$fiber->isTerminated()) {
                    Revolt\EventLoop::defer(static function () use (&$step, $index): void {
                        $step($index);
                    });
                }
            };
            for ($i = 0; $i < $coroutines; $i++) {
                Revolt\EventLoop::defer(static function () use (&$step, $i): void {
                    $step($i);
                });
            }
            Revolt\EventLoop::run();
        })(),
        'workerman' => (static function () use ($coroutines, $rounds, &$ticks, &$completed): void {
            if (!class_exists('Workerman\\Coroutine')) {
                throw new RuntimeException('workerman/coroutine is not installed');
            }
            $coros = [];
            for ($i = 0; $i < $coroutines; $i++) {
                $coros[$i] = Workerman\Coroutine::create(static function () use ($rounds, &$ticks, &$completed): void {
                    for ($r = 0; $r < $rounds; $r++) {
                        $ticks++;
                        Workerman\Coroutine::suspend();
                    }
                    $completed++;
                });
            }
            // create() already ran the first suspend, so every coroutine needs exactly $rounds resumes.
            $step = null;
            $step = static function (int $index, int $remaining) use (&$coros, &$step): void {
                $coros[$index]->resume();
                $remaining--;
                if ($remaining <= 0) {
                    return;
                }
                Revolt\EventLoop::defer(static function () use (&$step, $index, $remaining): void {
                    $step($index, $remaining);
                });
            };
            for ($i = 0; $i < $coroutines; $i++) {
                Revolt\EventLoop::defer(static function () use (&$step, $i, $rounds): void {
                    $step($i, $rounds);
                });
            }
            Revolt\EventLoop::run();
        })(),
        'openswoole' => (static function () use ($coroutines, $rounds, &$ticks, &$completed): void {
            $scheduler = new OpenSwoole\Coroutine\Scheduler();
            for ($i = 0; $i < $coroutines; $i++) {
                $scheduler->add(static function () use ($rounds, &$ticks, &$completed): void {
                    for ($r = 0; $r < $rounds; $r++) {
                        $ticks++;
                        OpenSwoole\Coroutine::sleep(0);
                    }
                    $completed++;
                });
            }
            $scheduler->start();
        })(),
        'renesans' => (static function () use ($coroutines, $rounds, &$ticks, &$completed): void {
            if (!function_exists('Renesans\\Coroutine\\async')
                || !function_exists('Renesans\\Coroutine\\delay')
                || !function_exists('Renesans\\Coroutine\\await')
            ) {
                throw new RuntimeException('Renesans\\Coroutine async()/delay()/await() is not available yet');
            }
            $futures = [];
            for ($i = 0; $i < $coroutines; $i++) {
                $futures[$i] = Renesans\Coroutine\async(static function () use ($rounds, &$ticks, &$completed): void {
                    for ($r = 0; $r < $rounds; $r++) {
                        $ticks++;
                        Renesans\Coroutine\delay(0);
                    }
                    $completed++;
                });
            }
            Renesans\EventLoop\Loop::run();
            foreach ($futures as $future) {
                Renesans\Coroutine\await($future);
            }
        })(),
    };

    $seconds = (hrtime(true) - $start) / 1e9;
    if ($completed !== $coroutines) {
        throw new RuntimeException("Expected {$coroutines} finished coroutines, got {$completed}");
    }
    if ($ticks !== $ops) {
        throw new RuntimeException("Expected {$ops} rounds, got {$ticks}");
    }

    Result::emit('coroutine', $runtime, $ops, $seconds, [
        'coroutines' => $coroutines,
        'rounds' => $rounds,
        'ticks' => $ticks,
        'completed' => $completed,
        'note' => $notes[$runtime] ?? 'coroutine yield/resume',
    ] + ($mechanisms[$runtime] ?? ['mechanism' => 'unknown', 'semantics_normalized' => false]));
} catch (Throwable $e) {
    Result::skipped('coroutine', $runtime, $e->getMessage());
}
