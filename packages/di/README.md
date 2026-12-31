# renesans/di

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Корутино-безопасный DI-контейнер (PSR-11) с автовайрингом, временами жизни `singleton`/`scoped`/`transient`, асинхронными фабриками, атрибутами и освобождением ресурсов.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/di":"0.1.0"}}}'
composer require renesans/di:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use Renesans\DI\Attribute\Inject;
use Renesans\DI\Container;
use Renesans\DI\Lifetime;

interface Clock
{
    public function now(): int;
}

final class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }
}

final class Greeter
{
    public function __construct(
        #[Inject(Clock::class)] private readonly Clock $clock,
    ) {
    }

    public function greet(): string
    {
        return 'now=' . $this->clock->now();
    }
}

$container = new Container();
$container->bind(Clock::class, SystemClock::class, Lifetime::Singleton);

echo $container->get(Greeter::class)->greet() . "\n";
var_dump($container instanceof ContainerInterface);
```

## Регистрация сервисов

[`Container`](src/Container.php) (`Renesans\DI\Container`):

- `value(string $id, mixed $value)` — готовое значение (включая `null`).
- `singleton(string $id, callable|string|null $definition = null)` и `scoped(...)`, `transient(...)` — регистрация с временем жизни. `null` — автовайринг класса с именем `$id`; строка-класс — автовайринг указанного класса; callable — фабрика, параметры которой автовайрятся.
- `factory(string $id, callable $factory, Lifetime $lifetime = Lifetime::Transient)` — явная фабрика.
- `register(string $id, Lifetime $lifetime, callable|string|null $definition = null)` — общий вариант.
- `bind(string $interface, string $implementation, Lifetime $lifetime = Lifetime::Transient)` — реализация регистрируется, если ещё не зарегистрирована (с указанным временем жизни), а интерфейс становится псевдонимом. `bind(A::class, A::class)` просто регистрирует класс.
- `alias(string $alias, string $id)` — псевдоним.
- Повторная регистрация существующего `$id` переопределяет определение и сбрасывает закэшированные singleton/scoped-экземпляры.

[`Lifetime`](src/Lifetime.php) — enum `Singleton`, `Scoped`, `Transient`.

## Автовайринг и атрибуты

- Конструктор, параметры фабрик, методов и функций разрешаются по типу; учитываются `self`/`parent`, union/intersection-типы, значения по умолчанию, `nullable`, вариадические параметры (получают `[]`).
- Атрибуты классов `#[Singleton]`, `#[Scoped]`, `#[Transient]` задают время жизни при автовайринге (явная регистрация имеет приоритет).
- [`#[Inject(?string $id = null)]`](src/Attribute/Inject.php) на параметре или свойстве: по типу или по явному идентификатору сервиса из контейнера.
- `invoke(callable|array|string $callable, array $overrides = []): mixed` — вызов callable с автовайрингом. `$overrides` ключуются по имени параметра и передаются как есть; внутри корутины результат-`Future` ожидается автоматически. Вне корутины асинхронные зависимости или возврат `Future` дают `CoroutineRequiredException`.
- `has(string $id): bool` проверяет значения, определения, псевдонимы и инстанцируемые классы. `isRegistered(string $id): bool` (и alias `hasDefinition()`) возвращает `true` только для явно зарегистрированных значений/определений (с учётом псевдонимов) и `false` для классов, доступных лишь через автовайринг. `get(string $id): mixed` — PSR-11; отсутствие — `NotFoundException`, неразрешимый параметр — `UnresolvableParameterException`, цикл — `CircularDependencyException` (с `getChain()`).

## Асинхронность и области видимости

- Фабрика может возвращать `Future`; внутри корутины `get()` дождётся результата, вне корутины будет брошен `CoroutineRequiredException`. `getAsync(string $id): Future` возвращает `Future` даже вне корутины (синхронные ошибки превращаются в отклонённый `Future`). Параллельные запросы одного асинхронного singleton разделяют один pending-`Future`.
- `Scoped`-экземпляры изолированы по корутинам (у каждой корутины свой автоматический scope) и освобождаются при её завершении; singleton общий для контейнера.
- `withScope(callable $callback, mixed ...$args): mixed` выполняет колбэк в отдельном scope и освобождает scoped-сервисы после завершения (внутри корутины — ожидает; вне корутины — прокручивает event loop). Вложенные `withScope()` изолированы.
- `getReflection(): ReflectionCache` даёт доступ к используемому кэшу рефлексии.

## Освобождение ресурсов

- [`DisposableInterface::dispose()`](src/DisposableInterface.php) и [`AsyncDisposableInterface::disposeAsync(): Future`](src/AsyncDisposableInterface.php).
- Освобождение выполняется в обратном порядке создания; для объектов, реализующих оба интерфейса, сначала вызывается `dispose()`, затем ожидается `disposeAsync()`.
- `close()` (и синоним `dispose()`) закрывает root scope; внутри корутины дожидается асинхронных деструкторов, вне корутины при необходимости прокручивает цикл. Если цикл уже запущен вне корутины, асинхронное освобождение планируется в цикле (fire-and-forget), ошибки передаются error handler цикла. В остальных случаях первая ошибка освобождения пробрасывается, остальные передаются error handler цикла.
- В `withScope()` ошибка колбэка имеет приоритет над ошибками освобождения.

## Интеграция

`Application` из [`renesans/application`](../application/README.md) владеет `Container` и регистрирует в нём `Application`, `Config`, `Env`, `Container`, `EventLoop` и `ContainerInterface`. Сервис-провайдеры логгера и кэша регистрируют свои сервисы через этот контейнер.

## Внутреннее устройство

`Container` (`Renesans\DI\Container`) — фасад регистрации и резолва сервисов. Планирование сигнатур и кэш метаданных вынесены в `Internal\ReflectionPlanner`, планирование/вызов callable с автовайрингом и асинхронным разрешением аргументов — в `Internal\Invoker`, жизненный цикл root/ambient/корутинных scope и освобождение ресурсов — в `Internal\ScopeManager`. Публичный API, PSR-11 и семантика lifetime/scoped-сервисов не изменились.

## Тесты

```bash
make test ARGS="--testsuite=DI"
docker compose exec -T php ./vendor/bin/phpunit packages/di/tests
```
