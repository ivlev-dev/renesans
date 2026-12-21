# Пакет `renesans/events`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Events`, `Renesans\Events\Exception`. Публичных типов: 15.

## `Renesans\Events\CallableResolver`

**final class** · namespace `Renesans\Events`

- Реализует: `Renesans\Events\CallableResolverInterface`

**Methods**

- `public function resolve(callable|string $listener): callable`

## `Renesans\Events\CallableResolverInterface`

**interface** · namespace `Renesans\Events`

**Methods**

- `public function resolve(callable|string $listener): callable`

## `Renesans\Events\ContainerCallableResolver`

**final class** · namespace `Renesans\Events`

- Реализует: `Renesans\Events\CallableResolverInterface`

**Methods**

- `public function __construct(Psr\Container\ContainerInterface $container, ?Renesans\Events\CallableResolverInterface $fallback = null)`
- `public function resolve(callable|string $listener): callable`

## `Renesans\Events\EventDispatcher`

**final class** · namespace `Renesans\Events`

- Реализует: `Psr\EventDispatcher\EventDispatcherInterface`, `Psr\EventDispatcher\ListenerProviderInterface`, `Renesans\Events\EventDispatcherInterface`, `Renesans\Events\ListenerProviderInterface`

**Methods**

- `public function __construct(?Renesans\Events\CallableResolverInterface $resolver = null)`
- `public function dispatch(object $event): object`
- `public function dispatchAsync(object $event): Renesans\Coroutine\Future`
- `public function forget(string $event, callable|string|null $listener = null): void`
- `public function getListeners(string $event): array`
- `public function getListenersForEvent(object $event): iterable`
- `public function hasListeners(string $event): bool`
- `public function listen(string $event, callable|string $listener, int $priority = 0): void`
- `public function listenOnce(string $event, callable|string $listener, int $priority = 0): void`
- `public function removeListener(string $event, callable|string $listener): void`
- `public function subscribe(Renesans\Events\EventSubscriberInterface $subscriber): void`

## `Renesans\Events\EventDispatcherInterface`

**interface** · namespace `Renesans\Events`

- Расширяет интерфейсы: `Psr\EventDispatcher\EventDispatcherInterface`

**Methods**

- `public function dispatch(object $event): object`
- `public function dispatchAsync(object $event): Renesans\Coroutine\Future`
- `public function forget(string $event, callable|string|null $listener = null): void`
- `public function getListeners(string $event): array`
- `public function hasListeners(string $event): bool`
- `public function listen(string $event, callable|string $listener, int $priority = 0): void`
- `public function listenOnce(string $event, callable|string $listener, int $priority = 0): void`
- `public function removeListener(string $event, callable|string $listener): void`
- `public function subscribe(Renesans\Events\EventSubscriberInterface $subscriber): void`

## `Renesans\Events\EventInterface`

**interface** · namespace `Renesans\Events`

**Methods**

- `public function name(): string`

## `Renesans\Events\EventServiceProvider`

**final class** · namespace `Renesans\Events`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function __construct()`
- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Events\EventSubscriberInterface`

**interface** · namespace `Renesans\Events`

**Methods**

- `public static function getSubscribedEvents(): array`

## `Renesans\Events\Exception\EventDispatcherException`

**class** · namespace `Renesans\Events\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Events\Exception\InvalidEventException`

**final class** · namespace `Renesans\Events\Exception`

- Наследует: `Renesans\Events\Exception\EventDispatcherException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Events\Exception\InvalidListenerException`

**final class** · namespace `Renesans\Events\Exception`

- Наследует: `Renesans\Events\Exception\EventDispatcherException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Events\ListenerProviderInterface`

**interface** · namespace `Renesans\Events`

- Расширяет интерфейсы: `Psr\EventDispatcher\ListenerProviderInterface`

**Methods**

- `public function getListenersForEvent(object $event): iterable`
- `public function hasListeners(string $event): bool`

## `Renesans\Events\NamedEvent`

**final class** · namespace `Renesans\Events`

- Реализует: `Psr\EventDispatcher\StoppableEventInterface`, `Renesans\Events\EventInterface`, `Renesans\Events\StoppableEventInterface`

**Methods**

- `public function __construct(string $name, array $payload = [])`
- `public function get(string $key, mixed $default = null): mixed`
- `public function has(string $key): bool`
- `public function isPropagationStopped(): bool`
- `public function name(): string`
- `public function payload(): array`
- `public function stopPropagation(): void`

## `Renesans\Events\StoppableEventInterface`

**interface** · namespace `Renesans\Events`

- Расширяет интерфейсы: `Psr\EventDispatcher\StoppableEventInterface`

**Methods**

- `public function isPropagationStopped(): bool`
- `public function stopPropagation(): void`

## `Renesans\Events\StoppableEventTrait`

**trait** · namespace `Renesans\Events`

**Methods**

- `public function isPropagationStopped(): bool`
- `public function stopPropagation(): void`

