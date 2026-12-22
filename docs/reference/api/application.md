# Пакет `renesans/application`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Application`, `Renesans\Application\Events`, `Renesans\Application\Exception`, `Renesans\Application\Runtime`. Публичных типов: 14.

## `Renesans\Application\AbstractServiceProvider`

**abstract class** · namespace `Renesans\Application`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Application\Application`

**final class** · namespace `Renesans\Application`

- Реализует: `Psr\Container\ContainerInterface`, `Renesans\DI\ApplicationContextInterface`

**Methods**

- `public function __construct(string $basePath, ?Renesans\Config\Config $config = null, ?Renesans\Config\Env $env = null, ?Renesans\DI\Container $container = null, ?Renesans\EventLoop\EventLoop $loop = null)`
- `public function basePath(string $path = ''): string`
- `public function boot(): void`
- `public function config(string $key, mixed $default = null): mixed`
- `public static function create(string $basePath): Renesans\Application\Application`
- `public function env(string $name, ?string $default = null): ?string`
- `public function environment(): string`
- `public function get(string $id): mixed`
- `public function getConfig(): Renesans\Config\Config`
- `public function getContainer(): Renesans\DI\Container`
- `public function getEnv(): Renesans\Config\Env`
- `public function getLoop(): Renesans\EventLoop\EventLoop`
- `public function has(string $id): bool`
- `public function isBooted(): bool`
- `public function isDevelopment(): bool`
- `public function isProduction(): bool`
- `public function isShutdown(): bool`
- `public function isTesting(): bool`
- `public function onShutdown(callable $callback): void`
- `public function providers(): array`
- `public function register(Renesans\Application\ServiceProviderInterface|string $provider): Renesans\Application\Application`
- `public function registerConfiguredProviders(): Renesans\Application\Application`
- `public function shutdown(): void`

## `Renesans\Application\ContainerRequestScope`

**final class** · namespace `Renesans\Application`

Adapts Container::withScope() to the HTTP request scope boundary.

- Реализует: `Renesans\Http\RequestScopeInterface`

**Methods**

- `public function __construct(Renesans\DI\Container $container)`
- `public function run(callable $callback): mixed`

## `Renesans\Application\ContainerServiceResolver`

**final class** · namespace `Renesans\Application`

Adapts the DI container to the HTTP router's service resolver contract. By default only explicitly registered services are exposed so DTO constructor parameters can still be mapped from the request body. With $allowAutowire=true (used for controllers) instantiable classes are also resolved through the container.

- Реализует: `Renesans\Http\Routing\ServiceResolverInterface`

**Methods**

- `public function __construct(Renesans\DI\Container $container, bool $allowAutowire = false)`
- `public function get(string $id): mixed`
- `public function has(string $id): bool`

## `Renesans\Application\Events\ApplicationBooted`

**final class** · namespace `Renesans\Application\Events`

- Наследует: `Renesans\Application\Events\ApplicationEvent`
- Реализует: `Psr\EventDispatcher\StoppableEventInterface`

**Cases / Constants**

- `public const string NAME = 'application.booted'`

**Methods**

- `public function name(): string`

## `Renesans\Application\Events\ApplicationBooting`

**final class** · namespace `Renesans\Application\Events`

- Наследует: `Renesans\Application\Events\ApplicationEvent`
- Реализует: `Psr\EventDispatcher\StoppableEventInterface`

**Cases / Constants**

- `public const string NAME = 'application.booting'`

**Methods**

- `public function name(): string`

## `Renesans\Application\Events\ApplicationEvent`

**abstract class** · namespace `Renesans\Application\Events`

- Реализует: `Psr\EventDispatcher\StoppableEventInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $application)`
- `public function getApplication(): Renesans\Application\Application`
- `public function isPropagationStopped(): bool`
- `public function name(): string`
- `public function stopPropagation(): void`

## `Renesans\Application\Events\ApplicationShutdown`

**final class** · namespace `Renesans\Application\Events`

- Наследует: `Renesans\Application\Events\ApplicationEvent`
- Реализует: `Psr\EventDispatcher\StoppableEventInterface`

**Cases / Constants**

- `public const string NAME = 'application.shutdown'`

**Methods**

- `public function name(): string`

## `Renesans\Application\Events\ApplicationShuttingDown`

**final class** · namespace `Renesans\Application\Events`

- Наследует: `Renesans\Application\Events\ApplicationEvent`
- Реализует: `Psr\EventDispatcher\StoppableEventInterface`

**Cases / Constants**

- `public const string NAME = 'application.shutting_down'`

**Methods**

- `public function name(): string`

## `Renesans\Application\Exception\ApplicationException`

**class** · namespace `Renesans\Application\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Application\HttpKernel`

**final class** · namespace `Renesans\Application`

**Methods**

- `public function __construct(Renesans\Application\Application $app, ?Renesans\Http\HttpServer $server = null)`
- `public function getHttpServer(): Renesans\Http\HttpServer`
- `public function isRunning(): bool`
- `public function run(): void`
- `public function start(): void`
- `public function stop(?float $timeout = null): void`

## `Renesans\Application\Runtime\HttpServerWorker`

**final class** · namespace `Renesans\Application\Runtime`

- Реализует: `Renesans\Runtime\WorkerInterface`

**Methods**

- `public function __construct(Renesans\Http\HttpServer $server, ?Renesans\EventLoop\EventLoop $loop = null, ?float $gracefulTimeout = null, ?callable $onError = null)`
- `public function getServer(): Renesans\Http\HttpServer`
- `public function reload(): void`
- `public function run(): void`
- `public function start(): void`
- `public function stop(?float $timeout = null): void`

## `Renesans\Application\Runtime\TcpServerWorker`

**final class** · namespace `Renesans\Application\Runtime`

- Реализует: `Renesans\Runtime\WorkerInterface`

**Methods**

- `public function __construct(Renesans\Server\TcpServer $server, ?Renesans\EventLoop\EventLoop $loop = null, ?float $gracefulTimeout = null, ?callable $onError = null)`
- `public function getServer(): Renesans\Server\TcpServer`
- `public function reload(): void`
- `public function run(): void`
- `public function start(): void`
- `public function stop(?float $timeout = null): void`

## `Renesans\Application\ServiceProviderInterface`

**interface** · namespace `Renesans\Application`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

