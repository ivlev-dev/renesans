<?php

declare(strict_types=1);

namespace Renesans\StateMachine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\StateMachine\Exception\InvalidGraphException;
use Renesans\StateMachine\StateGraph;
use Renesans\StateMachine\StateMachine;
use Renesans\StateMachine\StateMachineBuilder;
use Renesans\StateMachine\Transition;

require_once __DIR__ . '/StateMachineTestCase.php';

final class BuilderValidationTest extends StateMachineTestCase
{
    #[Test]
    public function buildWithoutInitialThrows(): void
    {
        $this->expectException(InvalidGraphException::class);
        $this->expectExceptionMessage('Initial state');

        StateMachine::define()->state('idle')->build();
    }

    #[Test]
    public function buildWithUnknownInitialThrows(): void
    {
        $this->expectException(InvalidGraphException::class);

        StateMachine::define('missing')->state('idle')->build();
    }

    #[Test]
    public function emptyInitialNameThrows(): void
    {
        $this->expectException(InvalidGraphException::class);

        StateMachine::define('')->build();
    }

    #[Test]
    public function emptyStateNameThrows(): void
    {
        $this->expectException(InvalidGraphException::class);

        StateMachine::define('idle')->state('   ');
    }

    #[Test]
    public function duplicateStateThrows(): void
    {
        $this->expectException(InvalidGraphException::class);
        $this->expectExceptionMessage('Duplicate');

        StateMachine::define('idle')->state('idle')->state('idle');
    }

    #[Test]
    public function duplicateInitialWithDifferentValueThrows(): void
    {
        $this->expectException(InvalidGraphException::class);
        $this->expectExceptionMessage('already set');

        StateMachine::define('idle')->state('idle')->state('done')->initial('done');
    }

    #[Test]
    public function duplicateInitialWithSameValueIsAllowed(): void
    {
        $builder = StateMachine::define('idle')->state('idle')->initial('idle');

        $this->assertInstanceOf(StateMachineBuilder::class, $builder);
        $this->assertSame('idle', $builder->build()->getState());
    }

    #[Test]
    public function unknownStateInFinalStateThrows(): void
    {
        $this->expectException(InvalidGraphException::class);

        StateMachine::define('idle')->state('idle')->finalState('missing');
    }

    #[Test]
    public function unknownStateInOnEnterThrows(): void
    {
        $this->expectException(InvalidGraphException::class);

        StateMachine::define('idle')->state('idle')->onEnter('missing', static function (): void {
        });
    }

    #[Test]
    public function unknownStateInOnExitThrows(): void
    {
        $this->expectException(InvalidGraphException::class);

        StateMachine::define('idle')->state('idle')->onExit('missing', static function (): void {
        });
    }

    #[Test]
    public function unknownStateInTransitionFromThrows(): void
    {
        $this->expectException(InvalidGraphException::class);

        StateMachine::define('idle')->state('idle')->transition('missing', 'idle', 'go');
    }

    #[Test]
    public function unknownStateInTransitionToThrows(): void
    {
        $this->expectException(InvalidGraphException::class);

        StateMachine::define('idle')->state('idle')->transition('idle', 'missing', 'go');
    }

    #[Test]
    public function emptyEventNameThrows(): void
    {
        $this->expectException(InvalidGraphException::class);

        StateMachine::define('idle')->state('idle')->transition('idle', 'idle', '');
    }

    #[Test]
    public function invalidStateGraphDirectConstructionIsValidated(): void
    {
        $this->expectException(InvalidGraphException::class);

        new StateGraph([], [], 'idle');
    }

    #[Test]
    public function stateGraphRejectsUnknownTransitionTarget(): void
    {
        $idle = new \Renesans\StateMachine\StateDefinition('idle');

        $this->expectException(InvalidGraphException::class);

        new StateGraph([$idle], [new Transition('idle', 'ghost', 'go')], 'idle');
    }

    #[Test]
    public function validGraphStoresMultipleActionsInOrder(): void
    {
        $first = static function (): void {
        };
        $second = static function (): void {
        };
        $exit = static function (): void {
        };

        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->finalState('done')
            ->onEnter('idle', $first)
            ->onEnter('idle', $second)
            ->onExit('idle', $exit)
            ->transition('idle', 'done', 'finish')
            ->build();

        $graph = $machine->getGraph();
        $idle = $graph->getState('idle');

        $this->assertSame('idle', $graph->getInitialState());
        $this->assertSame([$first, $second], $idle->entryActions);
        $this->assertSame([$exit], $idle->exitActions);
        $this->assertTrue($idle->initial);
        $this->assertFalse($idle->final);
        $this->assertTrue($graph->getState('done')->final);
        $this->assertTrue($graph->isFinal('done'));
        $this->assertFalse($graph->isFinal('idle'));
        $this->assertSame(['idle', 'done'], $graph->getStateNames());
        $this->assertTrue($graph->hasState('idle'));
        $this->assertFalse($graph->hasState('missing'));
        $this->assertCount(1, $graph->getTransitions());
        $this->assertSame('idle --finish--> done', $graph->getTransitions()[0]->getName());
    }

    #[Test]
    public function getStateForUnknownStateThrows(): void
    {
        $graph = StateMachine::define('idle')->state('idle')->build()->getGraph();

        $this->expectException(InvalidGraphException::class);
        $graph->getState('ghost');
    }

    #[Test]
    public function contextAndLoopArePassedToMachine(): void
    {
        $context = new \stdClass();
        $context->value = 5;
        $builder = StateMachine::define('idle')->state('idle');
        $machine = $builder->build($context, $this->loop);

        $this->assertSame($context, $machine->getContext());
        $this->assertSame($this->loop, $machine->getLoop());

        $other = ['a' => 1];
        $machine->setContext($other);
        $this->assertSame($other, $machine->getContext());
    }
}
