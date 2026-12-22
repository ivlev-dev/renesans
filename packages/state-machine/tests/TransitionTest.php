<?php

declare(strict_types=1);

namespace Renesans\StateMachine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\StateMachine\StateMachine;
use Renesans\StateMachine\Transition;
use Renesans\StateMachine\TransitionContext;

require_once __DIR__ . '/StateMachineTestCase.php';

final class TransitionTest extends StateMachineTestCase
{
    #[Test]
    public function linearTransitionsAndAutoStart(): void
    {
        $log = [];

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('loading')
            ->state('ready')
            ->state('done')
            ->finalState('done')
            ->onEnter('idle', static function (TransitionContext $context) use (&$log): void {
                $log[] = 'enter:' . $context->to;
                $log[] = 'start:' . $context->event . ':' . $context->from . ':' . $context->to . ':' . \var_export($context->payload, true);
            })
            ->transition('idle', 'loading', 'load')
            ->transition('loading', 'ready', 'loaded')
            ->transition('ready', 'done', 'finish')
            ->build();

        $this->assertSame('idle', $machine->getState());
        $this->assertFalse($machine->isStarted());
        $this->assertFalse($machine->isFinal());
        $this->assertNull($machine->getLastTransition());

        $first = $machine->fire('load', ['id' => 1]);

        $this->assertInstanceOf(Transition::class, $first);
        $this->assertSame('idle', $first->from);
        $this->assertSame('loading', $first->to);
        $this->assertSame('load', $first->event);
        $this->assertSame($first, $machine->getLastTransition());
        $this->assertTrue($machine->isStarted());
        $this->assertSame('loading', $machine->getState());
        $this->assertSame(['enter:idle', 'start:::idle:NULL'], $log);

        $second = $machine->fire('loaded');
        $this->assertSame('ready', $machine->getState());
        $this->assertSame($second, $machine->getLastTransition());

        $third = $machine->fire('finish');
        $this->assertNotNull($third);
        $this->assertSame('done', $machine->getState());
        $this->assertTrue($machine->isFinal());
        $this->assertSame($third, $machine->getLastTransition());
        $this->assertSame($third->getName(), 'ready --finish--> done');
    }

    #[Test]
    public function startExecutesEntryOnlyOnceAndRepeatedStartIsNoOp(): void
    {
        $count = 0;

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->onEnter('idle', static function () use (&$count): void {
                $count++;
            })
            ->build();

        $machine->start();
        $machine->start();

        $this->assertSame(1, $count);
        $this->assertTrue($machine->isStarted());

        $machine->fire('unknown');
        $this->assertSame(1, $count);
    }

    #[Test]
    public function unhandledEventReturnsNullAndKeepsState(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->transition('idle', 'done', 'go')
            ->build();

        $machine->start();
        $result = $machine->fire('nope', ['x' => 1]);

        $this->assertNull($result);
        $this->assertSame('idle', $machine->getState());
        $this->assertNull($machine->getLastTransition());
        $this->assertTrue($machine->isStarted());
    }

    #[Test]
    public function transitionsAreOrderedByPriorityDescendingThenOrderAscending(): void
    {
        $log = [];
        $context = new \stdClass();
        $context->allowed = false;

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('a')
            ->state('b')
            ->state('c')
            ->transition(
                'idle',
                'a',
                'go',
                static function (TransitionContext $ctx) use (&$log): bool {
                    $log[] = 'guard:a';
                    return true;
                },
                static function (TransitionContext $ctx) use (&$log): void {
                    $log[] = 'action:a';
                    $ctx->getContext()->allowed = true;
                },
                priority: 1,
            )
            ->transition(
                'idle',
                'b',
                'go',
                static function (TransitionContext $ctx) use (&$log): bool {
                    $log[] = 'guard:b';
                    return $ctx->getContext()->allowed;
                },
                priority: 5,
            )
            ->transition(
                'idle',
                'c',
                'go',
                static function (TransitionContext $ctx) use (&$log): bool {
                    $log[] = 'guard:c';
                    return $ctx->getContext()->allowed;
                },
                priority: 5,
            )
            ->build($context);

        $result = $machine->fire('go');

        $this->assertNotNull($result);
        $this->assertSame('a', $result->to);
        $this->assertSame(['guard:b', 'guard:c', 'guard:a', 'action:a'], $log);
        $this->assertSame('a', $machine->getState());
        $this->assertTrue($context->allowed);
    }

    #[Test]
    public function guardReturnsFalseFallsBackToNextTransition(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('high')
            ->state('low')
            ->transition('idle', 'high', 'go', static fn (): bool => false, priority: 10)
            ->transition('idle', 'low', 'go', static fn (): bool => true, priority: 1)
            ->build();

        $result = $machine->fire('go');

        $this->assertNotNull($result);
        $this->assertSame('low', $result->to);
        $this->assertSame('low', $machine->getState());
    }

    #[Test]
    public function guardExceptionPropagatesAndStateIsUnchanged(): void
    {
        $actionCalled = false;

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->transition(
                'idle',
                'done',
                'go',
                static function (): never {
                    throw new \RuntimeException('guard failed');
                },
                static function () use (&$actionCalled): void {
                    $actionCalled = true;
                },
            )
            ->build();

        try {
            $machine->fire('go');
            $this->fail('Expected exception');
        } catch (\RuntimeException $error) {
            $this->assertSame('guard failed', $error->getMessage());
        }

        $this->assertSame('idle', $machine->getState());
        $this->assertFalse($actionCalled);
        $this->assertNull($machine->getLastTransition());
    }

    #[Test]
    public function wildcardEventIsMatchedAndSortedWithSpecificTransitions(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('specific')
            ->state('fallback')
            ->transition('idle', 'fallback', '*', null, null, priority: 1)
            ->transition('idle', 'specific', 'go', null, null, priority: 2)
            ->build();

        $transitions = $machine->getGraph()->getTransitionsFrom('idle', 'go');
        $this->assertCount(2, $transitions);
        $this->assertSame('specific', $transitions[0]->to);
        $this->assertSame('fallback', $transitions[1]->to);

        $first = $machine->fire('go');
        $this->assertSame('specific', $first?->to);
        $this->assertSame('specific', $machine->getState());
    }

    #[Test]
    public function wildcardTransitionHandlesAnyUnmatchedEvent(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('fallback')
            ->transition('idle', 'fallback', '*')
            ->build();

        $result = $machine->fire('anything', 42);
        self::assertNotNull($result);

        $this->assertSame('fallback', $result->to);
        $this->assertSame('*', $result->event);
        $this->assertSame('idle --*--> fallback', $result->getName());
    }

    #[Test]
    public function guardReceivesPayloadAndContextAndCanChangeContext(): void
    {
        $context = new \stdClass();
        $context->limit = 5;
        $seen = [];

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->transition(
                'idle',
                'done',
                'go',
                static function (TransitionContext $ctx) use (&$seen): bool {
                    $seen[] = [$ctx->payload, $ctx->getContext()->limit];
                    $ctx->getContext()->limit = 10;
                    $ctx->setContext($ctx->getContext());
                    return $ctx->payload <= $ctx->getContext()->limit;
                },
            )
            ->build($context);

        $this->assertTrue($machine->fire('go', 7) !== null);
        $this->assertSame([[7, 5]], $seen);
        $this->assertSame(10, $context->limit);
        $this->assertSame('done', $machine->getState());
    }

    #[Test]
    public function canChecksGuardsWithoutChangingStateOrRunningActions(): void
    {
        $actions = 0;
        $guards = [];

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->finalState('done')
            ->onEnter('idle', static function () use (&$actions): void {
                $actions++;
            })
            ->transition(
                'idle',
                'done',
                'go',
                static function (TransitionContext $ctx) use (&$guards): bool {
                    $guards[] = $ctx->payload;
                    return $ctx->payload === 'ok';
                },
                static function () use (&$actions): void {
                    $actions++;
                },
            )
            ->build();

        $this->assertFalse($machine->can('go', 'no'));
        $this->assertTrue($machine->can('go', 'ok'));
        $this->assertFalse($machine->can('other'));
        $this->assertSame(['no', 'ok'], $guards);
        $this->assertSame('idle', $machine->getState());
        $this->assertFalse($machine->isStarted());
        $this->assertSame(0, $actions);
    }

    #[Test]
    public function actionsRunInExitActionEnterOrderWithMultipleHooks(): void
    {
        $log = [];

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->onEnter('a', static function () use (&$log): void {
                $log[] = 'enter1:a';
            })
            ->onEnter('a', static function () use (&$log): void {
                $log[] = 'enter2:a';
            })
            ->onExit('a', static function () use (&$log): void {
                $log[] = 'exit1:a';
            })
            ->onExit('a', static function () use (&$log): void {
                $log[] = 'exit2:a';
            })
            ->transition(
                'a',
                'b',
                'go',
                null,
                static function (TransitionContext $ctx) use (&$log): void {
                    $log[] = 'action:' . $ctx->from . '->' . $ctx->to . ':' . $ctx->event;
                },
            )
            ->onEnter('b', static function () use (&$log): void {
                $log[] = 'enter1:b';
            })
            ->onEnter('b', static function () use (&$log): void {
                $log[] = 'enter2:b';
            })
            ->onExit('b', static function () use (&$log): void {
                $log[] = 'exit:b';
            })
            ->build();

        $machine->fire('go');

        $this->assertSame([
            'enter1:a',
            'enter2:a',
            'exit1:a',
            'exit2:a',
            'action:a->b:go',
            'enter1:b',
            'enter2:b',
        ], $log);
    }

    #[Test]
    public function selfTransitionRunsExitActionAndEntry(): void
    {
        $log = [];

        $machine = StateMachine::define('a')
            ->state('a')
            ->onEnter('a', static function () use (&$log): void {
                $log[] = 'enter';
            })
            ->onExit('a', static function () use (&$log): void {
                $log[] = 'exit';
            })
            ->transition('a', 'a', 'loop', null, static function () use (&$log): void {
                $log[] = 'action';
            })
            ->build();

        $result = $machine->fire('loop');

        $this->assertNotNull($result);
        $this->assertSame('a', $machine->getState());
        $this->assertSame(['enter', 'exit', 'action', 'enter'], $log);
    }

    #[Test]
    public function payloadAndContextAreAvailableInAllActions(): void
    {
        $context = new \stdClass();
        $context->calls = [];
        $ctxPayloads = [];

        $record = static function (string $name) use ($context, &$ctxPayloads): \Closure {
            return static function (TransitionContext $ctx) use ($name, $context, &$ctxPayloads): void {
                $context->calls[] = $name . ':' . $ctx->event . ':' . $ctx->payload['id'];
                $ctx->getContext()->calls[] = $name . ':' . \count($ctx->getContext()->calls);
                $ctxPayloads[] = $ctx->payload;
            };
        };

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->onExit('a', $record('exit'))
            ->onEnter('b', $record('enter'))
            ->transition('a', 'b', 'go', null, $record('action'))
            ->build($context);

        $machine->fire('go', ['id' => 99]);

        $this->assertSame([
            'exit:go:99',
            'exit:1',
            'action:go:99',
            'action:3',
            'enter:go:99',
            'enter:5',
        ], $context->calls);
        $this->assertSame([['id' => 99], ['id' => 99], ['id' => 99]], $ctxPayloads);
    }

    #[Test]
    public function exceptionInExitActionKeepsOldStateAndSkipsActionAndEntry(): void
    {
        $log = [];

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->onExit('a', static function () use (&$log): void {
                $log[] = 'exit';
                throw new \RuntimeException('exit failed');
            })
            ->transition('a', 'b', 'go', null, static function () use (&$log): void {
                $log[] = 'action';
            })
            ->onEnter('b', static function () use (&$log): void {
                $log[] = 'entry';
            })
            ->build();

        $machine->start();

        try {
            $machine->fire('go');
            $this->fail('Expected exception');
        } catch (\RuntimeException $error) {
            $this->assertSame('exit failed', $error->getMessage());
        }

        $this->assertSame('a', $machine->getState());
        $this->assertNull($machine->getLastTransition());
        $this->assertSame(['exit'], $log);
    }

    #[Test]
    public function exceptionInActionKeepsOldStateAndSkipsEntry(): void
    {
        $log = [];

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->onExit('a', static function () use (&$log): void {
                $log[] = 'exit';
            })
            ->transition('a', 'b', 'go', null, static function () use (&$log): void {
                $log[] = 'action';
                throw new \RuntimeException('action failed');
            })
            ->onEnter('b', static function () use (&$log): void {
                $log[] = 'entry';
            })
            ->build();

        try {
            $machine->fire('go');
            $this->fail('Expected exception');
        } catch (\RuntimeException $error) {
            $this->assertSame('action failed', $error->getMessage());
        }

        $this->assertSame('a', $machine->getState());
        $this->assertNull($machine->getLastTransition());
        $this->assertSame(['exit', 'action'], $log);
    }

    #[Test]
    public function exceptionInEntryActionKeepsNewStateAndLastTransition(): void
    {
        $log = [];

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->onExit('a', static function () use (&$log): void {
                $log[] = 'exit';
            })
            ->transition('a', 'b', 'go', null, static function () use (&$log): void {
                $log[] = 'action';
            })
            ->onEnter('b', static function () use (&$log): void {
                $log[] = 'entry';
                throw new \RuntimeException('entry failed');
            })
            ->build();

        try {
            $machine->fire('go');
            $this->fail('Expected exception');
        } catch (\RuntimeException $error) {
            $this->assertSame('entry failed', $error->getMessage());
        }

        $this->assertSame('b', $machine->getState());
        $lastTransition = $machine->getLastTransition();
        $this->assertNotNull($lastTransition);
        $this->assertSame('b', $lastTransition->to);
        $this->assertSame(['exit', 'action', 'entry'], $log);
    }

    #[Test]
    public function guardResultIsCastToBoolean(): void
    {
        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->state('c')
            ->transition('a', 'b', 'go', static fn (): int => 1, priority: 2)
            ->transition('a', 'c', 'go', static fn (): int => 0, priority: 1)
            ->build();

        $result = $machine->fire('go');

        $this->assertSame('b', $result?->to);
    }
}
