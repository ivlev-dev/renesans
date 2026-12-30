# HTTP-сервер, роутер, middleware, статика, сжатие и кэш

Пакет: [`renesans/http`](https://github.com/ivlev-dev/renesans/blob/main/packages/http/README.md) — метапакет совместимости, устанавливающий
[`renesans/http-core`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-core/README.md) (прикладной слой: Router, PSR-15
middleware, CORS, сжатие, response cache, статика, multipart, SSE, версионирование,
сериализация, ошибки, lifecycle-события, dev/maintenance) и
[`renesans/http-server`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-server/README.md) (`HttpServer`, `HttpServerOptions`,
HTTP/1.1 и HTTP/2, upgrade/push, `onWebTransport()`, `Server/*`). Оба пакета используют общий
namespace `Renesans\Http\` без дублирования классов, зависимость направлена
`http-server -> http-core`; тесты HTTP-слоя остаются в `packages/http/tests`. Транспорт —
[`renesans/server`](https://github.com/ivlev-dev/renesans/blob/main/packages/server/README.md), сообщения —
[`renesans/http-message`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-message/README.md), HTTP/2 —
[`renesans/http2`](https://github.com/ivlev-dev/renesans/blob/main/packages/http2/README.md). Клиент описан в
[`renesans/http-client`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-client/README.md) и ниже в разделе «HTTP-клиент».

## Минимальный сервер

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

$server = new HttpServer('127.0.0.1:8080');

$router = new Router();
$router->get('/health', static fn (): ResponseInterface => new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"status":"ok"}',
));
$router->get('/users/{id:\d+}', static function (ServerRequestInterface $request): ResponseInterface {
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => $request->getAttribute('id'),
    ], JSON_THROW_ON_ERROR));
});

$server->setHandler($router);
$server->start();

async(static function () use ($server): void {
    delay(30.0);
    $server->stop(1.0);
});

Loop::run();
Loop::reset();
```

`Router` поддерживает `get/post/put/patch/delete/options/head/any`, параметры `{name}` и
`{name:regex}`, атрибуты `id`, `_route_params`, `_route`, ответ `405` с `Allow` и fallback на `GET`
для `HEAD`. Путь запроса нормализуется до матчинга: `rawurldecode` до сегментов (поэтому `%2F`
трактуется как разделитель `/`), сегменты `.`/`..` схлопываются и не попадают в параметры;
кэш method-индексов строится только для стандартных allowlist-методов и явно
зарегистрированных маршрутов, а неизвестный метод не создаёт новую запись кэша (fallback на
`*`-индекс).

Внутри handler'а/middleware и корутин сервера `Loop::get()` возвращает цикл именно этого
`HttpServer` (сервер исполняет pipeline внутри `Loop::scoped()`); для независимых сценариев в
одном процессе создавайте `new EventLoop()` и оборачивайте запуск в `Loop::scoped($loop, fn () =>
...)`. `Loop::set()`/`Loop::reset()` управляют только процессным fallback-циклом. HTTP-тесты
(включая HTTP/2, TLS/ALPN, upgrade, slowloris) находятся в `packages/http/tests`; для тестов
router/middleware без сокета достаточно `renesans/http-core`.

## Middleware (PSR-15)

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\HttpServer;

$server->use(static function (
    ServerRequestInterface $request,
    RequestHandlerInterface $next,
): ResponseInterface {
    $started = microtime(true);
    $response = $next->handle($request->withAttribute('started', $started));

    return $response->withHeader('X-Response-Time', sprintf('%.3fms', (microtime(true) - $started) * 1000));
});

$server->setErrorHandler(static function (Throwable $error, ?ServerRequestInterface $request): ResponseInterface {
    return new \Renesans\Http\Message\Response(
        500,
        ['Content-Type' => 'application/json'],
        json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR),
    );
});
```

Порядок вызова: внешний middleware — зарегистрированный первым. Middleware и handler могут
возвращать `Future<ResponseInterface>` и использовать корутины.

## Статика и precompressed-сайдкары

```php
<?php

declare(strict_types=1);

use Renesans\Http\StaticFileHandler;
use Renesans\Http\StaticFileHandlerOptions;

$static = new StaticFileHandler(
    __DIR__ . '/public',
    $router,
    'index.html',
    new StaticFileHandlerOptions(
        maxAge: 31536000,
        immutable: true,
        staleWhileRevalidate: 60,
        servePrecompressed: true,
    ),
);

$server->setHandler($static);
```

`StaticFileHandler` обслуживает `GET`/`HEAD`, отдаёт `ETag`, `Last-Modified`, `Range`, условные
запросы `304`, защищается от path traversal, автоматически выбирает файлы `.br`, `.zst`, `.gz`,
если они не старше исходного файла, и по умолчанию добавляет `X-Content-Type-Options: nosniff`
(opt-out `StaticFileHandlerOptions(nosniff: false)`).

Лимит размера одного поля `multipart/form-data` задаётся `HttpServerOptions::maxMultipartFieldBytes`
(по умолчанию 1 MiB, `1048576`); превышение даёт `413` (`MultipartLimitExceededException`).
Для HTTP/2-запросов действует тот же лимит.

## Сжатие ответов

```php
<?php

declare(strict_types=1);

use Renesans\Http\Compression\CompressionOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;

$server = new HttpServer(
    '127.0.0.1:8080',
    options: new HttpServerOptions(
        compression: new CompressionOptions(
            algorithms: ['br', 'zstd', 'gzip'],
            minSize: 1024,
            addVary: true,
            weakEtag: true,
        ),
    ),
);
```

Сжатие включено по умолчанию (`zstd`, `br`, `gzip`, `deflate`), согласуется по `Accept-Encoding` с
`q`-значениями, не трогает `HEAD`/`1xx`/`204`/`205`/`206`/`304`, ответы с `Content-Encoding`,
`Content-Range`, `no-transform` и маленькие тела. Отключение: `new CompressionOptions(enabled: false)`.

## In-memory кэш ответов

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Cache\ResponseCacheMiddleware;
use Renesans\Http\Cache\ResponseCacheOptions;
use Renesans\Http\Message\Response;

$cache = new ResponseCacheMiddleware(new ResponseCacheOptions(
    defaultTtl: 30,
    maxEntries: 500,
    maxBodyBytes: 512 * 1024,
    bypassWithAuthorization: true,
    bypassWithCookie: true,
));

$server->use($cache);

$server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
    return new Response(
        200,
        ['Content-Type' => 'application/json', 'Cache-Control' => 'public, max-age=30'],
        json_encode(['path' => $request->getUri()->getPath()], JSON_THROW_ON_ERROR),
    );
});

$stats = $cache->getStats();
$cache->invalidate('/health');
```

`ResponseCacheMiddleware` ставится первым (внешним слоем), понимает `Vary`, `Cache-Control`, TTL,
добавляет `X-Cache: HIT/MISS/BYPASS` и хранит несжатые тела (сжатие происходит позже, в сериализаторе).
По умолчанию `requireExplicitCacheability: true`: ответ без явного `public`, `max-age` или
`s-maxage` в `Cache-Control` не кешируется (BC-изменение — раньше кешировался по `defaultTtl`);
для прежнего поведения задайте `requireExplicitCacheability: false`.

## Потоковые ответы и Server Push

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\PushRequest;
use Renesans\Http\StreamingBody;
use function Renesans\Coroutine\delay;

$server->setHandler(static function (): ResponseInterface {
    $body = new StreamingBody(static function (): Generator {
        for ($i = 1; $i <= 3; $i++) {
            yield "chunk {$i}\n";
            delay(0.1);
        }
    });

    return new Response(200, ['Content-Type' => 'text/plain'], $body);
});

$server->setPushHandler(static function (ServerRequestInterface $request): iterable {
    if ($request->getUri()->getPath() !== '/index') {
        return [];
    }

    return [
        new PushRequest('/style.css?v=1', 'GET', ['X-Push' => 'yes']),
        new PushRequest('/script.js'),
    ];
});
```

Для однонаправленных событий сервер → клиент используйте готовый слой
[Server-Sent Events](sse.md) (`Renesans\Http\Sse\SseEvent`/`SseResponse`) поверх `StreamingBody`.

## TLS, ALPN и HTTP/2

```php
<?php

declare(strict_types=1);

use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;

$server = new HttpServer(
    '127.0.0.1:8443',
    new ServerOptions(
        tls: new TlsOptions(
            localCert: __DIR__ . '/cert.pem',
            localKey: __DIR__ . '/key.pem',
            alpnProtocols: ['h2', 'http/1.1'],
        ),
    ),
    options: new HttpServerOptions(http2Enabled: true),
);

$server->setHandler(static fn (): Response => new Response(200, ['Content-Type' => 'text/plain'], 'Hello'));
$server->reloadTlsCertificates();
```

HTTP/2 работает через ALPN `h2` поверх TLS, h2c prior knowledge и `Upgrade: h2c`. Поддерживаются
мультиплексирование, flow control, `SETTINGS`/`PING`/`GOAWAY`/`RST_STREAM`, server push через
`setPushHandler()` и те же middleware/router/streaming, что и в HTTP/1.1. Входящие заголовки
HTTP/2 валидируются по RFC 9113: connection-specific заголовки (`connection`, `keep-alive`,
`proxy-connection`, `transfer-encoding`, `upgrade`) отклоняются, `te` допускается только со
значением `trailers`, `content-length` проверяется на нечисловые/конфликтующие/переполняющие
значения и на несоответствие фактическому телу DATA (`PROTOCOL_ERROR`), pseudo-заголовки в
обычных заголовках запрещены. Общий connection-слой
(`Renesans\Http2\Connection\*`) используется HTTP/2-сервером, HTTP/2-клиентом и
WebTransport over HTTP/2; `HttpServer::onWebTransport()` передаёт h2-соединения во внешний
WebTransport-обработчик (см. [`quic.md`](quic.md)). Опциональный PSR-3 `LoggerInterface`
передаётся в `HttpServer` конструктором или `setLogger()`/`getLogger()`; ошибки HTTP/2-соединений
и потоков логируются, а не проглатываются молча.

HTTP/1.1-транспорт закрывает smuggling-векторы: `Transfer-Encoding` в `HTTP/1.0` отклоняется
`400`, комбинация `Transfer-Encoding` + `Content-Length` отклоняется, `Content-Length` ответа
сверяется с фактическим телом (при расхождении убирается и переходит на chunked/close), а при
переходе на chunked заголовок `Content-Length` удаляется.

## Производительность горячего пути

- `Router` индексирует динамические маршруты по первому сегменту (11.1→5.1 µs), сохраняя
  линейный fallback для малых таблиц;
- `CorsMiddleware` кэширует решения preflight (10.6→5.0 µs);
- HTTP/2 HPACK использует ограниченный кэш и нативную таблицу Huffman (повторные декодирования
  81.9→0.43 µs, уникальные 576B 82.3→44.9 µs);
- сессии переиспользуют время запроса и `writeAt`/`readAt` (~6–8%), загрузки non-seekable
  потоков буферизуются в памяти при небольшом размере (59.6→30.1 µs), `TimerQueue` меньше
  аллоцирует (−4 MB peak);
- `SecurityHeadersMiddleware` кэширует разбор CSP (5.13→0.72 µs), а `ResponseCacheMiddleware`
  хранит несжатые тела и отдаёт готовые заголовки.

## Лимиты и таймауты

`HttpServerOptions`: `maxRequestLineBytes` (8192), `maxHeaderBytes` (65536), `maxHeaderCount` (100),
`maxBodyBytes` (16 MiB), `keepAliveTimeout` (30.0), `readChunkSize` (8192), `includeDateHeader` (true),
`http2Enabled` (true), `http2MaxConcurrentStreams` (100), `http2MaxFrameSize` (16384),
`http2InitialWindowSize` (65535), `compression` (`new CompressionOptions()`),
`requestHeaderTimeout` (10.0), `requestBodyTimeout` (30.0), `maxLeadingEmptyLines` (8),
`maxMultipartFieldBytes` (1048576 = 1 MiB, `413` при превышении поля). Неверные
значения отклоняются `InvalidArgumentException`. Дополнительно `RequestScopeInterface` задаёт границу
scope на каждый запрос/HTTP/2-поток (`setRequestScope()`); в `HttpKernel` по умолчанию используется
`ContainerRequestScope` с `Container::withScope()`.

## HTTP-клиент

```php
<?php

declare(strict_types=1);

use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;

$client = new HttpClient(new HttpClientOptions(
    connectTimeout: 2.0,
    requestTimeout: 10.0,
    http2: true,
    h2cUpgrade: true,
    verifyPeer: true,
    verifyPeerName: true,
));

$response = $client->sendRequest(new Request(
    'POST',
    'http://127.0.0.1:8080/data',
    ['Content-Type' => 'application/json'],
    '{"name":"demo"}',
));

echo $response->getStatusCode() . ' HTTP/' . $response->getProtocolVersion() . "\n";
echo (string) $response->getBody() . "\n";
$client->close();
```

Клиент поддерживает пул keep-alive, редиректы, gzip/deflate/br/zstd, h2c, ALPN `h2`, server push
(`http2Push` + `setPushHandler()`), потоковые запросы/ответы и PSR-18-исключения. Вне корутины он
сам прокручивает event loop. TLS-клиент задаёт floor TLS 1.2+ (`TLSv1.2 | TLSv1.3`, без
даунгрейда). Ответы с одновременно `Transfer-Encoding` и `Content-Length` отклоняются
`ProtocolException` (HTTP/1.1 и HTTP/2 reader), без молчаливого выбора chunked. HTTP/2-клиент
запрещает connection-specific заголовки и `TE`, кроме `te: trailers`. Опция `addressFilter`
(`withAddressFilter()`) проверяет каждый разрешённый IP и пиннит TCP-connect на него (защита от
DNS rebinding для webhooks/SSRF), сохраняя `Host`/SNI. Подробности — в
[`packages/http-client/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-client/README.md).

## Прикладной HTTP API и связанные возможности

- Роутер: группы/префиксы, именованные маршруты и генерация URL, per-route middleware,
  контроллеры, резолв аргументов/DTO/валидация, content negotiation, Problem Details,
  CORS, `multipart/form-data`, версионирование/депрекации, upgrade через middleware — в
  [`http-api.md`](http-api.md).
- Страницы ошибок dev/production, профайлер запросов/debug toolbar, maintenance mode — в
  [`dev-tools.md`](dev-tools.md).
- Runtime-валидация запросов/ответов по OpenAPI 3.1 — в [`openapi.md`](openapi.md).
- **Таймауты/защита от slowloris:** по умолчанию `readTimeout=15s`, `writeTimeout=30s`,
  `idleTimeout=60s` (`ServerOptions`), `keepAliveTimeout=30s`, `requestHeaderTimeout=10s`,
  `requestBodyTimeout=30s`, `maxLeadingEmptyLines=8` (`HttpServerOptions`). Абсолютный deadline
  распространяется на request line, заголовки, тело, chunked-размеры, trailers и дренаж; при
  незавершённом теле после ответа keep-alive-соединение закрывается. Явный `0.0` в `Connection`/
  `ConnectionReader` отключает таймаут, `null` — использует серверный дефолт.
  `ServerOptions::allowInfiniteTimeouts` (по умолчанию `false`) требуется только для явного
  отключения всех read/write/idle-таймаутов; при превышении лимита буфера чтения соединение
  закрывается с `LimitExceededException`; при `EMFILE`/`ENFILE` и прочих ошибках accept
  применяется экспоненциальный backoff (метрики `TcpServer::getAcceptFailureCount()`/
  `getConsecutiveAcceptFailures()`/`getAcceptBackoffCount()` и обработчик `setAcceptErrorHandler()`).
- **Backpressure HTTP/2:** `WINDOW_UPDATE` отправляется по мере потребления тела приложением
  (connection/stream watermark, объединение обновлений), `FrameParser` инкрементальный (без
  повторного сканирования фрагментов), есть frame/header timeouts и лимит CONTINUATION.
- **Upgrade и middleware:** WebSocket/HTTP Upgrade проходит через глобальные PSR-15 middleware
  (`use()`), может быть отклонён до `101`; новый контракт — `UpgradeHandlerInterface` +
  `UpgradeContext::afterUpgrade()`, legacy `onUpgrade(callable)` сохранён.
- **Request scope и события:** каждый HTTP/1 keep-alive запрос, каждый HTTP/2 stream и
  upgrade-handshake выполняются в `Container::withScope()`; lifecycle-события
  `RequestReceived`/`RequestHandled`/`RequestFailed` публикуются для обычных запросов (не для
  upgrade), ошибки проходят через `ErrorHandlingHandler` внутри pipeline.
- **Лимиты:** `maxBodyBytes` (16 MiB по умолчанию), `maxHeaderBytes`, `maxHeaderCount`,
  `maxChunkSize`, `maxConnections`, `http2MaxConcurrentStreams`, `http2MaxFrameSize` и др. в
  `HttpServerOptions`/`ServerOptions`; полный набор пробрасывается через `HttpKernel`.
