# Application, DI и конфигурация

Пакеты: [`renesans/application`](../../packages/application/README.md),
[`renesans/di`](../../packages/di/README.md),
[`renesans/config`](../../packages/config/README.md),
[`renesans/console`](../../packages/console/README.md).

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
`http.options` (опции `HttpServerOptions`), `http.shutdown_timeout`. `ConsoleKernel` добавляет
команды из `console.commands` (экземпляры, классы или id сервисов) и встроенные `list`/`help`.
