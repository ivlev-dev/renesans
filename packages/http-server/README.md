# renesans/http-server

Корутиновый HTTP/1.1 и HTTP/2-сервер для Renesans: приём соединений, разбор запросов, сериализация ответов, keep-alive/pipelining, HTTP/2 (ALPN `h2`, h2c prior knowledge и `Upgrade: h2c`), Server Push, upgrade-handshake (WebSocket и произвольные протоколы), TLS/ALPN и graceful shutdown.

Пакет зависит от [`renesans/http-core`](../http-core/README.md) и предоставляет транспортный слой поверх `renesans/server`, `renesans/event-loop` и `renesans/http2`. Обратной зависимости нет. Метапакет [`renesans/http`](../http/README.md) устанавливает оба пакета и сохраняет прежний публичный API.

Пространство имён: `Renesans\Http` (общий с `renesans/http-core`, классы не пересекаются).

## Установка

```bash
composer require renesans/http-server
```

Для полного набора, как раньше:

```bash
composer require renesans/http
```

## Зависимости

- `renesans/http-core` — router, middleware, compression, errors, events, dev-renderer и др.;
- `renesans/http-message` — PSR-7 сообщения;
- `renesans/server` — `TcpServer`, `Connection`, `ServerOptions`, `TlsOptions`;
- `renesans/event-loop`, `renesans/coroutine` — цикл событий и корутины;
- `renesans/http2` — фреймы, HPACK, settings, preface;
- `psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `psr/event-dispatcher`.

## Состав

| Классы | Назначение |
|---|---|
| `Renesans\Http\HttpServer` | Публичный HTTP/1.1 + HTTP/2-сервер: `setHandler`, `use`, `setErrorHandler`, `setProblemDetails`, `setErrorDebug`, `setErrorRenderer`, `setRequestScope`, `setPushHandler`/`onPush`, `onUpgrade`, `onWebTransport`, `start`, `serve`, `stop` |
| `Renesans\Http\HttpServerOptions` | Валидированные лимиты, таймауты, настройки HTTP/2 и сжатия (опции compression — из `http-core`) |
| `Renesans\Http\UpgradeContext`, `UpgradeHandlerInterface` | Контекст и контракт upgrade-handshake (использует `Renesans\Server\Connection`) |
| `Renesans\Http\PushRequest` | Описание ресурса для HTTP/2 Server Push |
| `Renesans\Http\Internal\ConnectionReader`, `Http1BodyStream`, `HttpRequestParser`, `ResponseSerializer` | HTTP/1.1-транспорт, чтение тел, парсинг запроса, запись ответа |
| `Renesans\Http\Internal\Http2*` | Серверная реализация HTTP/2: соединение, потоки, реестр, HPACK-сборка заголовков, push manager, request builder, response sender, frame writer, body stream |
| `Renesans\Http\Internal\Server\*` | Диспетчеризация соединений и запросов, preface detector, h2c negotiator, HTTP/2 runner, pipeline, lifecycle events, request scope, upgrade registry/processor, error response factory |

## Пример

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;

$server = new HttpServer(
    '127.0.0.1:8080',
    options: new HttpServerOptions(http2Enabled: true, keepAliveTimeout: 15.0),
);

$router = new Router();
$router->get('/', static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'Hello'));

$server->setHandler($router);
$server->start();
```

## Обратная совместимость

- Namespace `Renesans\Http\...` и все публичные FQCN (`HttpServer`, `HttpServerOptions`, `UpgradeContext`, `UpgradeHandlerInterface`, `PushRequest`) сохранены.
- Классы `http-core` доступны через зависимость `renesans/http-server -> renesans/http-core`; установка `renesans/http` даёт оба пакета.
- Пакеты делят PSR-4 префикс `Renesans\Http\`, но не содержат одноимённых классов; Composer генерирует для префикса два каталога.

## Тесты

HTTP-тесты (включая HTTP/2, TLS/ALPN, upgrade, slowloris, stress) лежат в метапакете: `packages/http/tests`.

```bash
./vendor/bin/phpunit packages/http/tests
```
