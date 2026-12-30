# Server-Sent Events (SSE)

Пакет: [`renesans/http-core`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-core/README.md) (устанавливается метапакетом
[`renesans/http`](https://github.com/ivlev-dev/renesans/blob/main/packages/http/README.md)). Пространство имён: `Renesans\Http\Sse`.

SSE-ответ строится поверх потокового тела [`StreamingBody`](https://github.com/ivlev-dev/renesans/blob/main/packages/http/README.md#streamingbody):
сервер отдаёт `text/event-stream` чанками по мере генерации событий, не буферизуя весь ответ.
Работает в HTTP/1.1 (`Transfer-Encoding: chunked`) и в HTTP/2 (`DATA`-фреймы) с backpressure
транспорта. HTTP-сжатие к `text/event-stream` намеренно не применяется: `ResponseCompressor`
пропускает этот тип, чтобы не буферизовать префикс до `minSize` и сохранить инкрементальность.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Sse\SseEvent;
use Renesans\Http\Sse\SseResponse;
use Renesans\Http\Router;
use function Renesans\Coroutine\delay;

$router = new Router();

$router->get('/events', static function (ServerRequestInterface $request): ResponseInterface {
    $lastEventId = SseResponse::lastEventId($request);

    return SseResponse::fromRequest($request, static function () use ($lastEventId): \Generator {
        yield SseEvent::message('connected', event: 'open');

        for ($i = 1; $i <= 10; $i++) {
            delay(1.0);
            yield SseEvent::json(['counter' => $i], event: 'tick', id: (string) $i);
        }

        yield SseEvent::comment('stream finished');
    });
});
```

`SseResponse` выставляет заголовки по умолчанию: `Content-Type: text/event-stream`,
`Cache-Control: no-cache`, `X-Accel-Buffering: no`. Свои заголовки передаются вторым аргументом
и переопределяют дефолтные без учёта регистра имени. `SseResponse::fromRequest()` — та же
фабрика, принимающая запрос; `SseResponse::create()` — без запроса.

## SseEvent

```php
new SseEvent(
    data: 'hello',       // многострочный текст разбивается на несколько data:
    id: '42',            // id события (без управляющих символов)
    event: 'message',    // имя события
    retry: 3000,         // миллисекунды до переподключения
    comment: null,       // комментарий (строки : ...)
);

SseEvent::message('hello', event: 'update', id: '42', retry: 3000);
SseEvent::json(['ok' => true], event: 'update', id: '43'); // JSON без экранирования unicode/slashes
SseEvent::comment('keep-alive');                            // только комментарий
```

- `format(): string` возвращает кадр SSE с завершающей пустой строкой (`...\n\n`).
- `id` и `event` не допускают управляющих символов; `comment` допускает переводы строк
  (многострочный комментарий превращается в несколько строк `: ...`), но не другие управляющие
  символы (кроме табуляции).
- `retry` должен быть неотрицательным целым.
- `SseResponse::encode(iterable|callable $events): Generator` принимает `SseEvent` или уже
  отформатированные строки. Callable вызывается лениво; если значение одновременно iterable и
  callable (например, массив-пара), оно трактуется как iterable.

## Источники событий

`create()`/`fromRequest()`/`encode()` принимают:

- `iterable` (`array`, `Generator`, любой `Traversable`);
- `callable(): iterable` — ленивый источник, вызывается при первом чтении потока.

Если источник бросает исключение после начала ответа, заголовки и часть событий уже отправлены:
в HTTP/1.1 соединение закрывается без завершающего chunk, в HTTP/2 поток сбрасывается
(`RST_STREAM`), а соединение может продолжить обслуживать другие потоки. Клиент увидит разрыв
потока и выполнит переподключение.

## Last-Event-ID и переподключение

`SseResponse::lastEventId(ServerRequestInterface $request): ?string` возвращает значение
заголовка `Last-Event-ID` (обрезанное по краям) или `null`. Используйте его, чтобы продолжить
выдачу событий с места разрыва из вашего журнала/очереди событий.

## Ограничения

- SSE — это однонаправленный поток сервер → клиент; ответ занимает HTTP-соединение, пока
  генератор не завершится или клиент не отключится (в HTTP/2 потоки мультиплексируются, но
  лимиты `maxConcurrentStreams` действуют).
- Автоматического heartbeat/хранения истории событий нет: периодические `SseEvent::comment()`
  и буфер последних `id` добавляет приложение.
- WebTransport/HTTP-3 и WebTransport over HTTP/2 реализованы в
  [`renesans/quic`](https://github.com/ivlev-dev/renesans/blob/main/packages/quic/README.md) (draft-17 и draft-16 с capsules на одном
  extended CONNECT stream). Прикладной HTTP-сервер по-прежнему поддерживает TCP/TLS с
  HTTP/1.1 и HTTP/2; WebTransport over HTTP/2 подключается к `HttpServer` явным хуком
  `HttpServer::onWebTransport(callable $handler)`, который получает `Connection` и буфер
  после прочитанного preface (например для `Http2WebTransportServer::serve($connection,
  $initialData)`). Без хука поведение `HttpServer` не меняется; при установленном хуке все
  h2-соединения сервера уходят в обработчик (обычные PSR HTTP/2 одновременно не
  обслуживаются, HTTP/1.1 и h2c upgrade не затрагиваются).
