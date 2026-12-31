# renesans/application

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Каркас приложения: загрузка `.env` и конфигурации, DI-контейнер, сервис-провайдеры, жизненный цикл `boot`/`shutdown` и HTTP-kernel с graceful shutdown по сигналам.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/application":"0.1.0"}}}'
composer require renesans/application:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Application\AbstractServiceProvider;
use Renesans\Application\Application;
use Renesans\Application\HttpKernel;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Http\Message\Response;

final class AppServiceProvider extends AbstractServiceProvider
{
    public function register(Application $app): void
    {
        $app->getContainer()->value('app.name', $app->config('app.name', 'renesans'));
    }
}

$app = new Application(
    __DIR__,
    new Config([
        'app' => ['env' => 'development', 'providers' => [AppServiceProvider::class]],
        'http' => [
            'address' => '127.0.0.1:8080',
            'handler' => static fn ($request) => new Response(200, ['Content-Type' => 'text/plain'], 'OK'),
            'middleware' => [],
            'options' => ['keep_alive_timeout' => 10.0],
        ],
    ]),
    new Env(),
);

$app->onShutdown(static function (): void {
    echo "shutdown\n";
});

(new HttpKernel($app))->run();
```

## Application

[`Application`](src/Application.php) реализует PSR-11 (`get()`/`has()` делегируют контейнеру).

Конструктор: `__construct(string $basePath, ?Config $config = null, ?Env $env = null, ?Container $container = null, ?EventLoop $loop = null)`. `Application::create($basePath)` — фабрика с умолчаниями.

Что происходит в конструкторе:

1. `basePath` нормализуется (убирается завершающий разделитель); `basePath($path = '')` склеивает путь.
2. Окружение: `Env::fromGlobals()`, затем `.env` из `basePath` подмешивается **без перезаписи** существующих переменных.
3. Конфигурация: если `Config` не передана, загружается `config/*.php` из `basePath` (или пустая `Config`, если каталога нет). Файлы получают `?Env $env`.
4. В `Container` (переданный или новый) регистрируются значения `Application::class`, `Config::class`, `Env::class`, `Container::class`, `EventLoop::class` и псевдоним `Psr\Container\ContainerInterface` → `Container::class`.

Методы:

- `getContainer(): Container`, `getConfig(): Config`, `getEnv(): Env`, `getLoop(): EventLoop`.
- `config(string $key, mixed $default = null)` и `env(string $name, ?string $default = null)`.
- `environment()`: `APP_ENV` из окружения, затем `config('app.env')`, по умолчанию `production`; хелперы `isProduction()`, `isDevelopment()`, `isTesting()`.
- `register(ServiceProviderInterface|string $provider): self` — провайдер или идентификатор/класс, резолвящийся через контейнер; дубликаты по классу игнорируются; после `boot()` регистрация запрещена (`ApplicationException`).
- `registerConfiguredProviders()` — читает `app.providers` (массив имён классов, id сервисов или экземпляров провайдеров).
- `boot()` — идемпотентен: сначала регистрирует configured-провайдеров, затем вызывает `register()` у всех провайдеров, затем `boot()` у всех. Если `boot()` падает, приложение не считается загруженным.
- `providers(): array`, `isBooted()`, `isShutdown()`, `onShutdown(callable)`.
- `shutdown()` — идемпотентен: вызывает shutdown-колбэки в обратном порядке регистрации, затем `Container::close()`; выполняет все шаги даже при ошибках и пробрасывает первую из них.

[`ServiceProviderInterface`](src/ServiceProviderInterface.php) требует `register(Application $app): void` и `boot(Application $app): void`; [`AbstractServiceProvider`](src/AbstractServiceProvider.php) даёт пустые реализации по умолчанию.

## События жизненного цикла

Application публикует lifecycle-события через `Psr\EventDispatcher\EventDispatcherInterface`, если он зарегистрирован в контейнере (например, [`EventServiceProvider`](../events/README.md) из `renesans/events`, либо явный `value`/алиас `Psr\EventDispatcher\EventDispatcherInterface`, `Renesans\Events\EventDispatcherInterface` или `Renesans\Events\EventDispatcher`). Если диспетчер не зарегистрирован — все публикации no-op, приложение работает как раньше.

Классы в `Renesans\Application\Events` (наследуют `ApplicationEvent`, реализуют PSR `StoppableEventInterface`; доступны `getApplication()`, `name()`, `isPropagationStopped()`, `stopPropagation()`):

| Событие | `name()` | Когда публикуется |
|---------|----------|-------------------|
| `ApplicationBooting` | `application.booting` | После `register()` всех провайдеров, перед их `boot()` |
| `ApplicationBooted` | `application.booted` | После успешного `boot()` всех провайдеров; `isBooted() === true` |
| `ApplicationShuttingDown` | `application.shutting_down` | В начале `shutdown()`; `isShutdown() === true` |
| `ApplicationShutdown` | `application.shutdown` | После shutdown-колбэков и `Container::close()` |

События — обычные объекты (не `NamedEvent`), поэтому подписка выполняется по классу/интерфейсу:

```php
use Renesans\Application\Events\ApplicationBooted;
use Renesans\Application\Application;

$dispatcher->listen(ApplicationBooted::class, static function (ApplicationBooted $event): void {
    $app = $event->getApplication();
    $app->getContainer()->get('metrics')->flush();
});
```

С `EventServiceProvider` то же можно описать в конфиге `events.listeners` с ключом-классом события (`ApplicationBooted::class => …`). При ошибке провайдера `ApplicationBooted` не публикуется. Ошибка слушателя `ApplicationBooting`/`ApplicationBooted` пробрасывается из `boot()`; ошибки слушателей при shutdown собираются, но не прерывают shutdown-колбэки, закрытие контейнера и `ApplicationShutdown`, затем пробрасывается первая ошибка (как и для shutdown-колбэков). Повторные `boot()`/`shutdown()` событий не дублируют.

`HttpKernel` при конфигурации сервера передаёт зарегистрированный в контейнере диспетчер в `HttpServer::setEventDispatcher()`, поэтому HTTP-события (`RequestReceived`, `RequestHandled`, `RequestFailed` из `renesans/http`) публикуются автоматически для HTTP/1 и HTTP/2.

## HttpKernel

[`HttpKernel`](src/HttpKernel.php) собирает `Renesans\Http\HttpServer` (пакет `renesans/http`) из секции `http.*`:

| Ключ | Описание |
|------|----------|
| `http.address` | Адрес `host:port`, по умолчанию `127.0.0.1:8080`. |
| `http.handler` | Обязателен: callable, объект `RequestHandlerInterface`, имя функции, класс или id сервиса. |
| `http.middleware` | Массив callable/`MiddlewareInterface`/имён классов/id сервисов (PSR-15). |
| `http.error_handler` | Необязательный callable/имя класса/id сервиса. |
| `http.problem_details` | Включать JSON Problem Details для ошибок, включая generic `500`; по умолчанию `true` (можно отключить `false` для legacy `text/plain` `500`). |
| `http.error_debug` | Добавлять `trace`/`exception` в Problem Details; по умолчанию берётся `app.debug` (`false`). |
| `http.body_mapper` | Опциональный body mapper для `Router` (объект/callable/класс/id сервиса, например `Renesans\Serializer\RequestMapper::class`). |
| `http.validator` | Опциональный validator для `Router` (объект/callable/класс/id сервиса, например `Renesans\Validation\Validator::class`). |
| `http.server` | Необязательно: экземпляр `HttpServer`, id сервиса/класс, возвращающий `HttpServer` или фабрику, либо callable-фабрика `function(string $address, ServerOptions $serverOptions, EventLoop $loop, HttpServerOptions $options): HttpServer` (параметры также автовайрятся контейнером). Alias: `http.server_factory`. Если не задано, используется явно зарегистрированный в контейнере `HttpServer::class`, иначе создаётся новый сервер. |
| `http.request_scope` | Необязательно: `RequestScopeInterface`, id сервиса или `false` для отключения. По умолчанию — `ContainerRequestScope`, вызывающий `Container::withScope()` для каждого HTTP-запроса/HTTP/2-потока. |
| `http.options` | Массив опций `HttpServerOptions` (или готовый экземпляр): `max_request_line_bytes`, `max_header_bytes`, `max_header_count`, `max_body_bytes`, `keep_alive_timeout`, `read_chunk_size`, `include_date_header`, `http2_enabled`, `http2_max_concurrent_streams`, `http2_max_frame_size`, `http2_initial_window_size`, `request_header_timeout`, `request_body_timeout`, `max_leading_empty_lines`, `compression`. `compression` — `CompressionOptions`, bool или массив (`enabled`, `algorithms`, `gzip_level`, `zstd_level`, `brotli_level`, `deflate_level`, `min_size`, `compressible_types`, `add_vary`, `weak_etag`). Неизвестный ключ, неверный тип или недопустимое значение — `ApplicationException`. |
| `http.server_options` | Массив опций `ServerOptions` (или готовый экземпляр): `backlog`, `max_connections`, `read_timeout`, `write_timeout`, `read_chunk_size`, `reuse_port`, `idle_timeout`, `tls`. `tls` — `TlsOptions`, `null` или массив (`local_cert`/`cert`, `local_key`/`key`, `passphrase`, `alpn_protocols`, `verify_peer`, `ciphers`, `handshake_timeout`, `allow_self_signed`, `verify_peer_name`, `minimum_tls_version`). |
| `http.shutdown_timeout` | Таймаут graceful shutdown по `SIGTERM`/`SIGINT`, по умолчанию `5.0`. |

Методы: `getHttpServer(): HttpServer`, `start()` (при необходимости бутит приложение и стартует сервер), `stop(?float $timeout = null)`, `isRunning()`, `run()`.

`run()` вызывает `start()`, при доступном `ext-pcntl` подписывается на `SIGTERM`/`SIGINT`, запускает event loop приложения, а в `finally` отменяет watcher, останавливает сервер при необходимости и вызывает `Application::shutdown()`. Ошибки настроек — `Renesans\Application\Exception\ApplicationException`.

Если `http.handler` — `Renesans\Http\Router`, `HttpKernel` подключает к нему резолвер сервисов из DI-контейнера (`ContainerServiceResolver`: для аргументов — только явно зарегистрированные сервисы, чтобы DTO не подменялись автовайрингом; для контроллеров допускается автовайринг) и опциональные `http.body_mapper`/`http.validator`. Problem Details включаются по умолчанию (`http.problem_details = true`), debug-трассировка — по `http.error_debug ?? app.debug`.

`ContainerRequestScope` (`Renesans\Application\ContainerRequestScope`) связывает `RequestScopeInterface` с `Container::withScope()`: `Scoped`-сервисы изолированы между запросами keep-alive-соединения и HTTP/2-потоками и освобождаются после завершения запроса, в том числе при исключении.

## Интеграция

Вместе с пакетом используются [`renesans/config`](../config/README.md), [`renesans/di`](../di/README.md), [`renesans/event-loop`](../event-loop/README.md), [`renesans/http`](../http/README.md), [`renesans/http-message`](../http-message/README.md) и [`renesans/runtime`](../runtime/README.md) (адаптеры `HttpServerWorker`/`TcpServerWorker` в `Renesans\Application\Runtime`). Для lifecycle-событий нужен `psr/event-dispatcher` (и `renesans/events` для строковой интеграции диспетчера). `ext-pcntl` опционален (`suggest`): без него `HttpKernel::run()` работает без обработчиков сигналов. Провайдеры предметных пакетов, `ConsoleKernel` и консольные команды вынесены в [`renesans/application-bindings`](../application-bindings/README.md) и подключаются через `Application`/секции `app.providers`, `console.commands`.

## Внутреннее устройство HttpKernel

`HttpKernel` отвечает за жизненный цикл (запуск, сигналы, graceful shutdown) и делегирует настройку и сборку сервера внутренним классам из `Renesans\Application\Internal`: `HttpKernelConfigurator` применяет `http.*` (handler, middleware, error renderer, router, request scope, event dispatcher), `HttpServerOptionsFactory` валидирует и собирает `HttpServerOptions`/`ServerOptions`/`TlsOptions`, `HttpServerFactory` выбирает/создаёт `HttpServer` и вызывает фабрики с автовайрингом. Публичный API `HttpKernel` и формат ошибок конфигурации сохранены.

## Тесты

```bash
make test ARGS="--testsuite=Application"
docker compose exec -T php ./vendor/bin/phpunit packages/application/tests
```
