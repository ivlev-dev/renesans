# Application, DI и конфигурация

Пакеты: [`renesans/application`](https://github.com/ivlev-dev/renesans/blob/main/packages/application/README.md),
[`renesans/di`](https://github.com/ivlev-dev/renesans/blob/main/packages/di/README.md),
[`renesans/config`](https://github.com/ivlev-dev/renesans/blob/main/packages/config/README.md),
[`renesans/console`](https://github.com/ivlev-dev/renesans/blob/main/packages/console/README.md),
[`renesans/application-bindings`](https://github.com/ivlev-dev/renesans/blob/main/packages/application-bindings/README.md).

## Загрузка приложения

```mermaid
sequenceDiagram
    participant Entry as public/index.php or bin/console
    participant App as Application
    participant Env as Env::fromGlobals
    participant Dotenv as Dotenv + .env
    participant Config as Config::fromDirectory
    participant DI as Container
    participant Provider as ServiceProvider

    Entry->>App: new Application(basePath)
    App->>Env: fromGlobals()
    App->>Dotenv: load basePath/.env without override
    Dotenv-->>Env: with(array, override=false)
    App->>Config: load config/*.php with $env
    Config-->>App: Config values
    App->>DI: values Application, Config, Env, EventLoop, aliases
    Entry->>App: register(provider)
    Entry->>App: boot()
    App->>Provider: register(app)
    App->>Provider: boot(app)
    Provider->>DI: register services
```

- `Application::__construct(string $basePath, ?Config $config = null, ?Env $env = null,
  ?Container $container = null, ?EventLoop $loop = null)`.
- Если `Config` не передана, загружаются все `config/*.php` (имя файла = ключ верхнего уровня);
  файлы получают переменную `$env`.
- `.env` подмешивается без перезаписи уже существующих переменных окружения.
- `environment()` берёт `APP_ENV`, затем `config('app.env')`, по умолчанию `production`.
- `register()` запрещён после `boot()`; дубликаты провайдеров по классу игнорируются.
- `shutdown()` идемпотентен: shutdown-колбэки в обратном порядке, затем `Container::close()`,
  первая ошибка пробрасывается после выполнения всех шагов.

## DI-контейнер

```mermaid
flowchart LR
    Get["get(id) или invoke(callable)"] --> Has{"Есть определение?"}
    Has -->|value| Return["Вернуть значение"]
    Has -->|singleton| Root["Root scope singleton"]
    Has -->|scoped| Scope["Scope текущей корутины / withScope"]
    Has -->|transient| New["Новый экземпляр"]
    Has -->|alias| Resolve["Разрешить target"]
    Has -->|класс| Auto["Автовайринг конструктора"]
    Root --> Cache["Кэш экземпляров"]
    Scope --> Cache
    New --> Factory["Factory callable / Future"]
    Auto --> Factory
    Resolve --> Get
    Factory --> Dispose["DisposableInterface / AsyncDisposableInterface"]
    Cache --> Close["withScope / close -> dispose"]
```

- Времена жизни: `Lifetime::Singleton`, `Lifetime::Scoped`, `Lifetime::Transient`; атрибуты
  `#[Singleton]`, `#[Scoped]`, `#[Transient]` задают время жизни при автовайринге.
- `#[Inject(?string $id = null)]` на параметре/свойстве выбирает сервис по типу или явному id.
- Фабрика может вернуть `Future`: внутри корутины `get()` дождётся результата, вне корутины —
  `CoroutineRequiredException`; `getAsync()` возвращает `Future` всегда. Параллельные запросы
  одного асинхронного singleton разделяют один pending-`Future`.
- `Scoped`-экземпляры изолированы по корутине (автоматический scope) или по `withScope()`; после
  завершения освобождаются в обратном порядке создания.
- `isRegistered(string $id): bool` (alias `hasDefinition()`) отличает явно зарегистрированные
  значения/определения от классов, доступных только через автовайринг (`has()` возвращает `true` для
  обоих).
- `DisposableInterface::dispose()` вызывается до `AsyncDisposableInterface::disposeAsync()`.
- Исключения: `NotFoundException`, `UnresolvableParameterException`, `CircularDependencyException`
  (с `getChain()`), `CoroutineRequiredException`.

## Конфигурация и окружение

- `Config::fromDirectory($directory, $env)`, `Config::fromFile($path, $env)`, `get('a.b.c')`,
  `has()`, `set()`, `with()`, `all()`. Точное значение с точкой на текущем уровне имеет приоритет;
  `has()` учитывает `null`; `set('')` запрещён.
- `Env`: `get()`, `require()`, `bool()` (`true/1/yes/on` и `false/0/no/off`), `int()`, `float()`,
  `withFile()`/`with()` (без перезаписи по умолчанию), `applyToProcess()`.
- `Dotenv::parse()`: комментарии `#`, `export`, одинарные/двойные кавычки, экранирование,
  интерполяция только ранее объявленных в файле переменных; ошибки — `ConfigException`.

## HTTP и консольные ядра

```mermaid
flowchart TD
    Entry["HttpKernel::run()"] --> Boot["Application::boot()"]
    Boot --> Build["Собрать HttpServer из http.*"]
    Build --> Start["server->start()"]
    Start --> Signals["onSignal(SIGTERM, SIGINT)"]
    Signals --> Run["Application EventLoop::run()"]
    Run --> Stop["server->stop(shutdown_timeout)"]
    Stop --> Shutdown["Application::shutdown()"]

    CEntry["ConsoleKernel::run()"] --> CBoot["Application::boot()"]
    CBoot --> Commands["console.commands -> Console"]
    Commands --> RunCmd["Console::run(argv)"]
    RunCmd --> CShutdown["Application::shutdown()"]
```

`HttpKernel` принимает `http.address`, `http.handler`, `http.middleware`, `http.error_handler`,
`http.options` (полный набор `HttpServerOptions`, включая HTTP/2, таймауты и `compression`),
`http.server_options` (полный набор `ServerOptions`, включая `tls`), `http.shutdown_timeout`,
`http.request_scope` (`RequestScopeInterface`; по умолчанию `ContainerRequestScope`, привязывающий
scope DI к каждому HTTP-запросу и HTTP/2-потоку через `Container::withScope()`) и `http.server` /
`http.server_factory` (экземпляр `HttpServer`, id сервиса или callable-фабрика вместо жёсткого
`new HttpServer`). Экземпляр `HttpServer` также можно передать в `HttpKernel::__construct()`.
`Renesans\Bindings\Console\ConsoleKernel` (из `renesans/application-bindings`) добавляет команды
из `console.commands` (экземпляры, классы или id сервисов) и встроенные `list`/`help`.
`Application` требует `renesans/runtime`; `ext-pcntl` опционален (`suggest`): без него
`HttpKernel::run()` работает без обработчиков сигналов. `Console`/`Application` не требуют
`ext-pcntl`, `event-loop` использует его только для `onSignal()`.

## Провайдеры и инструментация

ServiceProvider'ы живут в [`renesans/application-bindings`](https://github.com/ivlev-dev/renesans/blob/main/packages/application-bindings/README.md)
(пространство имён `Renesans\Bindings\<Domain>`): `Cache`, `Logger`, `Migrations`, `Orm`
(алиас `Bindings\Orm\Provider\OrmServiceProvider`), `Queue`, `Scheduler`, `Csrf`, `Events`,
`Features`, `Filesystem`, `Mailer`, `Observability`, `RateLimit`, `Security`, `Session`,
`Webhooks`, `WebSocket`. Они ленивы, читают свои секции конфига, поддерживают override готовыми
объектами/сервисами DI и не перезаписывают явно зарегистрированные сервисы. Доменные пакеты
поставляют только предметные классы/интерфейсы; консольные команды (`about`, `route:list`,
`make:*`, `migrate*`, `queue:*`, `schedule:*`) также поставляются `application-bindings`.
Крупные провайдеры (`RateLimitServiceProvider`, `ObservabilityServiceProvider`,
`MailerServiceProvider`, `FeaturesServiceProvider`) декомпозированы на 28 внутренних
билдеров/регистраторов/фабрик (`Internal\*`: RateLimit — 7, Observability — 9, Mailer — 6,
Features — 6), публичные FQCN и контракты сохранены. Для всех перенесённых
ServiceProvider'ов в `application-bindings` сохранены BC-алиасы старых FQCN (`autoload.files`);
команды и `ConsoleKernel` алиасов не имеют.
- `Renesans\Bindings\Observability\ObservabilityServiceProvider` умеет оборачивать
  БД/очереди/HTTP-клиент/Redis декораторами инструментации (`observability.instrumentation.*`),
  которые пишут метрики/спаны, не меняя протоколы и не логируя ключи/значения.
- `Renesans\Bindings\Events\EventServiceProvider` регистрирует PSR-14-совместимый диспетчер и
  слушателей/подписчиков из `events.*`; `Application` публикует lifecycle-события через
  `Psr\EventDispatcher\EventDispatcherInterface`.
- `HttpKernel` принимает `http.server`/`http.server_factory` (инстанс/сервис/фабрику) и полный
  набор `HttpServerOptions`/`ServerOptions`; `http.request_scope` позволяет подменить/отключить
  request scope. Внутренняя сборка сервера/конфигурации вынесена в `Application\Internal\*`,
  публичный API `HttpKernel` сохранён.
- Дисциплина слоёв: baseline `scripts/check-package-dependencies.php` пуст, единственный
  интеграционный слой — `renesans/application-bindings`; доменные пакеты не должны получать
  зависимости от `application`/`console`. `ClientIpRateLimitKeyResolver` перенесён в
  `Renesans\RateLimit\ClientIpRateLimitKeyResolver` (BC-алиас старого FQCN
  `Renesans\Security\ClientIpRateLimitKeyResolver` сохранён в `renesans/rate-limit`); адаптеры
  Runtime —
  `Renesans\Application\Runtime\HttpServerWorker`/`TcpServerWorker`; `Runtime` принимает
  `WorkerInterface` или callable `$workerAdapter` (4-й аргумент конструктора).
