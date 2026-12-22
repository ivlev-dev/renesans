<?php

declare(strict_types=1);

namespace Renesans\DI\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';
require_once __DIR__ . '/ContainerTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Future;
use Renesans\DI\Container;
use Renesans\DI\Exception\CoroutineRequiredException;
use Renesans\DI\Exception\NotFoundException;
use Renesans\DI\Lifetime;
use Renesans\DI\Tests\Fixtures\AsyncDep;
use Renesans\DI\Tests\Fixtures\ConsumerOfAsync;

use function Renesans\Coroutine\delay;
use function Renesans\Coroutine\timeout;

final class AsyncTest extends ContainerTestCase
{
    #[Test]
    public function itAwaitsAsyncFactoryInsideCoroutine(): void
    {
        $container = new Container();
        $calls = 0;
        $loop = $this->loop;

        $container->factory('async.value', static function () use (&$calls, $loop): Future {
            $calls++;
            $deferred = new Deferred($loop);
            $loop->delay(0.005, static function () use ($deferred): void {
                $deferred->resolve('delayed-value');
            });

            return $deferred->getFuture();
        }, Lifetime::Singleton);

        $result = $this->runInCoroutine(static function () use ($container): array {
            return [
                $container->get('async.value'),
                $container->get('async.value'),
            ];
        });

        self::assertSame(['delayed-value', 'delayed-value'], $result);
        self::assertSame(1, $calls);
    }

    #[Test]
    public function itThrowsCoroutineRequiredOutsideCoroutineForAsyncService(): void
    {
        $container = new Container();
        $container->factory('async.value', static function (): Future {
            $deferred = new Deferred();
            $deferred->resolve('value');

            return $deferred->getFuture();
        });

        $this->expectException(CoroutineRequiredException::class);
        $this->expectExceptionMessage('async.value');

        $container->get('async.value');
    }

    #[Test]
    public function itResolvesAsyncServiceWithGetAsyncOutsideCoroutine(): void
    {
        $container = new Container();
        $loop = $this->loop;

        $container->factory('async.value', static function () use ($loop): Future {
            $deferred = new Deferred($loop);
            $loop->delay(0.005, static function () use ($deferred): void {
                $deferred->resolve('value');
            });

            return $deferred->getFuture();
        });

        $future = $container->getAsync('async.value');
        self::assertInstanceOf(Future::class, $future);
        self::assertFalse($future->isSettled());

        $guard = timeout($future, 5.0);
        $loop->run();

        self::assertSame('value', $guard->await());
    }

    #[Test]
    public function itReturnsRejectedFutureInsteadOfThrowingSynchronously(): void
    {
        $container = new Container();

        $missing = $container->getAsync('missing.service');
        self::assertTrue($missing->isRejected());

        try {
            $missing->await();
            self::fail('Expected NotFoundException');
        } catch (NotFoundException) {
            self::addToAssertionCount(1);
        }

        $container->factory('broken.factory', static function (): mixed {
            throw new \RuntimeException('factory failed');
        });

        $rejected = $container->getAsync('broken.factory');
        self::assertTrue($rejected->isRejected());

        try {
            $rejected->await();
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('factory failed', $exception->getMessage());
        }
    }

    #[Test]
    public function itPropagatesRejectedFutureAndFactoryException(): void
    {
        $container = new Container();
        $error = new \RuntimeException('async failure');

        $container->factory('failing.async', static function () use ($error): Future {
            $deferred = new Deferred();
            $deferred->reject($error);

            return $deferred->getFuture();
        });

        $future = $container->getAsync('failing.async');
        self::assertTrue($future->isRejected());

        try {
            $future->await();
            self::fail('Expected original error');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        $this->runInCoroutine(static function () use ($container): void {
            try {
                $container->get('failing.async');
                self::fail('Expected original error');
            } catch (\RuntimeException $caught) {
                self::assertSame('async failure', $caught->getMessage());
            }
        });

        $container->singleton('throwing.factory', static function (): mixed {
            throw new \LogicException('sync boom');
        });

        try {
            $container->get('throwing.factory');
            self::fail('Expected LogicException');
        } catch (\LogicException $caught) {
            self::assertSame('sync boom', $caught->getMessage());
        }
    }

    #[Test]
    public function itSharesOnePendingAsyncSingletonAcrossConcurrentCoroutines(): void
    {
        $container = new Container();
        $calls = 0;
        $loop = $this->loop;

        $container->factory('shared.singleton', static function () use (&$calls, $loop): Future {
            $calls++;
            $deferred = new Deferred($loop);
            $loop->delay(0.01, static function () use ($deferred): void {
                $deferred->resolve(new \stdClass());
            });

            return $deferred->getFuture();
        }, Lifetime::Singleton);

        $callbacks = [];

        for ($i = 0; $i < 12; $i++) {
            $callbacks[] = static fn (): mixed => $container->get('shared.singleton');
        }

        $results = $this->runConcurrently($callbacks);

        self::assertCount(12, $results);
        self::assertSame(1, $calls);

        $first = $results[0];
        self::assertInstanceOf(\stdClass::class, $first);

        foreach ($results as $result) {
            self::assertSame($first, $result);
        }

        self::assertSame($first, $container->getAsync('shared.singleton')->await());
    }

    #[Test]
    public function itRetriesAsyncSingletonCreationAfterFailure(): void
    {
        $container = new Container();
        $calls = 0;
        $loop = $this->loop;

        $container->factory('flaky.singleton', static function () use (&$calls, $loop): Future {
            $calls++;
            $deferred = new Deferred($loop);

            if ($calls === 1) {
                $deferred->reject(new \RuntimeException('first attempt failed'));

                return $deferred->getFuture();
            }

            $deferred->resolve('recovered');

            return $deferred->getFuture();
        }, Lifetime::Singleton);

        $result = $this->runInCoroutine(static function () use ($container): array {
            $firstError = null;

            try {
                $container->get('flaky.singleton');
            } catch (\RuntimeException $error) {
                $firstError = $error->getMessage();
            }

            return [$firstError, $container->get('flaky.singleton')];
        });

        self::assertSame(['first attempt failed', 'recovered'], $result);
        self::assertSame(2, $calls);
    }

    #[Test]
    public function itCancelsOneWaiterWithoutBreakingOtherWaiters(): void
    {
        $container = new Container();
        $calls = 0;
        $loop = $this->loop;

        $container->factory('slow.singleton', static function () use (&$calls, $loop): Future {
            $calls++;
            $deferred = new Deferred($loop);
            $loop->delay(0.02, static function () use ($deferred): void {
                $deferred->resolve('slow-value');
            });

            return $deferred->getFuture();
        }, Lifetime::Singleton);

        $first = Coroutine::create(static fn (): mixed => $container->get('slow.singleton'));
        $second = Coroutine::create(static fn (): mixed => $container->get('slow.singleton'));
        Coroutine::create(static function () use ($first): void {
            delay(0.005);
            $first->cancel();
        });

        $guard = timeout($second->getFuture(), 5.0);
        $loop->run();

        self::assertSame('slow-value', $guard->await());
        self::assertSame(1, $calls);
        self::assertTrue($first->getFuture()->isRejected());

        try {
            $first->getFuture()->await();
            self::fail('Expected cancellation');
        } catch (OperationCancelledException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itResolvesAsyncDependenciesOfAutowiredClasses(): void
    {
        $container = new Container();
        $loop = $this->loop;

        $container->factory(AsyncDep::class, static function () use ($loop): Future {
            $deferred = new Deferred($loop);
            $loop->delay(0.005, static function () use ($deferred): void {
                $deferred->resolve(new AsyncDep('nested'));
            });

            return $deferred->getFuture();
        }, Lifetime::Singleton);

        $result = $this->runInCoroutine(static function () use ($container): ConsumerOfAsync {
            return $container->get(ConsumerOfAsync::class);
        });

        self::assertSame('nested', $result->dep->value);
    }

    #[Test]
    public function itReturnsFutureFromGetAsyncInsideCoroutineWithoutAwaitedImplicitly(): void
    {
        $container = new Container();

        $container->factory(AsyncDep::class, static function (): Future {
            $deferred = new Deferred();
            $deferred->resolve(new AsyncDep('inside'));

            return $deferred->getFuture();
        });

        $result = $this->runInCoroutine(static function () use ($container): string {
            $future = $container->getAsync(AsyncDep::class);
            self::assertInstanceOf(Future::class, $future);

            return $future->await()->value;
        });

        self::assertSame('inside', $result);
    }
}
