<?php

declare(strict_types=1);

namespace Renesans\StateMachine;

use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\StateMachine\Exception\InvalidGraphException;

final class StateMachineBuilder
{
    private ?string $initialState = null;

    /** @var array<string, array{final: bool, entry: list<\Closure>, exit: list<\Closure>}> */
    private array $states = [];

    /** @var list<array{from: string, to: string, event: string, guard: ?\Closure, action: ?\Closure, priority: int}> */
    private array $transitions = [];

    private ?\Closure $unhandledHandler = null;

    private ?int $maxTransitions = null;

    public function __construct(?string $initial = null)
    {
        if ($initial !== null) {
            $this->initial($initial);
        }
    }

    public function initial(string $state): self
    {
        if ($state === '' || \trim($state) === '') {
            throw new InvalidGraphException('Initial state name must be a non-empty string');
        }

        if ($this->initialState !== null && $this->initialState !== $state) {
            throw new InvalidGraphException("Initial state is already set to '{$this->initialState}'");
        }

        $this->initialState = $state;

        return $this;
    }

    public function state(string $name): self
    {
        if ($name === '' || \trim($name) === '') {
            throw new InvalidGraphException('State name must be a non-empty string');
        }

        if (isset($this->states[$name])) {
            throw new InvalidGraphException("Duplicate state definition: '{$name}'");
        }

        $this->states[$name] = [
            'final' => false,
            'entry' => [],
            'exit' => [],
        ];

        return $this;
    }

    public function finalState(string $name): self
    {
        $this->requireState($name);
        $this->states[$name]['final'] = true;

        return $this;
    }

    public function onEnter(string $state, callable $action): self
    {
        $this->requireState($state);
        $this->states[$state]['entry'][] = \Closure::fromCallable($action);

        return $this;
    }

    public function onExit(string $state, callable $action): self
    {
        $this->requireState($state);
        $this->states[$state]['exit'][] = \Closure::fromCallable($action);

        return $this;
    }

    public function transition(
        string $from,
        string $to,
        string $event,
        ?callable $guard = null,
        ?callable $action = null,
        int $priority = 0,
    ): self {
        $this->requireState($from);
        $this->requireState($to);

        if ($event === '' || \trim($event) === '') {
            throw new InvalidGraphException('Transition event must be a non-empty string');
        }

        $this->transitions[] = [
            'from' => $from,
            'to' => $to,
            'event' => $event,
            'guard' => $guard === null ? null : \Closure::fromCallable($guard),
            'action' => $action === null ? null : \Closure::fromCallable($action),
            'priority' => $priority,
        ];

        return $this;
    }

    public function onUnhandled(callable $handler): self
    {
        $this->unhandledHandler = \Closure::fromCallable($handler);

        return $this;
    }

    public function maxTransitions(int $maxTransitions): self
    {
        if ($maxTransitions < 1) {
            throw new InvalidGraphException('Maximum transitions per run must be a positive integer');
        }

        $this->maxTransitions = $maxTransitions;

        return $this;
    }

    public function build(mixed $context = null, ?EventLoop $loop = null): StateMachine
    {
        if ($this->initialState === null) {
            throw new InvalidGraphException('Initial state is not defined');
        }

        if (!isset($this->states[$this->initialState])) {
            throw new InvalidGraphException("Initial state '{$this->initialState}' is not defined");
        }

        $definitions = [];

        foreach ($this->states as $name => $data) {
            $definitions[] = new StateDefinition(
                $name,
                $name === $this->initialState,
                $data['final'],
                $data['entry'],
                $data['exit'],
            );
        }

        $transitions = [];

        foreach ($this->transitions as $order => $data) {
            $transitions[] = new Transition(
                $data['from'],
                $data['to'],
                $data['event'],
                $data['guard'],
                $data['action'],
                $data['priority'],
                $order,
            );
        }

        $graph = new StateGraph($definitions, $transitions, $this->initialState);
        $resolvedLoop = $loop ?? Coroutine::getCurrent()?->getLoop() ?? Loop::get();

        return new StateMachine(
            $graph,
            $context,
            $resolvedLoop,
            $this->unhandledHandler,
            $this->maxTransitions ?? StateMachine::DEFAULT_MAX_TRANSITIONS,
        );
    }

    private function requireState(string $name): void
    {
        if ($name === '' || \trim($name) === '') {
            throw new InvalidGraphException('State name must be a non-empty string');
        }

        if (!isset($this->states[$name])) {
            throw new InvalidGraphException("Unknown state '{$name}'");
        }
    }
}
