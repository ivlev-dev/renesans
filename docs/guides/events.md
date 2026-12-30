# События и диспетчер

Пакет: [`renesans/events`](https://github.com/ivlev-dev/renesans/blob/main/packages/events/README.md). Пространство имён `Renesans\Events`.
PSR-14-совместимый диспетчер с приоритетами, wildcard-событиями, подписчиками и корутиновой
доставкой.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Events\EventDispatcher;
use Renesans\Events\NamedEvent;

$dispatcher = new EventDispatcher();

$dispatcher->listen('user.created', static function (NamedEvent $event): void {
    $id = $event->get('id');
});

$dispatcher->listen('user.*', static function (NamedEvent $event): void {
    // user.created, user.deleted и т.п.
}, priority: 5);

$dispatcher->listenOnce('user.created', static function (NamedEvent $event): void {
    // выполнится один раз и удалится до вызова
});

$dispatcher->dispatch(new NamedEvent('user.created', ['id' => 42]));
```

Событием может быть любой объект. Слушатель на родительский класс или интерфейс срабатывает для
наследника:

```php
final class OrderPaid
{
    public function __construct(public readonly int $orderId) {}
}

$dispatcher->listen(OrderPaid::class, static function (OrderPaid $event): void {
    // ...
});

$dispatcher->dispatch(new OrderPaid(7));
```

## Подписчики и строковые слушатели

`EventSubscriberInterface::getSubscribedEvents()` возвращает карту `событие => слушатель`.
Поддерживаются `callable|string`, `[callable|string, priority]` и списки таких элементов:

```php
use Renesans\Events\EventSubscriberInterface;

final class UserSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            'user.created' => static function (): void {},
            'user.deleted' => [
                [static function (): void {}, 10],
            ],
            'user.*' => [
                static function (): void {}, // приоритет 0
            ],
        ];
    }
}

$dispatcher->subscribe(new UserSubscriber());
```

Строковые слушатели (`ClassName`, `ClassName::method`, имя функции) разрешает `CallableResolver`.
Для DI-контейнера передайте собственный `CallableResolverInterface` вторым аргументом
`EventDispatcher` или через `$dispatcher->listen('event', 'service.id')`.

## Остановка и wildcard

```php
use Renesans\Events\NamedEvent;

$event = new NamedEvent('order.shipped', ['order' => 7]);
$event->name();               // order.shipped
$event->payload();            // ['order' => 7]
$event->get('order');         // 7
$event->get('missing', 'x');  // x
$event->has('order');         // true
$event->stopPropagation();    // оставшиеся слушатели не вызываются
```

Wildcard-паттерн `*` совпадает с любым событием, паттерн с `*` в конце (`user.*`,
`App\Events\*`) — префиксное совпадение. Имена события должны быть непустыми, иначе
`InvalidEventException`. Некорректный слушатель — `InvalidListenerException`.

## Асинхронная доставка

`dispatch()` синхронный и игнорирует `Future`, возвращённый слушателем. `dispatchAsync()`
запускает доставку в корутине и ждёт `Future` каждого слушателя перед следующим:

```php
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

$dispatcher->listen('report.ready', static function (): \Renesans\Coroutine\Future {
    return async(static function (): void {
        delay(0.1);
    });
});

await($dispatcher->dispatchAsync(new \Renesans\Events\NamedEvent('report.ready')));
```

`EventDispatcher` также реализует `ListenerProviderInterface`: `getListeners()`,
`getListenersForEvent()`, `hasListeners()`, `removeListener()`, `forget()`.

## Ограничения

- Исключения слушателей не перехватываются: они прерывают доставку и пробрасываются вызывающему.
- В синхронном `dispatch()` возвращённый слушателем `Future` не ожидается; для асинхронных
  слушателей используйте `dispatchAsync()` или собственную корутину.
- Wildcard поддерживает только шаблоны `*` и `prefix*`; произвольные регулярные выражения не
  поддерживаются.
- Строковый резолвер по умолчанию умеет функции, статические/инстанс-методы и `__invoke`-классы с
  конструктором без обязательных аргументов; для сервисов DI передайте свой резолвер.
- Пакет не содержит очереди событий и гарантий доставки между процессами.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/events/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/events
```

## PSR-14-совместимость, провайдер и события жизненного цикла

- `EventDispatcherInterface` наследует `Psr\EventDispatcher\EventDispatcherInterface`,
  `ListenerProviderInterface` — `Psr\EventDispatcher\ListenerProviderInterface`,
  `StoppableEventInterface` — `Psr\EventDispatcher\StoppableEventInterface` (с удобным
  `stopPropagation()` и трейтом `StoppableEventTrait`). `EventDispatcher` можно использовать как
  PSR-14 dispatcher/listener provider; события, реализующие только PSR
  `StoppableEventInterface`, также останавливают распространение.
- `Renesans\Bindings\Events\EventServiceProvider` (из `renesans/application-bindings`) регистрирует
  `EventDispatcher` и PSR-алиасы, читает секцию `events`:
  - `listeners`: `event => callable|string|[listener, priority]|list<...>` (замыкания, классы,
    сервисы, `Class::method`, wildcard `user.*`/`*`); слушатели регистрируются в `register()`,
    строковые сервисы резолвятся лениво;
  - `subscribers`: классы/сервисы/экземпляры `EventSubscriberInterface` (подключаются в `boot()`).
- **Lifecycle-события Application:** `ApplicationBooting`, `ApplicationBooted`,
  `ApplicationShuttingDown`, `ApplicationShutdown` (`Renesans\Application\Events`); публикуются
  через `Psr\EventDispatcher\EventDispatcherInterface` из контейнера, без диспетчера — no-op;
  ошибки shutdown-слушателей собираются и не прерывают завершение.
- **Lifecycle-события HTTP:** `RequestReceived`, `RequestHandled` (`getResponse()`),
  `RequestFailed` (`getError()`, `getResponse()`) с `getRequest()/getRequestId()/getRoute()`;
  публикуются внутри request scope для HTTP/1.1, HTTP/2, h2c и push-потоков без дублирования.
  Для upgrade-handshake события не публикуются (см. `http-api.md`). `HttpKernel` передаёт
  диспетчер в `HttpServer` автоматически; ошибки слушателей изолируются.

```php
use Renesans\Bindings\Events\EventServiceProvider;

// config/app.php: 'providers' => [\Renesans\Bindings\Events\EventServiceProvider::class, ...]
$app->register(new EventServiceProvider());
$app->boot();
$dispatcher = $app->get(\Psr\EventDispatcher\EventDispatcherInterface::class);
```
