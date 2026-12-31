# renesans/http-server

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Корутиновый HTTP/1.1 и HTTP/2-сервер для Renesans: приём соединений, разбор запросов, сериализация ответов, keep-alive/pipelining, HTTP/2 (ALPN `h2`, h2c prior knowledge и `Upgrade: h2c`), Server Push, upgrade-handshake (WebSocket и произвольные протоколы), TLS/ALPN и graceful shutdown.

Пакет зависит от [`renesans/http-core`](../http-core/README.md) и предоставляет транспортный слой поверх `renesans/server`, `renesans/event-loop` и `renesans/http2`. Обратной зависимости нет. Метапакет [`renesans/http`](../http/README.md) устанавливает оба пакета и сохраняет прежний публичный API.

Пространство имён: `Renesans\Http` (общий с `renesans/http-core`, классы не пересекаются).

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/http-server":"0.1.0","renesans/http":"0.1.0"}}}'
composer require renesans/http-server:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Для полного набора, как раньше, подключите метапакет из того же path-репозитория:

```bash
composer require renesans/http:^0.1.0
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

## Безопасность протокола и логирование

- `HttpServerOptions::maxMultipartFieldBytes` (по умолчанию `1048576` = 1 MiB) ограничивает размер
  одного не-file поля `multipart/form-data` в HTTP/1.1 и HTTP/2; превышение даёт `413`
  (`MultipartLimitExceededException`). `0` снимает отдельный лимит поля (остаётся `maxBodyBytes`).
- HTTP/1.x: `Transfer-Encoding` в `HTTP/1.0` и сочетание `Transfer-Encoding` + `Content-Length`
  отклоняются `400`; `Content-Length` ответа сверяется с фактическим телом, при расхождении
  убирается и ответ переходит на chunked (HTTP/1.1) или close-delimited (HTTP/1.0); при
  chunked-ответе заголовок `Content-Length` удаляется.
- HTTP/2: `Http2RequestValidator` запрещает connection-specific заголовки
  (`connection`, `keep-alive`, `proxy-connection`, `transfer-encoding`, `upgrade`), допускает `te`
  только со значением `trailers`, валидирует `content-length` (число, отсутствие конфликтов и
  переполнения, совпадение с длиной DATA) и pseudo-заголовки в обычных позициях.
- `HttpServer` принимает опциональный PSR-3 `LoggerInterface` в конструкторе и через
  `setLogger()`/`getLogger()`; ошибки HTTP/2-соединений, потоков и send/credit-ошибки пишутся
  в логгер.

## Обратная совместимость

- Namespace `Renesans\Http\...` и все публичные FQCN (`HttpServer`, `HttpServerOptions`, `UpgradeContext`, `UpgradeHandlerInterface`, `PushRequest`) сохранены.
- Классы `http-core` доступны через зависимость `renesans/http-server -> renesans/http-core`; установка `renesans/http` даёт оба пакета.
- Пакеты делят PSR-4 префикс `Renesans\Http\`, но не содержат одноимённых классов; Composer генерирует для префикса два каталога.

## Тесты

HTTP-тесты (включая HTTP/2, TLS/ALPN, upgrade, slowloris, stress) лежат в метапакете: `packages/http/tests`.

```bash
./vendor/bin/phpunit packages/http/tests
```
