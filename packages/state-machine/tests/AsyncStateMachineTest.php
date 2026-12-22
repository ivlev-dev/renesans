<?php

declare(strict_types=1);

namespace Renesans\StateMachine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Deferred;
use Renesans\StateMachine\Exception\AsyncActionOutsideCoroutineException;
use Renesans\StateMachine\StateMachine;
use Renesans\StateMachine\TransitionContext;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;
use function Renesans\Coroutine\go;

require_once __DIR__ . '/StateMachineTestCase.php';

final class AsyncStateMachineTest extends StateMachineTestCase
{
    #[Test]
    public function asyncGuardIsAwaitedInsideCoroutine(): void
    {
        $log = [];
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->transition('idle', 'done', 'go', static function (TransitionContext $ctx) use (&$log) {
                return async(static function () use (&$log, $ctx): bool {
                    $log[] = 'guard:start:' . $ctx->payload;
                    delay(0.005);
                    $log[] = 'guard:end';
                    return $ctx->payload === 'ok';
                });
            })
            ->build();

        $future = async(static function () use ($machine, &$log) {
            $log[] = 'fire:start';
            $transition = $machine->fire('go', 'ok');
            $log[] = 'fire:end';
            return $transition;
        });

        go(static function () use (&$log): void {
            $log[] = 'other:start';
            delay(0.001);
            $log[] = 'other:end';
        });

        $this->runLoop();
        $result = $future->await();

        $this->assertNotNull($result);
        $this->assertSame('done', $machine->getState());
        $this->assertSame([
            'fire:start',
            'other:start',
            'guard:start:ok',
            'other:end',
            'guard:end',
            'fire:end',
        ], $log);
        $this->assertLoopIdle();
    }

    #[Test]
    public function asyncGuardUsesDeferredResolvedByAnotherCoroutine(): void
    {
        $deferred = new Deferred();
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->transition('idle', 'done', 'go', static fn () => $deferred->getFuture())
            ->build();

        $fire = async(static fn () => $machine->fire('go'));

        async(static function () use ($deferred): void {
            delay(0.002);
            $deferred->resolve(true);
        });

        $this->runLoop();
        $result = $fire->await();

        $this->assertSame('go', $result?->event);
        $this->assertSame('done', $machine->getState());
        $this->assertLoopIdle();
    }

    #[Test]
    public function asyncActionsAndHooksAreAwaitedInOrder(): void
    {
        $log = [];

        $asyncLog = static function (string $label, float $pause = 0.001) use (&$log): \Closure {
            return static function () use ($label, $pause, &$log) {
                return async(static function () use ($label, $pause, &$log): void {
                    $log[] = $label . ':start';
                    delay($pause);
                    $log[] = $label . ':end';
                });
            };
        };

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->onEnter('a', $asyncLog('enter:a'))
            ->onExit('a', $asyncLog('exit:a'))
            ->transition('a', 'b', 'go', null, $asyncLog('action:go'))
            ->onEnter('b', $asyncLog('enter:b'))
            ->build();

        $future = async(static fn () => $machine->fire('go'));

        $this->runLoop();
        $result = $future->await();

        $this->assertSame('go', $result?->event);
        $this->assertSame('b', $machine->getState());
        $this->assertSame([
            'enter:a:start',
            'enter:a:end',
            'exit:a:start',
            'exit:a:end',
            'action:go:start',
            'action:go:end',
            'enter:b:start',
            'enter:b:end',
        ], $log);
        $this->assertLoopIdle();
    }

    #[Test]
    public function asyncGuardOutsideCoroutineThrowsAndLeavesStateUnchanged(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->transition('idle', 'done', 'go', static fn () => async(static fn (): bool => true))
            ->build();

        try {
            $machine->fire('go');
            $this->fail('Expected exception');
        } catch (AsyncActionOutsideCoroutineException) {
            $this->assertSame('idle', $machine->getState());
            $this->assertNull($machine->getLastTransition());
        }

        $this->runLoop();
        $this->assertLoopIdle();
    }

    #[Test]
    public function asyncActionOutsideCoroutineThrowsAndLeavesStateUnchanged(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->transition('idle', 'done', 'go', null, static fn () => async(static function (): void {
                delay(0);
            }))
            ->build();

        try {
            $machine->fire('go');
            $this->fail('Expected exception');
        } catch (AsyncActionOutsideCoroutineException) {
            $this->assertSame('idle', $machine->getState());
        }

        $this->runLoop();
        $this->assertLoopIdle();
    }

    #[Test]
    public function asyncEntryOutsideCoroutineThrowsAndCanBeRetriedInsideCoroutine(): void
    {
        $started = 0;
        $deferred = new Deferred();
        $deferred->resolve(null);
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->onEnter('idle', static function () use (&$started, $deferred) {
                $started++;
                return $deferred->getFuture();
            })
            ->build();

        try {
            $machine->start();
            $this->fail('Expected exception');
        } catch (AsyncActionOutsideCoroutineException) {
            $this->assertFalse($machine->isStarted());
            $this->assertSame(1, $started);
        }

        $future = async(static function () use ($machine): void {
            $machine->start();
        });

        $this->runLoop();
        $future->await();

        $this->assertTrue($machine->isStarted());
        $this->assertSame(2, $started);
        $this->assertLoopIdle();
    }

    #[Test]
    public function canAwaitsAsyncGuardInsideCoroutine(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->transition('idle', 'done', 'go', static function (TransitionContext $ctx) {
                return async(static function () use ($ctx): bool {
                    delay(0.001);
                    return $ctx->payload === true;
                });
            })
            ->build();

        $results = [];
        $future = async(static function () use ($machine, &$results): void {
            $results[] = $machine->can('go', false);
            $results[] = $machine->can('go', true);
        });

        $this->runLoop();
        $future->await();

        $this->assertSame([false, true], $results);
        $this->assertSame('idle', $machine->getState());
        $this->assertLoopIdle();
    }

    #[Test]
    public function canWithAsyncGuardOutsideCoroutineThrows(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->transition('idle', 'done', 'go', static fn () => async(static fn (): bool => true))
            ->build();

        $this->expectException(AsyncActionOutsideCoroutineException::class);
        $machine->can('go');
    }

    #[Test]
    public function asyncOnUnhandledHandlerIsAwaited(): void
    {
        $log = [];
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->onUnhandled(static function (string $event) use (&$log) {
                return async(static function () use ($event, &$log): void {
                    $log[] = 'unhandled:start';
                    delay(0.002);
                    $log[] = 'unhandled:end:' . $event;
                });
            })
            ->build();

        $future = async(static function () use ($machine, &$log) {
            $log[] = 'fire:start';
            $result = $machine->fire('x');
            $log[] = 'fire:end';
            return $result;
        });

        $this->runLoop();
        $result = $future->await();

        $this->assertNull($result);
        $this->assertSame(['fire:start', 'unhandled:start', 'unhandled:end:x', 'fire:end'], $log);
        $this->assertLoopIdle();
    }

    #[Test]
    public function concurrentFiresAreSerializedAndEachAwaitsItsOwnResult(): void
    {
        $events = [];
        $counter = 0;

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('busy')
            ->transition('idle', 'busy', 'tick', null, static function (TransitionContext $ctx) use (&$events, &$counter) {
                return async(static function () use ($ctx, &$events, &$counter): void {
                    $events[] = 'begin:' . $ctx->payload;
                    delay(0.001);
                    $counter++;
                    $events[] = 'end:' . $ctx->payload;
                });
            })
            ->transition('busy', 'idle', 'tick', null, static function (TransitionContext $ctx) use (&$events, &$counter) {
                return async(static function () use ($ctx, &$events, &$counter): void {
                    $events[] = 'begin:' . $ctx->payload;
                    delay(0.001);
                    $counter++;
                    $events[] = 'end:' . $ctx->payload;
                });
            })
            ->build();

        $futures = [];
        for ($i = 0; $i < 10; $i++) {
            $futures[] = async(static function () use ($machine, $i) {
                return $machine->fire('tick', $i);
            });
        }

        $this->runLoop(5.0);
        $results = [];
        foreach ($futures as $future) {
            $results[] = $future->await();
        }

        $this->assertSame(10, $counter);
        $this->assertSame('idle', $machine->getState());
        $this->assertCount(10, $results);

        foreach ($results as $index => $result) {
            $this->assertNotNull($result);
            $this->assertSame('tick', $result->event);
            $this->assertSame($index % 2 === 0 ? 'idle' : 'busy', $result->from);
            $this->assertSame($index % 2 === 0 ? 'busy' : 'idle', $result->to);
        }

        for ($i = 0; $i < 10; $i++) {
            $this->assertSame('begin:' . $i, $events[$i * 2]);
            $this->assertSame('end:' . $i, $events[$i * 2 + 1]);
        }

        $this->assertLoopIdle();
    }

    #[Test]
    public function awaitingCoroutineReceivesExceptionFromQueuedEvent(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('busy')
            ->transition('idle', 'busy', 'go', null, static function () {
                return async(static function (): void {
                    delay(0.01);
                });
            })
            ->transition('busy', 'idle', 'fail', static function (): bool {
                throw new \RuntimeException('queued guard failed');
            })
            ->build();

        $firstError = null;
        $first = async(static function () use ($machine, &$firstError): void {
            try {
                $machine->fire('go');
            } catch (\RuntimeException $error) {
                $firstError = $error->getMessage();
            }
        });
        $secondError = null;
        $second = async(static function () use ($machine, &$secondError): void {
            try {
                $machine->fire('fail');
            } catch (\RuntimeException $error) {
                $secondError = $error->getMessage();
            }
        });

        $this->runLoop();
        $first->await();
        $second->await();

        $this->assertSame('queued guard failed', $firstError);
        $this->assertSame('queued guard failed', $secondError);
        $this->assertSame('busy', $machine->getState());
        $this->assertLoopIdle();

        $machine->setContext(null);
        $result = async(static fn () => $machine->fire('unknown'));
        $this->runLoop();
        $this->assertNull($result->await());
        $this->assertLoopIdle();
    }

    #[Test]
    public function exceptionInCurrentEventRejectsAllQueuedWaiters(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('busy')
            ->transition('idle', 'busy', 'go', null, static function () {
                return async(static function (): void {
                    delay(0.005);
                    throw new \RuntimeException('current failed');
                });
            })
            ->transition('busy', 'idle', 'next1')
            ->transition('busy', 'idle', 'next2')
            ->build();

        $errors = [];
        $first = async(static function () use ($machine, &$errors): void {
            try {
                $machine->fire('go');
            } catch (\RuntimeException $error) {
                $errors['first'] = $error->getMessage();
            }
        });

        $second = async(static function () use ($machine, &$errors): void {
            try {
                $machine->fire('next1');
            } catch (\RuntimeException $error) {
                $errors['second'] = $error->getMessage();
            }
        });

        $third = async(static function () use ($machine, &$errors): void {
            try {
                $machine->fire('next2');
            } catch (\RuntimeException $error) {
                $errors['third'] = $error->getMessage();
            }
        });

        $this->runLoop();
        $first->await();
        $second->await();
        $third->await();

        $this->assertSame([
            'first' => 'current failed',
            'second' => 'current failed',
            'third' => 'current failed',
        ], $errors);
        $this->assertSame('idle', $machine->getState());
        $this->assertLoopIdle();

        $retry = async(static fn () => $machine->fire('unknown'));
        $this->runLoop();
        $this->assertNull($retry->await());
        $this->assertLoopIdle();
    }
}
