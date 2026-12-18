<?php

declare(strict_types=1);

namespace Renesans\StateMachine;

use Renesans\StateMachine\Exception\InvalidGraphException;

final class StateGraph
{
    public const WILDCARD_EVENT = '*';

    /** @var array<string, StateDefinition> */
    private readonly array $states;

    /** @var list<Transition> */
    private readonly array $transitions;

    private readonly string $initialState;

    /** @var array<string, array<string, list<Transition>>> */
    private array $stateIndex = [];

    /** @var array<string, array<string, list<Transition>>> */
    private array $transitionIndex = [];

    /**
     * @param list<StateDefinition> $states
     * @param list<Transition> $transitions
     */
    public function __construct(array $states, array $transitions, string $initialState)
    {
        if ($initialState === '' || \trim($initialState) === '') {
            throw new InvalidGraphException('Initial state must be a non-empty state name');
        }

        if ($states === []) {
            throw new InvalidGraphException('State graph must contain at least one state');
        }

        $indexed = [];

        foreach ($states as $state) {
            if ($state->name === '' || \trim($state->name) === '') {
                throw new InvalidGraphException('State name must be a non-empty string');
            }

            if (isset($indexed[$state->name])) {
                throw new InvalidGraphException("Duplicate state definition: '{$state->name}'");
            }

            $indexed[$state->name] = $state;
        }

        if (!isset($indexed[$initialState])) {
            throw new InvalidGraphException("Initial state '{$initialState}' is not defined");
        }

        foreach ($transitions as $transition) {
            if ($transition->event === '' || \trim($transition->event) === '') {
                throw new InvalidGraphException("Transition event must be a non-empty string: {$transition->getName()}");
            }

            if (!isset($indexed[$transition->from])) {
                throw new InvalidGraphException("Transition source state '{$transition->from}' is not defined");
            }

            if (!isset($indexed[$transition->to])) {
                throw new InvalidGraphException("Transition target state '{$transition->to}' is not defined");
            }
        }

        $this->states = $indexed;
        $this->transitions = $transitions;
        $this->initialState = $initialState;
    }

    /**
     * @return array<string, StateDefinition>
     */
    public function getStates(): array
    {
        return $this->states;
    }

    /**
     * @return list<StateDefinition>
     */
    public function getStateList(): array
    {
        return \array_values($this->states);
    }

    /**
     * @return list<Transition>
     */
    public function getTransitions(): array
    {
        return $this->transitions;
    }

    public function getInitialState(): string
    {
        return $this->initialState;
    }

    public function hasState(string $name): bool
    {
        return isset($this->states[$name]);
    }

    public function getState(string $name): StateDefinition
    {
        if (!isset($this->states[$name])) {
            throw new InvalidGraphException("Unknown state '{$name}'");
        }

        return $this->states[$name];
    }

    /**
     * @return list<Transition>
     */
    public function getTransitionsFrom(string $state, string $event): array
    {
        $stateCache = $this->transitionIndex[$state] ?? [];
        $cached = $stateCache[$event] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        if (!isset($this->states[$state])) {
            $stateCache[$event] = [];
            $this->transitionIndex[$state] = $stateCache;

            return [];
        }

        if (!isset($this->stateIndex[$state])) {
            $byEvent = [];

            foreach ($this->transitions as $transition) {
                if ($transition->from !== $state) {
                    continue;
                }

                $byEvent[$transition->event][] = $transition;
            }

            $sorter = static function (Transition $left, Transition $right): int {
                $priority = $right->priority <=> $left->priority;

                if ($priority !== 0) {
                    return $priority;
                }

                return $left->order <=> $right->order;
            };

            foreach ($byEvent as &$group) {
                if (count($group) > 1) {
                    \usort($group, $sorter);
                }
            }
            unset($group);

            $this->stateIndex[$state] = $byEvent;
        }

        $byEvent = $this->stateIndex[$state];
        $specific = $byEvent[$event] ?? [];
        $wildcard = $byEvent[self::WILDCARD_EVENT] ?? [];

        if ($specific === []) {
            $result = $wildcard;
        } elseif ($wildcard === []) {
            $result = $specific;
        } else {
            $result = array_merge($specific, $wildcard);
            \usort($result, static function (Transition $left, Transition $right): int {
                $priority = $right->priority <=> $left->priority;

                if ($priority !== 0) {
                    return $priority;
                }

                return $left->order <=> $right->order;
            });
        }

        $stateCache[$event] = $result;
        $this->transitionIndex[$state] = $stateCache;

        return $result;
    }

    public function isFinal(string $state): bool
    {
        return isset($this->states[$state]) && $this->states[$state]->final;
    }

    /**
     * @return list<string>
     */
    public function getStateNames(): array
    {
        return \array_keys($this->states);
    }

    /**
     * @return array{
     *     nodes: list<array{id: string, initial: bool, final: bool}>,
     *     edges: list<array{from: string, to: string, event: string, priority: int, guard: bool, action: bool}>
     * }
     */
    public function toArray(): array
    {
        $nodes = [];

        foreach ($this->states as $state) {
            $nodes[] = [
                'id' => $state->name,
                'initial' => $state->name === $this->initialState,
                'final' => $state->final,
            ];
        }

        $edges = [];

        foreach ($this->transitions as $transition) {
            $edges[] = [
                'from' => $transition->from,
                'to' => $transition->to,
                'event' => $transition->event,
                'priority' => $transition->priority,
                'guard' => $transition->guard !== null,
                'action' => $transition->action !== null,
            ];
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    public function toMermaid(): string
    {
        $lines = ['flowchart LR'];
        $ids = [];
        $index = 0;

        foreach ($this->states as $state) {
            $id = \preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $state->name) === 1
                ? $state->name
                : 's' . $index;
            $index++;
            $ids[$state->name] = $id;
            $lines[] = '    ' . $id . '["' . self::escapeMermaid($state->name) . '"]';
        }

        $lines[] = '    ([*]) --> ' . $ids[$this->initialState];

        foreach ($this->states as $state) {
            if ($state->final) {
                $lines[] = '    ' . $ids[$state->name] . ' --> ([*])';
            }
        }

        foreach ($this->transitions as $transition) {
            $label = $transition->event;

            if ($transition->guard !== null) {
                $label .= ' [guard]';
            }

            $lines[] = '    ' . $ids[$transition->from] . ' -->|"' . self::escapeMermaid($label) . '"| ' . $ids[$transition->to];
        }

        return \implode("\n", $lines);
    }

    public function toDot(): string
    {
        $lines = ['digraph StateMachine {', '    rankdir=LR;', '    __start [shape=point];', '    __start -> ' . self::quoteDot($this->initialState) . ';'];

        foreach ($this->states as $state) {
            $shape = $state->final ? 'doublecircle' : 'ellipse';
            $lines[] = '    ' . self::quoteDot($state->name) . ' [shape=' . $shape . '];';
        }

        foreach ($this->transitions as $transition) {
            $label = $transition->event;

            if ($transition->guard !== null) {
                $label .= ' [guard]';
            }

            $lines[] = '    ' . self::quoteDot($transition->from) . ' -> ' . self::quoteDot($transition->to) . ' [label=' . self::quoteDot($label) . '];';
        }

        $lines[] = '}';

        return \implode("\n", $lines);
    }

    private static function escapeMermaid(string $value): string
    {
        $value = \str_replace(["\r\n", "\r", "\n"], ' ', $value);

        return \strtr($value, [
            '#' => '#35;',
            '"' => '#quot;',
            '(' => '#40;',
            ')' => '#41;',
            '[' => '#91;',
            ']' => '#93;',
            '{' => '#123;',
            '}' => '#125;',
            '<' => '#60;',
            '>' => '#62;',
            '|' => '#124;',
        ]);
    }

    private static function quoteDot(string $value): string
    {
        $escaped = \str_replace(
            ["\\", '"', "\r\n", "\r", "\n"],
            ["\\\\", '\\"', '\\n', '\\n', '\\n'],
            $value,
        );

        return '"' . $escaped . '"';
    }
}
