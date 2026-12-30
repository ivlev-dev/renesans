<?php

declare(strict_types=1);

namespace Renesans\StateMachine;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\StateMachine\Exception\AsyncActionOutsideCoroutineException;
use Renesans\StateMachine\Exception\InvalidGraphException;
use Renesans\StateMachine\Exception\TransitionLimitExceededException;

use function Renesans\Coroutine\await;

final class StateMachine
{
    public const DEFAULT_MAX_TRANSITIONS = 100;

    private readonly StateGraph $graph;

    private readonly EventLoop $loop;

    private readonly ?\Closure $unhandledHandler;

    private mixed $context;

    private string $state;

    private bool $started = false;

    private ?Transition $lastTransition = null;

    private bool $processing = false;

    private ?int $processingCoroutineId = null;

    /** @var array<string, list<\Closure>> */
    private array $entryActions = [];

    /** @var array<string, list<\Closure>> */
    private array $exitActions = [];

    /** @var array<int, array{event: string, payload: mixed, deferred: ?Deferred<Transition|null>, nested: bool}> */
    private array $queue = [];

    private int $nextQueueId = 0;

    private readonly int $maxTransitions;

    public function __construct(
        StateGraph $graph,
        mixed $context = null,
        ?EventLoop $loop = null,
        ?callable $unhandledHandler = null,
        int $maxTransitions = self::DEFAULT_MAX_TRANSITIONS,
    ) {
        if ($maxTransitions < 1) {
            throw new InvalidGraphException('Maximum transitions per run must be a positive integer');
        }

        $this->graph = $graph;
        $this->context = $context;
        $this->loop = $loop ?? Coroutine::getCurrent()?->getLoop() ?? Loop::get();
        $this->unhandledHandler = $unhandledHandler === null ? null : \Closure::fromCallable($unhandledHandler);
        $this->maxTransitions = $maxTransitions;
        $this->state = $graph->getInitialState();

        foreach ($graph->getStates() as $name => $definition) {
            $this->entryActions[$name] = $definition->entryActions;
            $this->exitActions[$name] = $definition->exitActions;
        }
    }

    public static function define(?string $initial = null): StateMachineBuilder
    {
        return new StateMachineBuilder($initial);
    }

    public function getGraph(): StateGraph
    {
        return $this->graph;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function isStarted(): bool
    {
        return $this->started;
    }

    public function isFinal(): bool
    {
        return $this->graph->isFinal($this->state);
    }

    public function getContext(): mixed
    {
        return $this->context;
    }

    public function setContext(mixed $context): void
    {
        $this->context = $context;
    }

    public function getLoop(): EventLoop
    {
        return $this->loop;
    }

    public function getMaxTransitions(): int
    {
        return $this->maxTransitions;
    }

    public function getLastTransition(): ?Transition
    {
        return $this->lastTransition;
    }

    public function start(): void
    {
        if ($this->started || $this->processing) {
            return;
        }

        $this->enterProcessing();

        try {
            $this->runInitialEntry();
            $this->started = true;
            $this->drainQueue();
        } catch (\Throwable $error) {
            $this->failQueue($error);
            throw $error;
        } finally {
            $this->leaveProcessing();
        }
    }

    public function can(string $event, mixed $payload = null): bool
    {
        $from = $this->state;

        foreach ($this->graph->getTransitionsFrom($from, $event) as $transition) {
            $context = new TransitionContext(
                $event,
                $payload,
                $from,
                $transition->to,
                $transition,
                $this->graph,
                $this,
            );

            if ($this->evaluateGuard($transition, $context)) {
                return true;
            }
        }

        return false;
    }

    public function fire(string $event, mixed $payload = null): ?Transition
    {
        if ($this->processing) {
            $currentId = Coroutine::getCurrentId();

            if ($currentId === null || $currentId === $this->processingCoroutineId) {
                $this->enqueue($event, $payload, null, true);
                return null;
            }

            $deferred = new Deferred($this->loop);
            $this->enqueue($event, $payload, $deferred, false);

            return await($deferred->getFuture());
        }

        $this->enterProcessing();

        try {
            if (!$this->started) {
                $this->runInitialEntry();
                $this->started = true;
            }

            $result = $this->performEvent($event, $payload);
            $this->drainQueue();

            return $result;
        } catch (\Throwable $error) {
            $this->failQueue($error);
            throw $error;
        } finally {
            $this->leaveProcessing();
        }
    }

    /**
     * @return array{
     *     nodes: list<array{id: string, initial: bool, final: bool}>,
     *     edges: list<array{from: string, to: string, event: string, priority: int, guard: bool, action: bool}>
     * }
     */
    public function toArray(): array
    {
        return $this->graph->toArray();
    }

    public function toMermaid(): string
    {
        return $this->graph->toMermaid();
    }

    public function toDot(): string
    {
        return $this->graph->toDot();
    }

    private function enterProcessing(): void
    {
        $this->processing = true;
        $this->processingCoroutineId = Coroutine::getCurrentId();
    }

    private function leaveProcessing(): void
    {
        $this->processing = false;
        $this->processingCoroutineId = null;
    }

    /**
     * @param ?Deferred<Transition|null> $deferred
     */
    private function enqueue(string $event, mixed $payload, ?Deferred $deferred, bool $nested): void
    {
        $this->queue[$this->nextQueueId++] = [
            'event' => $event,
            'payload' => $payload,
            'deferred' => $deferred,
            'nested' => $nested,
        ];
    }

    private function drainQueue(): void
    {
        $drainedTransitions = 0;

        while ($this->queue !== []) {
            $key = \array_key_first($this->queue);
            $item = $this->queue[$key];
            unset($this->queue[$key]);

            if (++$drainedTransitions > $this->maxTransitions) {
                $limitError = new TransitionLimitExceededException(\sprintf(
                    'Nested transition limit of %d exceeded while draining event \'%s\' in state \'%s\'. '
                    . 'A guard, action or onUnhandled handler fires the same machine recursively',
                    $this->maxTransitions,
                    $item['event'],
                    $this->state,
                ));

                if ($item['deferred'] !== null && !$item['deferred']->isSettled()) {
                    $item['deferred']->reject($limitError);
                }

                throw $limitError;
            }

            try {
                $result = $this->performEvent($item['event'], $item['payload']);
            } catch (\Throwable $error) {
                if ($item['deferred'] !== null && !$item['deferred']->isSettled()) {
                    $item['deferred']->reject($error);
                }

                throw $error;
            }

            if ($item['deferred'] !== null && !$item['deferred']->isSettled()) {
                $item['deferred']->resolve($result);
            }
        }
    }

    private function failQueue(\Throwable $error): void
    {
        while ($this->queue !== []) {
            $key = \array_key_first($this->queue);
            $item = $this->queue[$key];
            unset($this->queue[$key]);

            if ($item['deferred'] !== null && !$item['deferred']->isSettled()) {
                $item['deferred']->reject($error);
            }
        }
    }

    private function runInitialEntry(): void
    {
        $initial = $this->graph->getInitialState();
        $transition = new Transition('', $initial, '');
        $context = new TransitionContext(
            '',
            null,
            '',
            $initial,
            $transition,
            $this->graph,
            $this,
        );

        $this->executeActions($this->entryActions[$initial] ?? [], $context);
    }

    private function performEvent(string $event, mixed $payload): ?Transition
    {
        $from = $this->state;
        $selected = null;
        $selectedContext = null;

        foreach ($this->graph->getTransitionsFrom($from, $event) as $transition) {
            $context = new TransitionContext(
                $event,
                $payload,
                $from,
                $transition->to,
                $transition,
                $this->graph,
                $this,
            );

            if ($this->evaluateGuard($transition, $context)) {
                $selected = $transition;
                $selectedContext = $context;
                break;
            }
        }

        if ($selected === null) {
            $this->invokeUnhandled($event, $payload);

            return null;
        }

        $this->executeActions($this->exitActions[$from] ?? [], $selectedContext);

        if ($selected->action !== null) {
            $this->executeAction($selected->action, $selectedContext);
        }

        $this->state = $selected->to;
        $this->lastTransition = $selected;

        $this->executeActions($this->entryActions[$selected->to] ?? [], $selectedContext);

        return $selected;
    }

    private function evaluateGuard(Transition $transition, TransitionContext $context): bool
    {
        if ($transition->guard === null) {
            return true;
        }

        $value = ($transition->guard)($context);

        if ($value instanceof Future) {
            $value = $this->awaitAsync($value);
        }

        return (bool) $value;
    }

    /**
     * @param list<\Closure> $actions
     */
    private function executeActions(array $actions, TransitionContext $context): void
    {
        foreach ($actions as $action) {
            $this->executeAction($action, $context);
        }
    }

    private function executeAction(\Closure $action, TransitionContext $context): void
    {
        $value = $action($context);

        if ($value instanceof Future) {
            $this->awaitAsync($value);
        }
    }

    /**
     * @param Future<mixed> $future
     */
    private function awaitAsync(Future $future): mixed
    {
        if (Coroutine::getCurrent() === null) {
            throw new AsyncActionOutsideCoroutineException(
                'Asynchronous guard or action returned a Future outside of a coroutine',
            );
        }

        return await($future);
    }

    private function invokeUnhandled(string $event, mixed $payload): void
    {
        if ($this->unhandledHandler === null) {
            return;
        }

        $value = ($this->unhandledHandler)($event, $payload, $this);

        if ($value instanceof Future) {
            $this->awaitAsync($value);
        }
    }
}
