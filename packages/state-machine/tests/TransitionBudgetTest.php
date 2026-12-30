<?php

declare(strict_types=1);

namespace Renesans\StateMachine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\StateMachine\Exception\InvalidGraphException;
use Renesans\StateMachine\Exception\StateMachineException;
use Renesans\StateMachine\Exception\TransitionLimitExceededException;
use Renesans\StateMachine\StateDefinition;
use Renesans\StateMachine\StateGraph;
use Renesans\StateMachine\StateMachine;
use Renesans\StateMachine\TransitionContext;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/StateMachineTestCase.php';

final class TransitionBudgetTest extends StateMachineTestCase
{
    #[Test]
    public function defaultBudgetIsExposed(): void
    {
        $machine = StateMachine::define('a')->state('a')->build();

        $this->assertSame(StateMachine::DEFAULT_MAX_TRANSITIONS, $machine->getMaxTransitions());
        $this->assertSame(100, $machine->getMaxTransitions());
    }

    #[Test]
    public function recursiveFireFromActionThrowsWithinFiniteSteps(): void
    {
        $actions = 0;

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->maxTransitions(5)
            ->transition('a', 'b', 'go', null, static function (TransitionContext $ctx) use (&$actions): void {
                $actions++;
                $ctx->machine->fire('back');
            })
            ->transition('b', 'a', 'back', null, static function (TransitionContext $ctx) use (&$actions): void {
                $actions++;
                $ctx->machine->fire('go');
            })
            ->build();

        try {
            $machine->fire('go');
            $this->fail('Expected transition limit exception');
        } catch (TransitionLimitExceededException $error) {
            $this->assertStringContainsString('Nested transition limit of 5 exceeded', $error->getMessage());
            $this->assertStringContainsString("event 'go'", $error->getMessage());
            $this->assertSame(6, $actions);
            $this->assertInstanceOf(StateMachineException::class, $error);
        }

        $queue = (new \ReflectionProperty(StateMachine::class, 'queue'))->getValue($machine);
        $this->assertSame([], $queue);
    }

    #[Test]
    public function budgetIsResetForEveryNewDrain(): void
    {
        $bursts = 0;

        $machine = StateMachine::define('a')
            ->state('a')
            ->maxTransitions(2)
            ->transition('a', 'a', 'burst', null, static function (TransitionContext $ctx) use (&$bursts): void {
                $bursts++;

                if ($bursts <= 2) {
                    $ctx->machine->fire('noop');
                    $ctx->machine->fire('noop');
                }
            })
            ->transition('a', 'a', 'noop')
            ->build();

        $first = $machine->fire('burst');
        $this->assertNotNull($first);
        $this->assertSame('burst', $first->event);

        $second = $machine->fire('burst');
        $this->assertNotNull($second);
        $this->assertSame(2, $bursts);
        $this->assertSame('a', $machine->getState());
    }

    #[Test]
    public function machineIsUsableAfterBudgetException(): void
    {
        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->state('c')
            ->maxTransitions(2)
            ->transition('a', 'b', 'boom', null, static function (TransitionContext $ctx): void {
                $ctx->machine->fire('boom');
            })
            ->transition('b', 'a', 'boom', null, static function (TransitionContext $ctx): void {
                $ctx->machine->fire('boom');
            })
            ->transition('b', 'c', 'done')
            ->build();

        try {
            $machine->fire('boom');
            $this->fail('Expected transition limit exception');
        } catch (TransitionLimitExceededException) {
        }

        $this->assertSame('b', $machine->getState());

        $transition = $machine->fire('done');
        $this->assertNotNull($transition);
        $this->assertSame('done', $transition->event);
        $this->assertSame('c', $machine->getState());
    }

    #[Test]
    public function defaultBudgetStopsSelfFiringAction(): void
    {
        $actions = 0;

        $machine = StateMachine::define('a')
            ->state('a')
            ->transition('a', 'a', 'spin', null, static function (TransitionContext $ctx) use (&$actions): void {
                $actions++;
                $ctx->machine->fire('spin');
            })
            ->build();

        try {
            $machine->fire('spin');
            $this->fail('Expected transition limit exception');
        } catch (TransitionLimitExceededException) {
            $this->assertSame(StateMachine::DEFAULT_MAX_TRANSITIONS + 1, $actions);
        }

        $this->assertSame('a', $machine->getState());
    }

    #[Test]
    public function nestedChainWithinBudgetCompletes(): void
    {
        $log = [];

        $machine = StateMachine::define('s0')
            ->state('s0')
            ->state('s1')
            ->state('s2')
            ->state('s3')
            ->state('s4')
            ->maxTransitions(4)
            ->transition('s0', 's1', 'step', null, static function (TransitionContext $ctx) use (&$log): void {
                $log[] = 's0';
                $ctx->machine->fire('step');
            })
            ->transition('s1', 's2', 'step', null, static function (TransitionContext $ctx) use (&$log): void {
                $log[] = 's1';
                $ctx->machine->fire('step');
            })
            ->transition('s2', 's3', 'step', null, static function (TransitionContext $ctx) use (&$log): void {
                $log[] = 's2';
                $ctx->machine->fire('step');
            })
            ->transition('s3', 's4', 'step', null, static function () use (&$log): void {
                $log[] = 's3';
            })
            ->build();

        $machine->fire('step');

        $this->assertSame('s4', $machine->getState());
        $this->assertSame(['s0', 's1', 's2', 's3'], $log);
    }

    #[Test]
    public function outerEventIsNotChargedToBudget(): void
    {
        $actions = 0;

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->state('c')
            ->maxTransitions(1)
            ->transition('a', 'b', 'go')
            ->transition('b', 'c', 'next', null, static function (TransitionContext $ctx) use (&$actions): void {
                $actions++;
                $ctx->machine->fire('next');
            })
            ->build();

        $transition = $machine->fire('go');
        $this->assertNotNull($transition);
        $this->assertSame('go', $transition->event);
        $this->assertSame('b', $machine->getState());
        $this->assertSame(0, $actions);

        $result = $machine->fire('next');
        $this->assertNotNull($result);
        $this->assertSame('c', $machine->getState());
        $this->assertSame(1, $actions);
    }

    #[Test]
    public function budgetAppliesToEventsEnqueuedDuringStart(): void
    {
        $actions = 0;

        $machine = StateMachine::define('a')
            ->state('a')
            ->maxTransitions(2)
            ->onEnter('a', static function (TransitionContext $ctx): void {
                $ctx->machine->fire('go');
            })
            ->transition('a', 'a', 'go', null, static function (TransitionContext $ctx) use (&$actions): void {
                $actions++;
                $ctx->machine->fire('go');
            })
            ->build();

        try {
            $machine->start();
            $this->fail('Expected transition limit exception');
        } catch (TransitionLimitExceededException) {
            $this->assertSame(2, $actions);
        }
    }

    #[Test]
    public function unhandledHandlerRecursionIsBounded(): void
    {
        $calls = 0;

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->maxTransitions(3)
            ->onUnhandled(static function (string $event, mixed $payload, StateMachine $machine) use (&$calls): void {
                $calls++;
                $machine->fire($event . '!');
            })
            ->build();

        try {
            $machine->fire('x');
            $this->fail('Expected transition limit exception');
        } catch (TransitionLimitExceededException) {
            $this->assertSame(4, $calls);
        }
    }

    #[Test]
    public function concurrentFiresFromOtherCoroutinesAreNotChargedToBudget(): void
    {
        $done = 0;
        $errors = [];

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('busy')
            ->maxTransitions(25)
            ->transition('idle', 'busy', 'tick', null, static function () use (&$done) {
                return async(static function () use (&$done): void {
                    delay(0.002);
                    $done++;
                });
            })
            ->transition('busy', 'idle', 'tick', null, static function () use (&$done) {
                return async(static function () use (&$done): void {
                    delay(0.002);
                    $done++;
                });
            })
            ->build();

        $futures = [];
        for ($i = 0; $i < 20; $i++) {
            $futures[] = async(static function () use ($machine, $i) {
                try {
                    return $machine->fire('tick', $i);
                } catch (StateMachineException $error) {
                    return $error;
                }
            });
        }

        $this->runLoop(5.0);

        foreach ($futures as $future) {
            $result = $future->await();

            if ($result instanceof StateMachineException) {
                $errors[] = $result;
            }
        }

        $this->assertSame([], $errors);
        $this->assertSame(20, $done);
        $this->assertSame('idle', $machine->getState());
        $this->assertLoopIdle();
    }

    #[Test]
    public function externalQueuedEventsAreBoundedByBudget(): void
    {
        $errors = 0;

        $machine = StateMachine::define('a')
            ->state('a')
            ->state('b')
            ->maxTransitions(1)
            ->transition('a', 'b', 'go', null, static function () {
                return async(static function (): void {
                    delay(0.01);
                });
            })
            ->transition('b', 'a', 'go', null, static function () {
                return async(static function (): void {
                    delay(0.01);
                });
            })
            ->build();

        $futures = [];
        for ($i = 0; $i < 8; $i++) {
            $futures[] = async(static function () use ($machine, &$errors): void {
                try {
                    $machine->fire('go');
                } catch (TransitionLimitExceededException) {
                    $errors++;
                }
            });
        }

        $this->runLoop(5.0);

        foreach ($futures as $future) {
            $future->await();
        }

        $this->assertGreaterThan(0, $errors);
        $this->assertLoopIdle();
    }

    #[Test]
    public function builderRejectsNonPositiveBudget(): void
    {
        $this->expectException(InvalidGraphException::class);
        StateMachine::define('a')->state('a')->maxTransitions(0);
    }

    #[Test]
    public function constructorRejectsNonPositiveBudget(): void
    {
        $graph = new StateGraph([new StateDefinition('a', true)], [], 'a');

        $this->expectException(InvalidGraphException::class);
        new StateMachine($graph, null, $this->loop, null, 0);
    }
}
