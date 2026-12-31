# renesans/state-machine

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Графовая событийная машина состояний с корутиновыми guard/action/onEnter/onExit, приоритетами переходов, очередью событий и экспортом в Mermaid/DOT.

Пространство имён: `Renesans\StateMachine`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/state-machine":"0.1.0"}}}'
composer require renesans/state-machine:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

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
        guard: static fn(TransitionContext $ctx): bool => $ctx->payload['ok'] ?? false,
        action: static function (TransitionContext $ctx): void {
        },
        priority: 10,
    )
    ->onUnhandled(static function (string $event, mixed $payload, StateMachine $machine): void {
    })
    ->build($context = ['user' => 1]);

$machine->start();            // выполняет onEnter начального состояния
$machine->can('load');        // проверяет guard без выполнения перехода
$transition = $machine->fire('load', ['id' => 1]); // ?Transition
$machine->getState();         // 'idle'
$machine->isFinal();
$machine->getLastTransition();
```

`fire()` при первом вызове автоматически запускает машину (выполняет entry-действия начального состояния), если `start()` не вызывался.

## API

[`StateMachine`](src/StateMachine.php):

- `StateMachine::define(?string $initial = null): StateMachineBuilder`;
- `start(): void` — идемпотентно выполняет `onEnter` начального состояния;
- `fire(string $event, mixed $payload = null): ?Transition` — возвращает выбранный переход или `null`, если событие не обработано (состояние не меняется);
- `can(string $event, mixed $payload = null): bool` — проверяет, сработает ли guard хотя бы одного перехода;
- `getState()`, `isStarted()`, `isFinal()`, `getLastTransition()`, `getGraph()`, `getContext()`, `setContext()`, `getLoop()`;
- `toArray()`, `toMermaid()`, `toDot()` — экспорт графа.

[`StateMachineBuilder`](src/StateMachineBuilder.php): `initial()`, `state()`, `finalState()`, `onEnter()`, `onExit()`, `transition($from, $to, $event, $guard = null, $action = null, $priority = 0)`, `onUnhandled(callable)`, `maxTransitions(int $max)` (по умолчанию `StateMachine::DEFAULT_MAX_TRANSITIONS = 100`), `build(mixed $context = null, ?EventLoop $loop = null)`.

[`TransitionContext`](src/TransitionContext.php) доступен во всех колбэках: `event`, `payload`, `from`, `to`, `transition`, `graph`, `machine`, плюс `getContext()`/`setContext()`.

[`Transition`](src/Transition.php): `from`, `to`, `event`, `guard`, `action`, `priority`, `order`; `getName()`, `hasGuard()`, `hasAction()`.

[`StateGraph`](src/StateGraph.php) и [`StateDefinition`](src/StateDefinition.php) — валидированный граф: `getStates()`, `getStateList()`, `getTransitions()`, `getTransitionsFrom()`, `getInitialState()`, `hasState()`, `getState()`, `isFinal()`, `getStateNames()`, `toArray()`, `toMermaid()`, `toDot()`. Поддерживается wildcard-событие `StateGraph::WILDCARD_EVENT` (`'*'`).

## Порядок и поведение

- Переходы сортируются по `priority` по убыванию, затем по порядку добавления. Выбирается первый переход, чей guard вернул `true`; если ни один не подошёл — вызывается `onUnhandled($event, $payload, $machine)` и возвращается `null`.
- Порядок выполнения перехода: `onExit` исходного состояния -> `action` перехода -> смена состояния -> `onEnter` целевого состояния. Исключение в guard/действии/хуке пробрасывается, состояние на момент исключения до смены (`state` меняется после action) остаётся прежним.
- Guard, action, onEnter/onExit и `onUnhandled` могут возвращать `Renesans\Coroutine\Future` — тогда значение ожидается через `await()`. Возврат `Future` вне корутины бросает `AsyncActionOutsideCoroutineException`.
- Если `fire()` вызван во время обработки другого события из той же корутины, событие ставится в очередь и обрабатывается после завершения текущего перехода (возвращается `null`). Из другой корутины `fire()` ждёт результата через `Deferred`/`Future`.
- Число вложенных переходов за один drain-цикл ограничено `maxTransitions` (по умолчанию 100); превышение бросает `TransitionLimitExceededException` и прерывает цикл (рекурсивный `fire()` из action не может зациклить машину).
- Если guard/action бросает исключение, очередь ожидающих событий отклоняется этим исключением.
- `build()` использует переданный `EventLoop`, иначе loop текущей корутины или `Loop::get()`.
- Ошибки графа/билдера: `InvalidGraphException` (пустые имена, дубли состояний, неизвестные состояния, повторная установка другого начального состояния, отсутствие начального состояния, пустое событие); превышение лимита вложенных переходов — `TransitionLimitExceededException`.

## Экспорт

```php
echo $machine->toMermaid();
echo $machine->toDot();
$data = $machine->toArray(); // nodes/edges
```

Mermaid/DOT экранируют специальные символы и показывают guard-переходы с пометкой `[guard]`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/state-machine/tests
# или из корня
make test ARGS="--testsuite=StateMachine"
```
