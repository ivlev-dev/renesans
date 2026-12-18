# renesans/application

Каркас приложения: загрузка `.env` и конфигурации, DI-контейнер, сервис-провайдеры, жизненный цикл `boot`/`shutdown` и HTTP-kernel с graceful shutdown по сигналам.

## Установка

```bash
composer require renesans/application
```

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

## HttpKernel

[`HttpKernel`](src/HttpKernel.php) собирает `Renesans\Http\HttpServer` (пакет `renesans/http`) из секции `http.*`:

| Ключ | Описание |
|------|----------|
| `http.address` | Адрес `host:port`, по умолчанию `127.0.0.1:8080`. |
| `http.handler` | Обязателен: callable, объект `RequestHandlerInterface`, имя функции, класс или id сервиса. |
| `http.middleware` | Массив callable/`MiddlewareInterface`/имён классов/id сервисов (PSR-15). |
| `http.error_handler` | Необязательный callable/имя класса/id сервиса. |
| `http.options` | Опции `HttpServerOptions`: `max_request_line_bytes`, `max_header_bytes`, `max_header_count`, `max_body_bytes`, `keep_alive_timeout`, `read_chunk_size`, `include_date_header`. Неизвестный ключ или неверный тип — `ApplicationException`. |

Методы: `getHttpServer(): HttpServer`, `start()` (при необходимости бутит приложение и стартует сервер), `stop(?float $timeout = null)`, `isRunning()`, `run()`.

`run()` вызывает `start()`, подписывается на `SIGTERM`/`SIGINT`, запускает event loop приложения, а в `finally` отменяет watcher, останавливает сервер при необходимости и вызывает `Application::shutdown()`. Ошибки настроек — `Renesans\Application\Exception\ApplicationException`.

## Интеграция

Вместе с пакетом используются [`renesans/config`](../config/README.md), [`renesans/di`](../di/README.md), [`renesans/event-loop`](../event-loop/README.md), [`renesans/http`](../http/README.md) и [`renesans/http-message`](../http-message/README.md). Провайдеры `LoggerServiceProvider`, `CacheServiceProvider` и `ConsoleKernel` подключаются через `Application`/секции `app.providers`, `console.commands`.

## Тесты

```bash
make test ARGS="--testsuite=Application"
docker compose exec -T php ./vendor/bin/phpunit packages/application/tests
```
