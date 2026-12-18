<?php

declare(strict_types=1);

use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Events\EventDispatcher;
use Renesans\Events\EventInterface;
use Renesans\Events\EventSubscriberInterface;
use Renesans\Events\NamedEvent;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

interface BenchDomainEventInterface
{
}

class BenchParentEvent implements BenchDomainEventInterface, EventInterface
{
    public function name(): string
    {
        return 'bench.typed';
    }
}

final class BenchTypedEvent extends BenchParentEvent
{
}

final class BenchSubscriber implements EventSubscriberInterface
{
    public static int $calls = 0;

    /**
     * @return array<string, callable|string|array{0: callable|string, 1?: int}|list<callable|string|array{0: callable|string, 1?: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'subscribe.evt' => [
                [static function (): void {
                    self::$calls++;
                }, 10],
                static function (): void {
                    self::$calls++;
                },
            ],
        ];
    }
}

$priorityDispatcher = new EventDispatcher();

for ($index = 0; $index < 10; $index++) {
    $priorityDispatcher->listen('priority.evt', static function (): void {
    }, ($index % 5) * 10);
}

$priorityEvent = new NamedEvent('priority.evt', ['id' => 1]);
$priorityDispatcher->dispatch($priorityEvent);

$runBench('events_dispatch_10_listeners_priority', 'events', 'EventDispatcher::dispatch NamedEvent with 10 listeners across priorities', static function () use ($priorityDispatcher, $priorityEvent): void {
    $priorityDispatcher->dispatch($priorityEvent);
});

$wildcardDispatcher = new EventDispatcher();

for ($index = 0; $index < 5; $index++) {
    $wildcardDispatcher->listen('user.*', static function (): void {
    }, $index);
    $wildcardDispatcher->listen('*', static function (): void {
    }, $index);
}

$wildcardDispatcher->listen('user.created', static function (): void {
}, 100);

$wildcardEvent = new NamedEvent('user.created');

$runBench('events_dispatch_wildcard', 'events', 'EventDispatcher::dispatch with user.* and * wildcard listeners plus exact match', static function () use ($wildcardDispatcher, $wildcardEvent): void {
    $wildcardDispatcher->dispatch($wildcardEvent);
});

$typedDispatcher = new EventDispatcher();
$typedDispatcher->listen(BenchTypedEvent::class, static function (): void {
}, 30);
$typedDispatcher->listen(BenchParentEvent::class, static function (): void {
}, 20);
$typedDispatcher->listen(BenchDomainEventInterface::class, static function (): void {
}, 10);
$typedEvent = new BenchTypedEvent();

$runBench('events_dispatch_typed_hierarchy', 'events', 'EventDispatcher::dispatch typed event matched by class, parent class and interface', static function () use ($typedDispatcher, $typedEvent): void {
    $typedDispatcher->dispatch($typedEvent);
});

$runBench('events_listen_get_listeners', 'events', 'new EventDispatcher listen 5 listeners then cached getListeners after registration', static function (): void {
    $dispatcher = new EventDispatcher();

    for ($index = 0; $index < 5; $index++) {
        $dispatcher->listen('cache.evt', static function (): void {
        }, $index);
    }

    $dispatcher->getListeners('cache.evt');
    $dispatcher->getListeners('cache.evt');
});

$asyncLoop = new EventLoop();
Loop::set($asyncLoop);

$awaitFuture = static function (Future $future, EventLoop $loop, float $timeout = 2.0): mixed {
    $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

    while (!$future->isSettled()) {
        $now = hrtime(true);

        if ($now >= $deadline) {
            throw new RuntimeException('Benchmark future timed out');
        }

        $remaining = min(10_000_000, $deadline - $now);
        $loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
    }

    return $future->await();
};

$asyncDispatcher = new EventDispatcher();

for ($index = 0; $index < 5; $index++) {
    $asyncDispatcher->listen('async.evt', static function (): void {
    }, $index);
}

$asyncDispatcher->listen('async.evt', static function (): Future {
    return async(static function (): void {
    });
}, 10);
$asyncDispatcher->listen('async.evt', static function (): Future {
    return async(static function (): int {
        return 1;
    });
}, 5);
$asyncEvent = new NamedEvent('async.evt');

$runBench('events_dispatch_async', 'events', 'EventDispatcher::dispatchAsync in coroutine with sync and Future-returning listeners', static function () use ($asyncDispatcher, $asyncEvent, $asyncLoop, $awaitFuture): void {
    $future = async(static function () use ($asyncDispatcher, $asyncEvent): object {
        return await($asyncDispatcher->dispatchAsync($asyncEvent));
    });
    $awaitFuture($future, $asyncLoop);
});

Loop::reset();

$runBench('events_subscribe_and_listen_once', 'events', 'EventDispatcher::subscribe subscriber and listenOnce dispatch twice', static function (): void {
    $dispatcher = new EventDispatcher();
    $dispatcher->subscribe(new BenchSubscriber());
    $dispatcher->listenOnce('subscribe.evt', static function (): void {
        BenchSubscriber::$calls++;
    }, 5);
    $event = new NamedEvent('subscribe.evt');
    $dispatcher->dispatch($event);
    $dispatcher->dispatch($event);
});
