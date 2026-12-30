<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Exception\AggregateException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

/**
 * @template T
 */
final class Future
{
    /**
     * @internal
     * @param Deferred<T> $deferred
     */
    public function __construct(
        private readonly Deferred $deferred,
    ) {
    }

    public function __destruct()
    {
        $this->deferred->notifyFutureAbandoned();
    }

    public function isPending(): bool
    {
        return !$this->deferred->isSettled();
    }

    public function isSettled(): bool
    {
        return $this->deferred->isSettled();
    }

    public function isFulfilled(): bool
    {
        return $this->deferred->isFulfilled();
    }

    public function isRejected(): bool
    {
        return $this->deferred->isRejected();
    }

    /**
     * @param CancellationToken|null $token
     * @return T
     */
    public function await(?CancellationToken $token = null): mixed
    {
        return $this->deferred->await($token);
    }

    /**
     * @template R
     * @param callable(T): R $onFulfilled
     * @param (callable(\Throwable): R)|null $onRejected
     * @return Future<R>
     */
    public function then(callable $onFulfilled, ?callable $onRejected = null): Future
    {
        $child = new Deferred($this->deferred->getLoop());

        if ($this->deferred->reportsUnhandledErrors()) {
            $child->enableUnhandledReporting();
        }

        $this->deferred->whenSettled(static function (bool $fulfilled, mixed $payload) use (
            $onFulfilled,
            $onRejected,
            $child,
        ): void {
            if ($child->isSettled()) {
                return;
            }

            try {
                if ($fulfilled) {
                    $result = $onFulfilled($payload);
                } elseif ($onRejected !== null) {
                    $result = $onRejected($payload);
                } else {
                    $child->reject($payload);
                    return;
                }

                $child->resolve($result);
            } catch (\Throwable $error) {
                $child->reject($error);
            }
        });

        return new Future($child);
    }

    /**
     * @template R
     * @param callable(\Throwable): R $onRejected
     * @return Future<T|R>
     */
    public function catch(callable $onRejected): Future
    {
        return $this->then(
            static fn (mixed $value): mixed => $value,
            $onRejected,
        );
    }

    /**
     * @param callable(): void $onFinally
     * @return Future<T>
     */
    public function finally(callable $onFinally): Future
    {
        $child = new Deferred($this->deferred->getLoop());

        if ($this->deferred->reportsUnhandledErrors()) {
            $child->enableUnhandledReporting();
        }

        $this->deferred->whenSettled(static function (bool $fulfilled, mixed $payload) use (
            $onFinally,
            $child,
        ): void {
            if ($child->isSettled()) {
                return;
            }

            try {
                $onFinally();
            } catch (\Throwable $error) {
                $child->reject($error);
                return;
            }

            if ($fulfilled) {
                $child->resolve($payload);
            } else {
                $child->reject($payload);
            }
        });

        return new Future($child);
    }

    /**
     * @template R
     * @param callable(T): R $mapper
     * @return Future<R>
     */
    public function map(callable $mapper): Future
    {
        return $this->then($mapper);
    }

    /**
     * @internal
     */
    public function getLoop(): EventLoop
    {
        return $this->deferred->getLoop();
    }

    /**
     * @internal
     * @return Deferred<T>
     */
    public function getDeferred(): Deferred
    {
        return $this->deferred;
    }

    /**
     * @template K
     * @param iterable<K, Future<mixed>> $futures
     * @return Future<array<K, mixed>>
     */
    public static function all(iterable $futures): Future
    {
        $items = self::collect($futures);
        $deferred = new Deferred(self::resolveLoop());
        self::inheritUnhandledReporting($deferred, $items);
        $count = \count($items);

        if ($count === 0) {
            $deferred->resolve([]);
            return new Future($deferred);
        }

        $results = \array_fill_keys(\array_keys($items), null);
        $remaining = $count;
        $subscriptions = [];

        foreach ($items as $key => $future) {
            $subscription = $future->deferred->whenSettled(static function (bool $fulfilled, mixed $payload) use (
                $key,
                &$results,
                &$remaining,
                &$subscriptions,
                $deferred,
            ): void {
                if ($deferred->isSettled()) {
                    return;
                }

                if (!$fulfilled) {
                    foreach ($subscriptions as [$targetDeferred, $handlerId]) {
                        $targetDeferred->unsubscribeHandler($handlerId);
                    }

                    $subscriptions = [];
                    $deferred->reject($payload);
                    return;
                }

                $results[$key] = $payload;
                $remaining--;

                if ($remaining === 0) {
                    foreach ($subscriptions as [$targetDeferred, $handlerId]) {
                        $targetDeferred->unsubscribeHandler($handlerId);
                    }

                    $subscriptions = [];
                    $deferred->resolve($results);
                }
            });

            if ($subscription > 0) {
                $subscriptions[] = [$future->deferred, $subscription];
            }
        }

        return new Future($deferred);
    }

    /**
     * @param iterable<mixed, Future<mixed>> $futures
     * @return Future<mixed>
     */
    public static function race(iterable $futures): Future
    {
        $items = self::collect($futures);

        if ($items === []) {
            throw new \InvalidArgumentException('race() requires at least one future');
        }

        $deferred = new Deferred(self::resolveLoop());
        self::inheritUnhandledReporting($deferred, $items);
        $subscriptions = [];

        foreach ($items as $future) {
            $subscription = $future->deferred->whenSettled(static function (bool $fulfilled, mixed $payload) use (
                &$subscriptions,
                $deferred,
            ): void {
                if ($deferred->isSettled()) {
                    return;
                }

                foreach ($subscriptions as [$targetDeferred, $handlerId]) {
                    $targetDeferred->unsubscribeHandler($handlerId);
                }

                $subscriptions = [];

                if ($fulfilled) {
                    $deferred->resolve($payload);
                } else {
                    $deferred->reject($payload);
                }
            });

            if ($subscription > 0) {
                $subscriptions[] = [$future->deferred, $subscription];
            }
        }

        return new Future($deferred);
    }

    /**
     * @param iterable<mixed, Future<mixed>> $futures
     * @return Future<mixed>
     */
    public static function any(iterable $futures): Future
    {
        $items = self::collect($futures);

        if ($items === []) {
            throw new \InvalidArgumentException('any() requires at least one future');
        }

        $deferred = new Deferred(self::resolveLoop());
        self::inheritUnhandledReporting($deferred, $items);
        $errors = [];
        $remaining = \count($items);
        $subscriptions = [];

        foreach ($items as $key => $future) {
            $subscription = $future->deferred->whenSettled(static function (bool $fulfilled, mixed $payload) use (
                $key,
                &$errors,
                &$remaining,
                &$subscriptions,
                $deferred,
            ): void {
                if ($deferred->isSettled()) {
                    return;
                }

                foreach ($subscriptions as [$targetDeferred, $handlerId]) {
                    $targetDeferred->unsubscribeHandler($handlerId);
                }

                $subscriptions = [];

                if ($fulfilled) {
                    $deferred->resolve($payload);
                    return;
                }

                $errors[$key] = $payload;
                $remaining--;

                if ($remaining === 0) {
                    $deferred->reject(new AggregateException($errors));
                }
            });

            if ($subscription > 0) {
                $subscriptions[] = [$future->deferred, $subscription];
            }
        }

        return new Future($deferred);
    }

    /**
     * @param iterable<mixed, mixed> $futures
     * @return array<int|string, Future<mixed>>
     */
    private static function collect(iterable $futures): array
    {
        $items = [];

        foreach ($futures as $key => $future) {
            if (!$future instanceof self) {
                throw new \InvalidArgumentException('All combinator inputs must be Future instances');
            }

            $items[$key] = $future;
        }

        return $items;
    }

    /**
     * @param Deferred<mixed> $deferred
     * @param array<int|string, Future<mixed>> $items
     */
    private static function inheritUnhandledReporting(Deferred $deferred, array $items): void
    {
        foreach ($items as $future) {
            if ($future->deferred->reportsUnhandledErrors()) {
                $deferred->enableUnhandledReporting();
                return;
            }
        }
    }

    private static function resolveLoop(): EventLoop
    {
        return Coroutine::getCurrent()?->getLoop() ?? Loop::get();
    }
}
