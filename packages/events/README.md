# renesans/events

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Диспетчер событий в стиле PSR-14: слушатели с приоритетами, wildcard-события, подписчики, остановка распространения, строковые слушатели через резолвер и асинхронная доставка через корутины.

Пространство имён: `Renesans\Events`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/events":"0.1.0"}}}'
composer require renesans/events:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6, `psr/log`, `psr/event-dispatcher`, `renesans/coroutine`, `renesans/event-loop`; для `EventServiceProvider` — `renesans/application`.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Events\EventDispatcher;
use Renesans\Events\NamedEvent;

$dispatcher = new EventDispatcher();

$dispatcher->listen('user.created', static function (NamedEvent $event): void {
    $userId = $event->get('id');
});

$dispatcher->listen('user.*', static function (NamedEvent $event): void {
    // сработает для user.created, user.deleted и т.д.
}, priority: 5);

$dispatcher->dispatch(new NamedEvent('user.created', ['id' => 42]));
```

События также могут быть обычными объектами:

```php
final class OrderPaid
{
    public function __construct(public readonly int $orderId)
    {
    }
}

$dispatcher->listen(OrderPaid::class, static function (OrderPaid $event): void {
    // ...
});

$dispatcher->dispatch(new OrderPaid(7));
```

## API

### `EventDispatcherInterface` и PSR-14

`Renesans\Events\EventDispatcherInterface` наследует `Psr\EventDispatcher\EventDispatcherInterface`, `ListenerProviderInterface` — `Psr\EventDispatcher\ListenerProviderInterface`, а `StoppableEventInterface` — `Psr\EventDispatcher\StoppableEventInterface`. `EventDispatcher` можно передавать как `Psr\EventDispatcher\EventDispatcherInterface` или `Psr\EventDispatcher\ListenerProviderInterface`; события, реализующие только PSR-интерфейс `StoppableEventInterface`, также останавливают распространение. Собственный `StoppableEventInterface` дополнительно требует удобный метод `stopPropagation(): void` (трейт `StoppableEventTrait` даёт готовую реализацию).

- `listen(string $event, callable|string $listener, int $priority = 0): void` — регистрирует слушателя. Чем выше приоритет, тем раньше вызов; при равном приоритете сохраняется порядок регистрации.
- `listenOnce(string $event, callable|string $listener, int $priority = 0): void` — одноразовый слушатель; удаляется перед первым вызовом, в том числе если бросает исключение.
- `subscribe(EventSubscriberInterface $subscriber): void` — регистрирует подписчика.
- `removeListener(string $event, callable|string $listener): void` — удаляет все регистрации указанного слушателя для события.
- `forget(string $event, callable|string|null $listener = null): void` — удаляет слушателя или всех слушателей события (включая wildcard-ключ, если передан он).
- `getListeners(string $event): list<callable>` — возвращает разрешённых слушателей в порядке вызова.
- `hasListeners(string $event): bool` — проверяет наличие слушателей с учётом wildcard.
- `dispatch(object $event): object` — синхронно вызывает слушателей и возвращает тот же объект события (слушатели могут мутировать его). Если слушатель вернул `Future`, синхронный dispatch его не ожидает, но учитывает отклонение: необработанная ошибка перенаправляется в error handler event loop (или всплывает из `Loop::run()`).
- `dispatchAsync(object $event): Future<object>` — запускает доставку в корутине и возвращает `Renesans\Coroutine\Future<object>`; если слушатель вернул `Future`, он дожидается его перед следующим слушателем. Необработанное отклонение итогового `Future` (если его никто не ожидал/не обработал) перенаправляется в error handler event loop.

`EventDispatcher` также реализует `ListenerProviderInterface` (и PSR-14 `Psr\EventDispatcher\ListenerProviderInterface`):

- `getListenersForEvent(object $event): iterable<callable>`
- `hasListeners(string $event): bool`

### `EventServiceProvider`

`EventServiceProvider` регистрирует в DI-контейнере `EventDispatcher` и псевдонимы `EventDispatcherInterface`, `ListenerProviderInterface`, `Psr\EventDispatcher\EventDispatcherInterface`, `Psr\EventDispatcher\ListenerProviderInterface`. Строковые слушатели разрешаются через `ContainerCallableResolver`: сервис из контейнера, класс (с автовайрингом), `Class::method`, функция.

Секция конфигурации `events`:

```php
'events' => [
    'listeners' => [
        'user.created' => [
            static function (NamedEvent $event): void {
                // замыкание
            },
            [UserCreatedListener::class, 10], // класс/сервис и приоритет
        ],
        'user.*' => ['app.listener', 5],
    ],
    'subscribers' => [
        UserSubscriber::class,      // класс или id сервиса из контейнера
        'app.audit_subscriber',
        new AuditSubscriber(),      // экземпляр EventSubscriberInterface
    ],
],
```

Поддерживаются форматы слушателя `callable|string`, `[listener, priority]` и списки таких элементов. Слушатели регистрируются на этапе `register()` провайдера (строковые сервисы резолвятся лениво при вызове), подписчики — на этапе `boot()`. Некорректная структура конфигурации даёт `EventDispatcherException`.

```php
$app->register(new \Renesans\Bindings\Events\EventServiceProvider());
$app->boot();
$dispatcher = $app->get(\Psr\EventDispatcher\EventDispatcherInterface::class);
```

### Имена событий и наследование

Имя события определяется так:

- для `NamedEvent` и событий, реализующих `EventInterface::name()`, учитывается возвращаемое имя;
- для всех событий учитывается класс, родительские классы и реализованные интерфейсы (`EventInterface`, `StoppableEventInterface`, пользовательские интерфейсы).

Слушатель на интерфейс или родительский класс сработает для наследника. Имя события должно быть непустым, иначе выбрасывается `InvalidEventException`.

Wildcard-паттерны:

- `*` — любое событие;
- паттерн, оканчивающийся на `*` (например `user.*` или `App\Events\*`), — префиксное совпадение с любым из имён события.

### `NamedEvent`

```php
use Renesans\Events\NamedEvent;

$event = new NamedEvent('order.shipped', ['order' => 7]);

$event->name();                 // 'order.shipped'
$event->payload();              // ['order' => 7]
$event->get('order');           // 7
$event->get('missing', 'none'); // 'none'
$event->has('order');           // true
```

`NamedEvent` реализует `EventInterface` и `StoppableEventInterface`.

### Остановка распространения

`StoppableEventInterface` (наследует PSR-14 `Psr\EventDispatcher\StoppableEventInterface`):

```php
public function isPropagationStopped(): bool;
public function stopPropagation(): void;
```

Перед вызовом каждого следующего слушателя диспетчер проверяет `isPropagationStopped()` (в том числе для событий, реализующих только `Psr\EventDispatcher\StoppableEventInterface`); после остановки оставшиеся слушатели не вызываются. Исключения слушателей не перехватываются и прерывают доставку — ошибки не проглатываются.

Lifecycle-события ядра (`Renesans\Application\Events\*`, `Renesans\Http\Events\*`) — обычные объекты-события, поэтому подписывайтесь на них по классу (`RequestHandled::class`), родительскому интерфейсу или `*`.

### Подписчики

`EventSubscriberInterface::getSubscribedEvents()` возвращает карту `событие => слушатель`. Поддерживаются форматы:

```php
use Renesans\Events\EventSubscriberInterface;

final class UserSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            'user.created' => static function (): void {
                // приоритет 0
            },
            'user.deleted' => [
                static function (): void {
                    // приоритет 10
                },
                10,
            ],
            'user.*' => [
                [static function (): void {
                    // приоритет 0
                }, 0],
                [static function (): void {
                    // приоритет 20
                }, 20],
            ],
        ];
    }
}

$dispatcher->subscribe(new UserSubscriber());
```

Форматы: `callable|string`, `[callable|string, priority]`, список `callable|string` и/или `[callable|string, priority]`. Некорректные значения дают `InvalidListenerException`.

### Строковые слушатели и резолвер

`CallableResolver` (реализация `CallableResolverInterface`) по умолчанию поддерживает:

- строку-функцию (`'strlen'`) и статические callable;
- `ClassName::method` — статический метод или метод экземпляра с конструктором без обязательных аргументов;
- `ClassName` — класс с `__invoke` и конструктором без обязательных аргументов.

Для интеграции с контейнером передайте свой резолвер:

```php
$dispatcher = new EventDispatcher($containerResolver);
$dispatcher->listen('user.created', 'app.listener.user_created');
```

Некорректный слушатель даёт `InvalidListenerException`.

### Синхронный и асинхронный диспатч

- `dispatch()` синхронный: возврат `Future` из слушателя не ожидается, но диспетчер учитывает его для репорта необработанного отклонения через error handler event loop; исключения и остановка распространения работают как обычно.
- `dispatchAsync()` выполняет слушателей внутри корутины: если слушатель возвращает `Future`, диспетчер дожидается его (`await`) перед вызовом следующего; слушатель также может сам использовать `delay()`/`await()` внутри корутины. Отклонённый `Future` или исключение отклоняют итоговый `Future`, оставшиеся слушатели не вызываются; если итоговый `Future` оставлен без обработки, ошибка перенаправляется в error handler event loop.

```php
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

$dispatcher->listen('report.ready', static function (NamedEvent $event): \Renesans\Coroutine\Future {
    return async(static function () use ($event): void {
        delay(0.1);
        // ...
    });
});

await($dispatcher->dispatchAsync(new NamedEvent('report.ready')));
```

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Events
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/events
```
