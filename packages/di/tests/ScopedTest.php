<?php

declare(strict_types=1);

namespace Renesans\DI\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';
require_once __DIR__ . '/ContainerTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\DI\Container;
use Renesans\DI\Exception\CoroutineRequiredException;
use Renesans\DI\Lifetime;
use Renesans\DI\Tests\Fixtures\AsyncDisposableOnly;
use Renesans\DI\Tests\Fixtures\AttributeScoped;
use Renesans\DI\Tests\Fixtures\BothDisposable;
use Renesans\DI\Tests\Fixtures\DisposalRecorder;
use Renesans\DI\Tests\Fixtures\SyncDisposable;
use Renesans\DI\Tests\Fixtures\ThrowingAsyncDisposable;
use Renesans\DI\Tests\Fixtures\ThrowingDisposable;

final class ScopedTest extends ContainerTestCase
{
    #[Test]
    public function itIsolatesScopedServicesPerCoroutineWhileSharingSingletons(): void
    {
        $container = new Container();
        $container->singleton('singleton.obj', static fn (): \stdClass => new \stdClass());
        $container->scoped('scoped.obj', static fn (): \stdClass => new \stdClass());
        $container->scoped(AttributeScoped::class);

        $results = $this->runConcurrently([
            static fn (): array => [
                'a' => $container->get('scoped.obj'),
                'a2' => $container->get('scoped.obj'),
                'attribute' => $container->get(AttributeScoped::class),
                'singleton' => $container->get('singleton.obj'),
            ],
            static fn (): array => [
                'a' => $container->get('scoped.obj'),
                'a2' => $container->get('scoped.obj'),
                'attribute' => $container->get(AttributeScoped::class),
                'singleton' => $container->get('singleton.obj'),
            ],
        ]);

        self::assertSame($results[0]['a'], $results[0]['a2']);
        self::assertSame($results[1]['a'], $results[1]['a2']);
        self::assertNotSame($results[0]['a'], $results[1]['a']);
        self::assertNotSame($results[0]['attribute'], $results[1]['attribute']);
        self::assertSame($results[0]['singleton'], $results[1]['singleton']);
    }

    #[Test]
    public function itRunsWithScopeInsideCoroutineAndReleasesInnerScope(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->value('recorder', $recorder);
        $container->scoped(
            'scoped.sync',
            static fn (): SyncDisposable => new SyncDisposable($recorder, 'scoped'),
        );

        $result = $this->runInCoroutine(static function () use ($container, $recorder): array {
            $outer = $container->get('scoped.sync');
            $inner = null;
            $eventsAfterWithScope = [];

            $value = $container->withScope(static function () use ($container, &$inner): string {
                $inner = $container->get('scoped.sync');
                self::assertSame($inner, $container->get('scoped.sync'));

                return 'scoped-result';
            });

            $eventsAfterWithScope = $recorder->events;

            return [
                'value' => $value,
                'same' => $outer === $inner,
                'eventsAfter' => $eventsAfterWithScope,
                'outer' => $outer,
            ];
        });

        self::assertSame('scoped-result', $result['value']);
        self::assertFalse($result['same']);
        self::assertSame(['dispose:scoped'], $result['eventsAfter']);
        self::assertSame(['dispose:scoped', 'dispose:scoped'], $recorder->events);
    }

    #[Test]
    public function itKeepsOuterCoroutineScopeWhenInnerWithScopeUsesNoScopedServices(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->scoped(
            'scoped.sync',
            static fn (): SyncDisposable => new SyncDisposable($recorder, 'outer'),
        );

        $result = $this->runInCoroutine(static function () use ($container): bool {
            $outer = $container->get('scoped.sync');
            $inner = $container->withScope(static fn (): string => 'empty');
            $after = $container->get('scoped.sync');

            return $inner === 'empty' && $outer === $after;
        });

        self::assertTrue($result);
        self::assertSame(['dispose:outer'], $recorder->events);
    }

    #[Test]
    public function itRunsWithScopeOutsideCoroutineAndAwaitsAsyncDisposal(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->scoped(
            'scoped.async',
            static fn (): AsyncDisposableOnly => new AsyncDisposableOnly($recorder, 'outside', 0.005),
        );

        $result = $container->withScope(static function () use ($container): string {
            $first = $container->get('scoped.async');
            self::assertSame($first, $container->get('scoped.async'));

            return 'outside-result';
        });

        self::assertSame('outside-result', $result);
        self::assertSame(['async-start:outside', 'async-done:outside'], $recorder->events);
    }

    #[Test]
    public function itReleasesScopeWhenWithScopeCallbackThrows(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->scoped(
            'scoped.sync',
            static fn (): SyncDisposable => new SyncDisposable($recorder, 'failed'),
        );

        $this->runInCoroutine(static function () use ($container): void {
            try {
                $container->withScope(static function () use ($container): never {
                    $container->get('scoped.sync');
                    throw new \DomainException('callback failed');
                });
                self::fail('Expected callback error');
            } catch (\DomainException $error) {
                self::assertSame('callback failed', $error->getMessage());
            }
        });

        self::assertSame(['dispose:failed'], $recorder->events);
    }

    #[Test]
    public function itThrowsFirstDisposalErrorFromSuccessfulWithScope(): void
    {
        $container = new Container();
        $container->scoped(
            'scoped.throwing',
            static fn (): ThrowingDisposable => new ThrowingDisposable('dispose failed'),
        );

        try {
            $this->runInCoroutine(static function () use ($container): void {
                $container->withScope(static function () use ($container): string {
                    $container->get('scoped.throwing');

                    return 'ok';
                });
            });
            self::fail('Expected dispose error');
        } catch (\RuntimeException $error) {
            self::assertSame('dispose failed', $error->getMessage());
        }
    }

    #[Test]
    public function itReleasesAutomaticCoroutineScopeInReverseOrder(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->scoped(
            'first',
            static fn (): SyncDisposable => new SyncDisposable($recorder, 'first'),
        );
        $container->scoped(
            'second',
            static fn (): SyncDisposable => new SyncDisposable($recorder, 'second'),
        );

        $this->runInCoroutine(static function () use ($container): void {
            $container->get('first');
            $container->get('second');
        });

        self::assertSame(['dispose:second', 'dispose:first'], $recorder->events);
    }

    #[Test]
    public function itCallsSyncDisposeThenAwaitsAsyncDisposeOncePerInstance(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->scoped(
            'both',
            static fn (): BothDisposable => new BothDisposable($recorder, 'both'),
        );
        $container->alias('both.alias', 'both');

        $this->runInCoroutine(static function () use ($container): void {
            $container->get('both');
            $container->get('both.alias');
        });

        self::assertSame(['dispose:both', 'async:both'], $recorder->events);
    }

    #[Test]
    public function itAwaitsAsyncDisposeWhenAutomaticScopeCompletes(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->scoped(
            'async.scoped',
            static fn (): AsyncDisposableOnly => new AsyncDisposableOnly($recorder, 'auto', 0.005),
        );

        $this->runInCoroutine(static function () use ($container): void {
            $container->get('async.scoped');
        });

        self::assertSame(['async-start:auto', 'async-done:auto'], $recorder->events);
    }

    #[Test]
    public function itForwardsDisposeErrorsToLoopErrorHandler(): void
    {
        $errors = [];
        $this->loop->setErrorHandler(static function (\Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });

        $container = new Container();
        $container->scoped('throwing.sync', static fn (): ThrowingDisposable => new ThrowingDisposable('sync dispose'));
        $container->scoped(
            'throwing.async',
            static fn (): ThrowingAsyncDisposable => new ThrowingAsyncDisposable('async dispose'),
        );

        $this->runInCoroutine(static function () use ($container): void {
            $container->get('throwing.sync');
            $container->get('throwing.async');
        });

        self::assertCount(2, $errors);
        $messages = array_map(static fn (\Throwable $error): string => $error->getMessage(), $errors);
        sort($messages);
        self::assertSame(['async dispose', 'sync dispose'], $messages);
    }

    #[Test]
    public function itThrowsCoroutineRequiredWhenWithScopeCalledOutsideCoroutineWhileLoopRuns(): void
    {
        $container = new Container();
        $caught = null;
        $this->loop->delay(0.001, static function () use ($container, &$caught): void {
            try {
                $container->withScope(static fn (): int => 1);
            } catch (\Throwable $error) {
                $caught = $error;
            }
        });

        $this->loop->run();

        self::assertInstanceOf(CoroutineRequiredException::class, $caught);
    }

    #[Test]
    public function itUsesRootScopeOutsideCoroutinesAndResetsOnClose(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->scoped(
            'root.scoped',
            static fn (): SyncDisposable => new SyncDisposable($recorder, 'root'),
        );

        $first = $container->get('root.scoped');
        self::assertSame($first, $container->get('root.scoped'));
        self::assertSame([], $recorder->events);

        $container->close();

        self::assertSame(['dispose:root'], $recorder->events);

        $second = $container->get('root.scoped');
        self::assertNotSame($first, $second);
        $container->dispose();

        self::assertSame(['dispose:root', 'dispose:root'], $recorder->events);
    }

    #[Test]
    public function itDrivesLoopForAsyncRootScopeCloseOutsideCoroutine(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->scoped(
            'root.async',
            static fn (): AsyncDisposableOnly => new AsyncDisposableOnly($recorder, 'root', 0.005),
        );

        $container->get('root.async');
        $container->close();

        self::assertSame(['async-start:root', 'async-done:root'], $recorder->events);
    }

    #[Test]
    public function itReleasesScopedServiceWhenReregistered(): void
    {
        $container = new Container();
        $first = new \stdClass();
        $second = new \stdClass();
        $container->scoped('replaceable', static fn (): \stdClass => $first);

        self::assertSame($first, $container->get('replaceable'));

        $container->scoped('replaceable', static fn (): \stdClass => $second);

        self::assertSame($second, $container->get('replaceable'));
    }

    #[Test]
    public function itDisposesAsyncScopedServiceResolvedAfterScopeWasReleased(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $deferred = new Deferred();
        $instance = null;
        $container->scoped('late.scoped', static function () use (&$instance, $recorder, $deferred): Future {
            $instance = new SyncDisposable($recorder, 'late');

            return $deferred->getFuture();
        });

        $this->runInCoroutine(static function () use ($container, &$instance, $deferred): void {
            $container->withScope(static function () use ($container): string {
                $container->getAsync('late.scoped');

                return 'done';
            });

            self::assertNotNull($instance);
            $deferred->resolve($instance);
        });

        self::assertSame(['dispose:late'], $recorder->events);
    }

    #[Test]
    public function itAwaitsAsyncDisposalForScopedServiceResolvedAfterScopeWasReleased(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $deferred = new Deferred();
        $instance = null;
        $container->scoped('late.async.scoped', static function () use (&$instance, $recorder, $deferred): Future {
            $instance = new AsyncDisposableOnly($recorder, 'late', 0.001);

            return $deferred->getFuture();
        });

        $this->runInCoroutine(static function () use ($container, &$instance, $deferred): void {
            $container->withScope(static function () use ($container): string {
                $container->getAsync('late.async.scoped');

                return 'done';
            });

            self::assertNotNull($instance);
            $deferred->resolve($instance);
        });

        self::assertSame(['async-start:late', 'async-done:late'], $recorder->events);
    }

    #[Test]
    public function itResolvesSettledAsyncScopedFactorySynchronouslyInsideCoroutine(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $calls = 0;
        $instance = null;

        $container->scoped('settled.async', static function () use (&$calls, &$instance, $recorder): Future {
            $calls++;
            $instance = new SyncDisposable($recorder, 'settled');
            $deferred = new Deferred();
            $deferred->resolve($instance);

            return $deferred->getFuture();
        });

        $first = null;
        $second = null;

        $result = $this->runInCoroutine(static function () use ($container, $recorder, &$first, &$second): array {
            return $container->withScope(static function () use ($container, $recorder, &$first, &$second): array {
                $first = $container->get('settled.async');
                $second = $container->get('settled.async');

                return [
                    'same' => $first === $second,
                    'eventsInside' => $recorder->events,
                ];
            });
        });

        self::assertSame(1, $calls);
        self::assertTrue($result['same']);
        self::assertSame($instance, $first);
        self::assertSame($first, $second);
        self::assertSame([], $result['eventsInside']);
        self::assertSame(['dispose:settled'], $recorder->events);
    }

    #[Test]
    public function itReusesAsyncDisposalDriverAcrossOutsideWithScopeCalls(): void
    {
        $container = new Container();
        $recorder = new DisposalRecorder();
        $container->scoped(
            'scoped.async',
            static fn (): AsyncDisposableOnly => new AsyncDisposableOnly($recorder, 'driver', 0.001),
        );

        for ($i = 0; $i < 2; $i++) {
            $value = $container->withScope(static fn (): object => $container->get('scoped.async'));

            self::assertInstanceOf(AsyncDisposableOnly::class, $value);
            self::assertTrue($this->loop->isIdle());
        }

        self::assertSame(
            ['async-start:driver', 'async-done:driver', 'async-start:driver', 'async-done:driver'],
            $recorder->events,
        );
    }

    #[Test]
    public function itAwaitsFutureReturnedFromWithScopeCallbackOutsideCoroutine(): void
    {
        $container = new Container();
        $loop = $this->loop;

        $value = $container->withScope(static function () use ($loop): Future {
            $deferred = new Deferred($loop);
            $loop->queue(static function () use ($deferred): void {
                $deferred->resolve('async-result');
            });

            return $deferred->getFuture();
        });

        self::assertSame('async-result', $value);
        self::assertTrue($loop->isIdle());
    }

    #[Test]
    public function itPropagatesRejectedFutureReturnedFromWithScopeCallbackOutsideCoroutine(): void
    {
        $container = new Container();
        $loop = $this->loop;
        $error = new \RuntimeException('outside failure');

        try {
            $container->withScope(static function () use ($loop, $error): Future {
                $deferred = new Deferred($loop);
                $loop->queue(static function () use ($deferred, $error): void {
                    $deferred->reject($error);
                });

                return $deferred->getFuture();
            });
            self::fail('Expected rejection');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertTrue($loop->isIdle());
    }
}
