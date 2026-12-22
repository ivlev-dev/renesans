<?php

declare(strict_types=1);

namespace Renesans\StateMachine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\StateMachine\StateMachine;

require_once __DIR__ . '/StateMachineTestCase.php';

final class ExportTest extends StateMachineTestCase
{
    #[Test]
    public function toArrayExportsNodesAndEdges(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->finalState('done')
            ->transition('idle', 'done', 'go', static fn (): bool => true, static function (): void {
            }, priority: 3)
            ->transition('idle', 'idle', 'ping')
            ->build();

        $expected = [
            'nodes' => [
                ['id' => 'idle', 'initial' => true, 'final' => false],
                ['id' => 'done', 'initial' => false, 'final' => true],
            ],
            'edges' => [
                ['from' => 'idle', 'to' => 'done', 'event' => 'go', 'priority' => 3, 'guard' => true, 'action' => true],
                ['from' => 'idle', 'to' => 'idle', 'event' => 'ping', 'priority' => 0, 'guard' => false, 'action' => false],
            ],
        ];

        $this->assertSame($expected, $machine->toArray());
        $this->assertSame($expected, $machine->getGraph()->toArray());
    }

    #[Test]
    public function toMermaidContainsStatesEdgesAndInitialFinalMarkers(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('done')
            ->finalState('done')
            ->transition('idle', 'done', 'go', static fn (): bool => true)
            ->build();

        $mermaid = $machine->toMermaid();

        $this->assertStringStartsWith('flowchart LR', $mermaid);
        $this->assertStringContainsString('idle["idle"]', $mermaid);
        $this->assertStringContainsString('done["done"]', $mermaid);
        $this->assertStringContainsString('([*]) --> idle', $mermaid);
        $this->assertStringContainsString('done --> ([*])', $mermaid);
        $this->assertStringContainsString('idle -->|"go #91;guard#93;"| done', $mermaid);
        $this->assertSame($mermaid, $machine->getGraph()->toMermaid());
    }

    #[Test]
    public function toMermaidEscapesSpecialCharactersInLabels(): void
    {
        $machine = StateMachine::define('idle"state')
            ->state('idle"state')
            ->state('done(1)')
            ->finalState('done(1)')
            ->transition('idle"state', 'done(1)', 'say "hi" | (now)')
            ->build();

        $mermaid = $machine->toMermaid();

        $this->assertStringContainsString('idle#quot;state', $mermaid);
        $this->assertStringContainsString('done#40;1#41;', $mermaid);
        $this->assertStringContainsString('say #quot;hi#quot; #124; #40;now#41;', $mermaid);
        $this->assertStringNotContainsString('"idle"state"', $mermaid);
        $this->assertStringContainsString('s0["idle#quot;state"]', $mermaid);
        $this->assertStringContainsString('s1["done#40;1#41;"]', $mermaid);
    }

    #[Test]
    public function toDotContainsStatesEdgesAndEscaping(): void
    {
        $machine = StateMachine::define('idle')
            ->state('idle')
            ->state('weird"state')
            ->finalState('weird"state')
            ->transition('idle', 'weird"state', 'go "now"', static fn (): bool => true)
            ->build();

        $dot = $machine->toDot();

        $this->assertStringStartsWith('digraph StateMachine {', $dot);
        $this->assertStringContainsString('__start [shape=point];', $dot);
        $this->assertStringContainsString('__start -> "idle";', $dot);
        $this->assertStringContainsString('"idle" [shape=ellipse];', $dot);
        $this->assertStringContainsString('"weird\\"state" [shape=doublecircle];', $dot);
        $this->assertStringContainsString('"idle" -> "weird\\"state" [label="go \\"now\\" [guard]"];', $dot);
        $this->assertStringEndsWith('}', $dot);
        $this->assertSame($dot, $machine->getGraph()->toDot());
    }
}
