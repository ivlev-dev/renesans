# Машина состояний

Пакет: [`renesans/state-machine`](https://github.com/ivlev-dev/renesans/blob/main/packages/state-machine/README.md). Пространство имён
`Renesans\StateMachine`. Графовая событийная машина с корутиновыми guard/action/onEnter/onExit,
приоритетами переходов, очередью событий и экспортом в Mermaid/DOT.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\StateMachine\StateMachine;
use Renesans\StateMachine\TransitionContext;

$machine = StateMachine::define('idle')
    ->state('idle')
    ->state('loading')
    ->state('ready')
    ->finalState('ready')
    ->onEnter('loading', static function (TransitionContext $ctx): void {
        // $ctx->getContext() — пользовательский контекст
    })
    ->transition('idle', 'loading', 'load')
    ->transition(
        'loading',
        'ready',
        'loaded',
        guard: static fn (TransitionContext $ctx): bool => $ctx->payload['ok'] ?? false,
        action: static function (TransitionContext $ctx): void {},
        priority: 10,
    )
    ->onUnhandled(static function (string $event, mixed $payload, StateMachine $machine): void {})
    ->build($context = ['user' => 1]);

$machine->start();                             // onEnter начального состояния
$transition = $machine->fire('load', ['id' => 1]); // ?Transition
$machine->getState();                          // 'idle'
$machine->isFinal();
$machine->can('load');                         // проверка guard без перехода
```

`fire()` при первом вызове сам запускает машину, если `start()` не вызывался и начальное
состояние имеет onEnter.

## API

`StateMachine::define(?string $initial = null): StateMachineBuilder`:

- `initial()`, `state()`, `finalState()`, `onEnter()`, `onExit()`;
- `transition($from, $to, $event, $guard = null, $action = null, $priority = 0)`;
- `onUnhandled(callable)` — вызывается, если ни один переход не подошёл;
- `maxTransitions(int $max)` — лимит вложенных переходов за один прогон (по умолчанию
  `StateMachine::DEFAULT_MAX_TRANSITIONS = 100`);
- `build(mixed $context = null, ?EventLoop $loop = null): StateMachine`.

`StateMachine`: `start()`, `fire(string $event, mixed $payload = null): ?Transition`,
`can(string $event, mixed $payload = null): bool`, `getState()`, `isStarted()`, `isFinal()`,
`getLastTransition()`, `getGraph()`, `getContext()`, `setContext()`, `getLoop()`, `toArray()`,
`toMermaid()`, `toDot()`.

`TransitionContext` доступен во всех колбэках: `event`, `payload`, `from`, `to`, `transition`,
`graph`, `machine`, `getContext()`, `setContext()`. `Transition` содержит `from`, `to`, `event`,
`guard`, `action`, `priority`, `order`, `getName()`, `hasGuard()`, `hasAction()`. `StateGraph`
валидирует граф (`getStates()`, `getTransitions()`, `getInitialState()`, `hasState()`, `isFinal()`,
`toMermaid()`, `toDot()`); поддерживается wildcard-событие `StateGraph::WILDCARD_EVENT` (`'*'`).

## Порядок и асинхронность

1. Переходы сортируются по `priority` по убыванию, затем по порядку добавления.
2. Выбирается первый переход, чей `guard` вернул `true`; если ни один не подошёл — вызывается
   `onUnhandled($event, $payload, $machine)` и возвращается `null`.
3. Порядок выполнения: `onExit` исходного состояния → `action` перехода → смена состояния →
   `onEnter` целевого состояния. Исключение в guard/действии/хуке пробрасывается; до `action`
   состояние ещё старое.

`guard`, `action`, `onEnter`/`onExit` и `onUnhandled` могут вернуть `Renesans\Coroutine\Future` —
значение ожидается через `await()` (вне корутины это даёт `AsyncActionOutsideCoroutineException`).
`fire()` из той же корутины во время обработки перехода ставит событие в очередь (возвращает
`null`) и обрабатывает после текущего; из другой корутины `fire()` ждёт результата. При исключении
очередь ожидающих событий отклоняется этим исключением.

Вложенные (рекурсивные/очередные) переходы внутри одного прогона ограничены
`maxTransitions` (по умолчанию 100): превышение бросает `TransitionLimitExceededException` и
прерывает drain-цикл, поэтому рекурсивный `fire()` из action больше не может зациклить машину
бесконечно. Лимит задаётся в `StateMachineBuilder::maxTransitions()`.

## Экспорт

```php
echo $machine->toMermaid();
echo $machine->toDot();
$data = $machine->toArray(); // nodes/edges
```

Mermaid/DOT экранируют специальные символы и помечают guard-переходы `[guard]`.

## Ограничения

- Граф статичен после `build()`; нельзя добавлять состояния/переходы во время работы.
- Ошибки графа (`InvalidGraphException`): пустые имена, дубли состояний, неизвестные состояния,
  повторная установка другого начального состояния, отсутствие начального состояния, пустое
  событие; превышение лимита вложенных переходов — `TransitionLimitExceededException`.
- Состояние — только имя строки; history/deep history, параллельные регионы и иерархические
  состояния не реализованы.
- Персистентности/снимков состояния нет: сохраняйте `getState()` и контекст в своём хранилище.
- `can()` проверяет guard без побочных эффектов; guard не должен иметь побочных эффектов, иначе
  результат `can()` повторит их при последующем `fire()`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/state-machine/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/state-machine
```
