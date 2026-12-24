<?php

declare(strict_types=1);

namespace Renesans\Coroutine;

use Renesans\Coroutine\Exception\TimeoutException;
use Renesans\Coroutine\Internal\TimeUtil;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\StreamWatcher;
use Renesans\EventLoop\Timer;
use Time\Duration;

/**
 * @template T
 * @param callable(): T $callback
 * @return Future<T>
 */
function async(callable $callback, mixed ...$args): Future
{
    $coroutine = Coroutine::create($callback, ...$args);
    $future = $coroutine->getFuture();
    $future->getDeferred()->enableUnhandledReporting();

    return $future;
}

function go(callable $callback, mixed ...$args): Coroutine
{
    $coroutine = Coroutine::create($callback, ...$args);
    $coroutine->forwardUnhandledErrorsToLoop();

    return $coroutine;
}

/**
 * @template T
 * @param Future<T> $future
 * @return T
 */
function await(Future $future, ?CancellationToken $token = null): mixed
{
    return $future->await($token);
}

function delay(Duration|int|float $seconds, ?CancellationToken $token = null): void
{
    if ($token === null && ($seconds === 0 || $seconds === 0.0)) {
        Coroutine::yieldCurrent();
        return;
    }

    TimeUtil::validate($seconds);
    $coroutine = Coroutine::requireCurrent();

    if ($token !== null) {
        $token->throwIfCancelled();
    }

    $loop = $coroutine->getLoop();

    if (TimeUtil::isZero($seconds)) {
        $cancelled = false;
        $tokenId = null;

        if ($token !== null) {
            $tokenId = $token->addListener(static function () use (&$cancelled, &$tokenId, $coroutine, $token): void {
                if ($cancelled) {
                    return;
                }

                $cancelled = true;

                if ($tokenId !== null) {
                    $token->removeListener($tokenId);
                    $tokenId = null;
                }

                $coroutine->resumeWithError($token->getCancellationError());
            });
        }

        $loop->queue(static function () use (&$cancelled, &$tokenId, $coroutine, $token): void {
            if ($cancelled) {
                return;
            }

            $cancelled = true;

            if ($token !== null && $tokenId !== null) {
                $token->removeListener($tokenId);
                $tokenId = null;
            }

            $coroutine->resume(null);
        });

        $onCancel = static function () use (&$cancelled, &$tokenId, $token): void {
            $cancelled = true;

            if ($token !== null && $tokenId !== null) {
                $token->removeListener($tokenId);
                $tokenId = null;
            }
        };

        Coroutine::suspend($onCancel);
        return;
    }

    $state = new class () {
        public bool $cancelled = false;
        public ?Timer $timer = null;
        public ?int $tokenId = null;
    };

    $state->timer = $loop->delay($seconds, static function () use ($state, $coroutine, $token): void {
        if ($state->cancelled) {
            return;
        }

        $state->cancelled = true;

        if ($token !== null && $state->tokenId !== null) {
            $token->removeListener($state->tokenId);
            $state->tokenId = null;
        }

        $coroutine->resume(null);
    });

    if ($token !== null) {
        $state->tokenId = $token->addListener(static function () use ($state, $coroutine, $token): void {
            if ($state->cancelled) {
                return;
            }

            $state->cancelled = true;

            $state->timer?->cancel();

            if ($state->tokenId !== null) {
                $token->removeListener($state->tokenId);
                $state->tokenId = null;
            }

            $coroutine->resumeWithError($token->getCancellationError());
        });
    }

    $onCancel = static function () use ($state, $token): void {
        $state->cancelled = true;

        $state->timer?->cancel();

        if ($token !== null && $state->tokenId !== null) {
            $token->removeListener($state->tokenId);
            $state->tokenId = null;
        }
    };

    Coroutine::suspend($onCancel);
}

function sleep(Duration|int|float $seconds, ?CancellationToken $token = null): void
{
    delay($seconds, $token);
}

/**
 * @template T
 * @param Future<T> $future
 * @return Future<T>
 */
function timeout(Future $future, Duration|int|float $seconds, ?string $message = null): Future
{
    TimeUtil::validate($seconds);
    $loop = Coroutine::getCurrent()?->getLoop() ?? $future->getLoop();
    $result = new Deferred($loop);

    if ($future->getDeferred()->reportsUnhandledErrors()) {
        $result->enableUnhandledReporting();
    }

    $timer = $loop->delay($seconds, static function () use ($loop, $result, $message): void {
        $loop->queue(static function () use ($result, $message): void {
            if (!$result->isSettled()) {
                $result->reject(new TimeoutException($message ?? 'Operation timed out'));
            }
        });
    });

    $future->getDeferred()->whenSettled(static function (bool $fulfilled, mixed $payload) use ($result, $timer): void {
        $timer->cancel();

        if ($result->isSettled()) {
            return;
        }

        if ($fulfilled) {
            $result->resolve($payload);
        } else {
            $result->reject($payload);
        }
    });

    return $result->getFuture();
}

function awaitReadable(mixed $stream, ?CancellationToken $token = null): void
{
    awaitStream($stream, true, $token);
}

function awaitWritable(mixed $stream, ?CancellationToken $token = null): void
{
    awaitStream($stream, false, $token);
}

/**
 * @template K
 * @param iterable<K, Future<mixed>> $futures
 * @return Future<array<K, mixed>>
 */
function all(iterable $futures): Future
{
    return Future::all($futures);
}

/**
 * @param iterable<mixed, Future<mixed>> $futures
 * @return Future<mixed>
 */
function race(iterable $futures): Future
{
    return Future::race($futures);
}

/**
 * @param iterable<mixed, Future<mixed>> $futures
 * @return Future<mixed>
 */
function any(iterable $futures): Future
{
    return Future::any($futures);
}

/**
 * @internal
 */
function awaitStream(mixed $stream, bool $readable, ?CancellationToken $token): void
{
    $coroutine = Coroutine::requireCurrent();

    if ($token !== null) {
        $token->throwIfCancelled();
    }

    $loop = $coroutine->getLoop();
    $active = true;
    $tokenState = new class () {
        public ?int $id = null;
    };

    $callback = static function (mixed $stream, StreamWatcher $w) use (
        &$active,
        $tokenState,
        $coroutine,
        $token,
    ): void {
        if (!$active) {
            return;
        }

        $active = false;

        if ($token !== null && $tokenState->id !== null) {
            $token->removeListener($tokenState->id);
            $tokenState->id = null;
        }

        $w->cancel();
        $coroutine->resume(null);
    };

    $watcher = $readable
        ? $loop->onReadable($stream, $callback, true)
        : $loop->onWritable($stream, $callback, true);

    if ($token !== null) {
        $tokenState->id = $token->addListener(static function () use (
            &$active,
            $watcher,
            $tokenState,
            $coroutine,
            $token,
        ): void {
            if (!$active) {
                return;
            }

            $active = false;

            if ($tokenState->id !== null) {
                $token->removeListener($tokenState->id);
                $tokenState->id = null;
            }

            $watcher->cancel();
            $coroutine->resumeWithError($token->getCancellationError());
        });
    }

    $onCancel = static function () use (&$active, $watcher, $tokenState, $token): void {
        if ($active) {
            $active = false;
            $watcher->cancel();
        }

        if ($token !== null && $tokenState->id !== null) {
            $token->removeListener($tokenState->id);
            $tokenState->id = null;
        }
    };

    try {
        Coroutine::suspend($onCancel);
    } finally {
        if ($active) {
            $active = false;
            $watcher->cancel();
        }

        if ($token !== null && $tokenState->id !== null) {
            $token->removeListener($tokenState->id);
        }
    }
}
