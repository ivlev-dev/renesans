# Пакет `renesans/di`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\DI`, `Renesans\DI\Attribute`, `Renesans\DI\Exception`. Публичных типов: 14.

## `Renesans\DI\ApplicationContextInterface`

**interface** · namespace `Renesans\DI`

Минимальный контракт приложения, необходимый тестовым клиентам и интеграциям: контейнер, конфигурация и управление жизненным циклом boot().

- Расширяет интерфейсы: `Psr\Container\ContainerInterface`

**Methods**

- `public function boot(): void`
- `public function config(string $key, mixed $default = null): mixed`
- `public function isBooted(): bool`

## `Renesans\DI\AsyncDisposableInterface`

**interface** · namespace `Renesans\DI`

**Methods**

- `public function disposeAsync(): Renesans\Coroutine\Future`

## `Renesans\DI\Attribute\Inject`

**final class** · namespace `Renesans\DI\Attribute`

**Properties**

- `public readonly ?string $id`

**Methods**

- `public function __construct(?string $id = null)`

## `Renesans\DI\Attribute\Scoped`

**final class** · namespace `Renesans\DI\Attribute`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\DI\Attribute\Singleton`

**final class** · namespace `Renesans\DI\Attribute`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\DI\Attribute\Transient`

**final class** · namespace `Renesans\DI\Attribute`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\DI\Container`

**final class** · namespace `Renesans\DI`

- Реализует: `Psr\Container\ContainerInterface`

**Methods**

- `public function __construct(?Renesans\Reflection\ReflectionCache $reflection = null, ?Renesans\EventLoop\EventLoop $loop = null)`
- `public function alias(string $alias, string $id): Renesans\DI\Container`
- `public function bind(string $interface, string $implementation, Renesans\DI\Lifetime $lifetime = Renesans\DI\Lifetime::Transient): Renesans\DI\Container` — Binds an interface to an implementation. The implementation is resolved through the container: when it has no explicit registration it is registered with the given lifetime, otherwise its existing registration is kept, and the interface becomes an alias of the implementation.
- `public function close(): void` — Releases the root scope and resets scoped services. Inside a coroutine asynchronous disposers are awaited. Outside a coroutine the event loop is driven until async disposal finishes; when the loop is already running outside a coroutine disposal is scheduled in the loop and its errors are reported to the loop error handler. All disposers run in reverse creation order; otherwise the first disposal error is thrown.
- `public function dispose(): void`
- `public function factory(string $id, callable $factory, Renesans\DI\Lifetime $lifetime = Renesans\DI\Lifetime::Transient): Renesans\DI\Container`
- `public function get(string $id): mixed`
- `public function getAsync(string $id): Renesans\Coroutine\Future`
- `public function getReflection(): Renesans\Reflection\ReflectionCache`
- `public function has(string $id): bool`
- `public function hasDefinition(string $id): bool`
- `public function invoke(callable|array|string $callable, array $overrides = []): mixed` — Invokes a callable with autowired parameters. Overrides are keyed by parameter name and take priority over type/Inject resolution. Overrides are passed as-is.
- `public function isRegistered(string $id): bool` — Returns true only for explicitly registered services: values, definitions or aliases resolving to them. Autowireable classes that were never registered return false (unlike has(), which also reports instantiable classes).
- `public function register(string $id, Renesans\DI\Lifetime $lifetime, callable|string|null $definition = null): Renesans\DI\Container` — Registers a service. A null definition autowires the id as a class-string, a class-string definition autowires that class, and a callable is used as a factory whose parameters are autowired. Registering an existing id overrides it and clears cached singleton and scoped instances of that id.
- `public function scoped(string $id, callable|string|null $definition = null): Renesans\DI\Container`
- `public function singleton(string $id, callable|string|null $definition = null): Renesans\DI\Container`
- `public function transient(string $id, callable|string|null $definition = null): Renesans\DI\Container`
- `public function value(string $id, mixed $value): Renesans\DI\Container`
- `public function withScope(callable $callback, mixed ...$args): mixed` — Executes the callback in a dedicated coroutine with an isolated scope and releases all scoped services after the callback finishes. Works inside a coroutine (awaits the scope coroutine) and outside a coroutine (runs the container event loop until done). Outside a coroutine while the loop is already running it throws CoroutineRequiredException. Disposal failures after a successful callback are thrown (the first one) while the rest are forwarded to the loop error handler. If the callback fails, its exception has priority and all disposal failures are forwarded to the loop error handler.

## `Renesans\DI\DisposableInterface`

**interface** · namespace `Renesans\DI`

**Methods**

- `public function dispose(): void`

## `Renesans\DI\Exception\CircularDependencyException`

**class** · namespace `Renesans\DI\Exception`

- Наследует: `Renesans\DI\Exception\DIException`
- Реализует: `Psr\Container\ContainerExceptionInterface`, `Stringable`, `Throwable`

**Methods**

- `public function __construct(array $chain, string $message = '')`
- `public function getChain(): array`

## `Renesans\DI\Exception\CoroutineRequiredException`

**class** · namespace `Renesans\DI\Exception`

- Наследует: `Renesans\DI\Exception\DIException`
- Реализует: `Psr\Container\ContainerExceptionInterface`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\DI\Exception\DIException`

**class** · namespace `Renesans\DI\Exception`

- Наследует: `RuntimeException`
- Реализует: `Psr\Container\ContainerExceptionInterface`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\DI\Exception\NotFoundException`

**class** · namespace `Renesans\DI\Exception`

- Наследует: `Renesans\DI\Exception\DIException`
- Реализует: `Psr\Container\ContainerExceptionInterface`, `Psr\Container\NotFoundExceptionInterface`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\DI\Exception\UnresolvableParameterException`

**class** · namespace `Renesans\DI\Exception`

- Наследует: `Renesans\DI\Exception\DIException`
- Реализует: `Psr\Container\ContainerExceptionInterface`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\DI\Lifetime`

**final enum** · namespace `Renesans\DI`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

