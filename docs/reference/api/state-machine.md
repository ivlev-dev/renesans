# Пакет `renesans/state-machine`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\StateMachine`, `Renesans\StateMachine\Exception`. Публичных типов: 10.

## `Renesans\StateMachine\Exception\AsyncActionOutsideCoroutineException`

**final class** · namespace `Renesans\StateMachine\Exception`

- Наследует: `Renesans\StateMachine\Exception\StateMachineException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\StateMachine\Exception\InvalidGraphException`

**final class** · namespace `Renesans\StateMachine\Exception`

- Наследует: `Renesans\StateMachine\Exception\StateMachineException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\StateMachine\Exception\StateMachineException`

**class** · namespace `Renesans\StateMachine\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\StateMachine\Exception\TransitionLimitExceededException`

**final class** · namespace `Renesans\StateMachine\Exception`

- Наследует: `Renesans\StateMachine\Exception\StateMachineException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\StateMachine\StateDefinition`

**final class** · namespace `Renesans\StateMachine`

**Properties**

- `public readonly array $entryActions`
- `public readonly array $exitActions`
- `public readonly bool $final`
- `public readonly bool $initial`
- `public readonly string $name`

**Methods**

- `public function __construct(string $name, bool $initial = false, bool $final = false, array $entryActions = [], array $exitActions = [])`

## `Renesans\StateMachine\StateGraph`

**final class** · namespace `Renesans\StateMachine`

**Cases / Constants**

- `public const WILDCARD_EVENT = '*'`

**Methods**

- `public function __construct(array $states, array $transitions, string $initialState)`
- `public function getInitialState(): string`
- `public function getState(string $name): Renesans\StateMachine\StateDefinition`
- `public function getStateList(): array`
- `public function getStateNames(): array`
- `public function getStates(): array`
- `public function getTransitions(): array`
- `public function getTransitionsFrom(string $state, string $event): array`
- `public function hasState(string $name): bool`
- `public function isFinal(string $state): bool`
- `public function toArray(): array`
- `public function toDot(): string`
- `public function toMermaid(): string`

## `Renesans\StateMachine\StateMachine`

**final class** · namespace `Renesans\StateMachine`

**Cases / Constants**

- `public const DEFAULT_MAX_TRANSITIONS = 100`

**Methods**

- `public function __construct(Renesans\StateMachine\StateGraph $graph, mixed $context = null, ?Renesans\EventLoop\EventLoop $loop = null, ?callable $unhandledHandler = null, int $maxTransitions = self::DEFAULT_MAX_TRANSITIONS)`
- `public function can(string $event, mixed $payload = null): bool`
- `public static function define(?string $initial = null): Renesans\StateMachine\StateMachineBuilder`
- `public function fire(string $event, mixed $payload = null): ?Renesans\StateMachine\Transition`
- `public function getContext(): mixed`
- `public function getGraph(): Renesans\StateMachine\StateGraph`
- `public function getLastTransition(): ?Renesans\StateMachine\Transition`
- `public function getLoop(): Renesans\EventLoop\EventLoop`
- `public function getMaxTransitions(): int`
- `public function getState(): string`
- `public function isFinal(): bool`
- `public function isStarted(): bool`
- `public function setContext(mixed $context): void`
- `public function start(): void`
- `public function toArray(): array`
- `public function toDot(): string`
- `public function toMermaid(): string`

## `Renesans\StateMachine\StateMachineBuilder`

**final class** · namespace `Renesans\StateMachine`

**Methods**

- `public function __construct(?string $initial = null)`
- `public function build(mixed $context = null, ?Renesans\EventLoop\EventLoop $loop = null): Renesans\StateMachine\StateMachine`
- `public function finalState(string $name): Renesans\StateMachine\StateMachineBuilder`
- `public function initial(string $state): Renesans\StateMachine\StateMachineBuilder`
- `public function maxTransitions(int $maxTransitions): Renesans\StateMachine\StateMachineBuilder`
- `public function onEnter(string $state, callable $action): Renesans\StateMachine\StateMachineBuilder`
- `public function onExit(string $state, callable $action): Renesans\StateMachine\StateMachineBuilder`
- `public function onUnhandled(callable $handler): Renesans\StateMachine\StateMachineBuilder`
- `public function state(string $name): Renesans\StateMachine\StateMachineBuilder`
- `public function transition(string $from, string $to, string $event, ?callable $guard = null, ?callable $action = null, int $priority = 0): Renesans\StateMachine\StateMachineBuilder`

## `Renesans\StateMachine\Transition`

**final class** · namespace `Renesans\StateMachine`

**Properties**

- `public readonly ?Closure $action`
- `public readonly ?Closure $guard`
- `public readonly int $order`
- `public readonly int $priority`
- `public readonly string $event`
- `public readonly string $from`
- `public readonly string $to`

**Methods**

- `public function __construct(string $from, string $to, string $event, ?Closure $guard = null, ?Closure $action = null, int $priority = 0, int $order = 0)`
- `public function getName(): string`
- `public function hasAction(): bool`
- `public function hasGuard(): bool`

## `Renesans\StateMachine\TransitionContext`

**final class** · namespace `Renesans\StateMachine`

**Properties**

- `public readonly Renesans\StateMachine\StateGraph $graph`
- `public readonly Renesans\StateMachine\StateMachine $machine`
- `public readonly Renesans\StateMachine\Transition $transition`
- `public readonly mixed $payload`
- `public readonly string $event`
- `public readonly string $from`
- `public readonly string $to`

**Methods**

- `public function __construct(string $event, mixed $payload, string $from, string $to, Renesans\StateMachine\Transition $transition, Renesans\StateMachine\StateGraph $graph, Renesans\StateMachine\StateMachine $machine)`
- `public function getContext(): mixed`
- `public function setContext(mixed $context): void`

