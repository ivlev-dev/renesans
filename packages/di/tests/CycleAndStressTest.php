<?php

declare(strict_types=1);

namespace Renesans\DI\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';
require_once __DIR__ . '/ContainerTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Future;
use Renesans\DI\Container;
use Renesans\DI\Exception\CircularDependencyException;
use Renesans\DI\Lifetime;
use Renesans\DI\Tests\Fixtures\CycleA;
use Renesans\DI\Tests\Fixtures\CycleContract;
use Renesans\DI\Tests\Fixtures\CycleImpl;
use Renesans\DI\Tests\Fixtures\DisposalRecorder;
use Renesans\DI\Tests\Fixtures\Logger;
use Renesans\DI\Tests\Fixtures\LoggerInterface;
use Renesans\DI\Tests\Fixtures\SelfCycle;
use Renesans\DI\Tests\Fixtures\ServiceWithDeps;
use Renesans\DI\Tests\Fixtures\SimpleService;
use Renesans\DI\Tests\Fixtures\SyncDisposable;

use function Renesans\Coroutine\timeout;

final class CycleAndStressTest extends ContainerTestCase
{
    #[Test]
    public function itDetectsMutualDependencyCycle(): void
    {
        $container = new Container();

        try {
            $container->get(CycleA::class);
            self::fail('Expected CircularDependencyException');
        } catch (CircularDependencyException $exception) {
            self::assertSame([CycleA::class, \Renesans\DI\Tests\Fixtures\CycleB::class, CycleA::class], $exception->getChain());
        }
    }

    #[Test]
    public function itDetectsSelfDependency(): void
    {
        $container = new Container();

        try {
            $container->get(SelfCycle::class);
            self::fail('Expected CircularDependencyException');
        } catch (CircularDependencyException $exception) {
            self::assertSame([SelfCycle::class, SelfCycle::class], $exception->getChain());
        }
    }

    #[Test]
    public function itDetectsCycleThroughInterfaceBinding(): void
    {
        $container = new Container();
        $container->bind(CycleContract::class, CycleImpl::class, Lifetime::Transient);

        try {
            $container->get(CycleContract::class);
            self::fail('Expected CircularDependencyException');
        } catch (CircularDependencyException $exception) {
            $chain = $exception->getChain();
            self::assertContains(CycleContract::class, $chain);
            self::assertContains(CycleImpl::class, $chain);
        }
    }

    #[Test]
    public function itDetectsCycleThroughAliases(): void
    {
        $container = new Container();
        $container->alias('alias.a', 'alias.b');
        $container->alias('alias.b', 'alias.a');

        try {
            $container->get('alias.a');
            self::fail('Expected CircularDependencyException');
        } catch (CircularDependencyException $exception) {
            self::assertSame(['alias.a', 'alias.b', 'alias.a'], $exception->getChain());
        }
    }

    #[Test]
    public function itDoesNotShareDependencyStackAcrossConcurrentCoroutines(): void
    {
        $container = new Container();
        $container->singleton(LoggerInterface::class, Logger::class);

        $callbacks = [];

        for ($i = 0; $i < 6; $i++) {
            $callbacks[] = static fn (): mixed => $container->get(ServiceWithDeps::class);
        }

        for ($i = 0; $i < 6; $i++) {
            $callbacks[] = static function () use ($container): string {
                try {
                    $container->get(CycleA::class);

                    return 'unexpected';
                } catch (CircularDependencyException $exception) {
                    return implode('>', $exception->getChain());
                }
            };
        }

        $results = $this->runConcurrently($callbacks);

        for ($i = 0; $i < 6; $i++) {
            self::assertInstanceOf(ServiceWithDeps::class, $results[$i]);
        }

        for ($i = 6; $i < 12; $i++) {
            self::assertSame(CycleA::class . '>' . \Renesans\DI\Tests\Fixtures\CycleB::class . '>' . CycleA::class, $results[$i]);
        }
    }

    #[Test]
    public function itResolvesTenThousandTransientAndSingletonServices(): void
    {
        $container = new Container();
        $container->transient(SimpleService::class, SimpleService::class);
        $container->singleton('singleton.simple', SimpleService::class);

        $start = hrtime(true);
        $first = null;

        for ($i = 0; $i < 10_000; $i++) {
            $transient = $container->get(SimpleService::class);
            self::assertInstanceOf(SimpleService::class, $transient);

            $singleton = $container->get('singleton.simple');
            $first ??= $singleton;
            self::assertSame($first, $singleton);
        }

        $elapsed = (hrtime(true) - $start) / 1_000_000_000;

        self::assertLessThan(10.0, $elapsed);
    }

    #[Test]
    public function itHandlesThousandCoroutinesWithScopedDisposal(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->scoped(
            'stress.scoped',
            static fn (): SyncDisposable => new SyncDisposable($recorder, 'stress'),
        );

        $futures = [];

        for ($i = 0; $i < 1000; $i++) {
            $futures[] = Coroutine::create(static function () use ($container): string {
                $container->get('stress.scoped');

                return 'done';
            })->getFuture();
        }

        $guard = timeout(Future::all($futures), 5.0);
        $this->loop->run();
        $results = $guard->await();

        self::assertCount(1000, $results);
        self::assertCount(1000, $recorder->events);
    }
}
