<?php

declare(strict_types=1);

use Renesans\Benchmarks\Result;
use Renesans\Benchmarks\Runtime;

require dirname(__DIR__) . '/vendor/autoload.php';

$options = Result::parseOptions($argv);
$runtime = Result::stringOption($options, 'runtime', 'revolt');
$ops = Result::intOption($options, 'ops', 1_000_000);

if (!Runtime::isAvailable($runtime)) {
    Result::skipped('defer', $runtime, Runtime::unavailableReason($runtime));
    exit(0);
}

if ($ops === 0) {
    Result::emit('defer', $runtime, 0, 0.0, ['note' => 'nothing scheduled']);
    exit(0);
}

$notes = [
    'revolt' => 'Revolt\\EventLoop::defer',
    'workerman' => 'Workerman\\Timer::add(0.0, ..., persistent=false): EventInterface has no defer',
    'openswoole' => 'OpenSwoole\\Event::defer',
    'renesans' => 'Renesans\\EventLoop\\Loop::defer',
];
$mechanisms = [
    'revolt' => ['mechanism' => 'defer_queue', 'defer_equivalent' => true],
    'workerman' => ['mechanism' => 'timer_zero_delay', 'defer_equivalent' => false],
    'openswoole' => ['mechanism' => 'defer_queue', 'defer_equivalent' => true],
    'renesans' => ['mechanism' => 'defer_queue', 'defer_equivalent' => true],
];

try {
    $fired = 0;
    $makeCallback = static function () use (&$fired): Closure {
        return static function () use (&$fired): void {
            $fired++;
        };
    };

    $start = hrtime(true);

    // No runtime stops the loop by hand: every one of them returns once the queue is drained,
    // so the scheduled callback stays byte-identical for all four.
    match ($runtime) {
        'revolt' => (static function () use ($ops, $makeCallback): void {
            for ($i = 0; $i < $ops; $i++) {
                Revolt\EventLoop::defer($makeCallback());
            }
            Revolt\EventLoop::run();
        })(),
        'workerman' => (static function () use ($ops, $makeCallback): void {
            $loop = new Workerman\Events\Fiber();
            Workerman\Timer::init($loop);
            for ($i = 0; $i < $ops; $i++) {
                Workerman\Timer::add(0.0, $makeCallback(), [], false);
            }
            $loop->run();
        })(),
        'openswoole' => (static function () use ($ops, $makeCallback): void {
            for ($i = 0; $i < $ops; $i++) {
                OpenSwoole\Event::defer($makeCallback());
            }
            OpenSwoole\Event::wait();
        })(),
        'renesans' => (static function () use ($ops, $makeCallback): void {
            for ($i = 0; $i < $ops; $i++) {
                Renesans\EventLoop\Loop::defer($makeCallback());
            }
            Renesans\EventLoop\Loop::run();
        })(),
    };

    $seconds = (hrtime(true) - $start) / 1e9;
    if ($fired !== $ops) {
        throw new RuntimeException("Expected {$ops} deferred callbacks, got {$fired}");
    }

    Result::emit('defer', $runtime, $ops, $seconds, [
        'fired' => $fired,
        'note' => $notes[$runtime] ?? 'deferred callback',
    ] + ($mechanisms[$runtime] ?? ['mechanism' => 'unknown', 'defer_equivalent' => false]));
} catch (Throwable $e) {
    Result::skipped('defer', $runtime, $e->getMessage());
}
