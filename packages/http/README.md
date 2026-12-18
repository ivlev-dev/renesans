# renesans/http

Корутиновый HTTP/1.1 и HTTP/2-сервер для Renesans: PSR-15 middleware, роутер, статические файлы с кешированием и precompressed-сайдкарами, сжатие ответов (`gzip`/`deflate`/`zstd`/`br`), in-memory кеш ответов, WebSocket/произвольный `Upgrade`, потоковые запросы и ответы, HTTP/2 Server Push, TLS с ALPN (`h2`/`http/1.1`), h2c (prior knowledge и `Upgrade: h2c`).

Пространство имён: `Renesans\Http`.

## Установка

```bash
composer require renesans/http
```

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Http\StreamingBody;
use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

$loop = new EventLoop();
Loop::set($loop);

$server = new HttpServer(
    '127.0.0.1:8080',
    loop: $loop,
    options: new HttpServerOptions(
        keepAliveTimeout: 15.0,
        maxBodyBytes: 8 * 1024 * 1024,
        http2Enabled: true,
    ),
);

$server->use(static function (ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface {
    $response = $next->handle($request->withAttribute('started', microtime(true)));

    return $response->withHeader('X-Powered-By', 'Renesans');
});

$router = new Router();
$router->get('/', static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'Hello'));
$router->get('/users/{id:\d+}', static function (ServerRequestInterface $request): ResponseInterface {
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => $request->getAttribute('id'),
    ], JSON_THROW_ON_ERROR));
});
$router->get('/stream', static function (): ResponseInterface {
    $body = new StreamingBody(static function (): Generator {
        for ($i = 1; $i <= 3; $i++) {
            yield "chunk {$i}\n";
            delay(0.1);
        }
    });

    return new Response(200, ['Content-Type' => 'text/plain'], $body);
});

$server->setHandler($router);
$server->start();
echo $server->getAddress(), "\n";

async(static function () use ($server): void {
    delay(1.0);
    $server->stop(1.0);
});

$loop->run();
Loop::reset();
```

## Классы и API

### HttpServer

[`HttpServer`](src/HttpServer.php):

```text
new HttpServer(
    string $address = '127.0.0.1:0',
    ?ServerOptions $serverOptions = null,
    ?EventLoop $loop = null,
    ?HttpServerOptions $options = null,
)
```

- `setHandler(callable|RequestHandlerInterface $handler): self` — обработчик запросов. Callable получает `ServerRequestInterface` и может вернуть `ResponseInterface` или `Future<ResponseInterface>`; невалидный результат приводит к `500`.
- `use(MiddlewareInterface|callable $middleware): self` — добавляет PSR-15 middleware или callable `fn(ServerRequestInterface $request, RequestHandlerInterface $next)`. Middleware выполняются в порядке регистрации (первый зарегистрированный — внешний). Поддерживаются `Future` и короткое замыкание без вызова `$next`.
- `setErrorHandler(?callable $handler): self` — обработчик исключений `callable(Throwable $error, ?ServerRequestInterface $request): ResponseInterface|Future`. Возврат не-ответа или исключение внутри обработчика приводят к стандартному `500`.
- `setPushHandler(?callable $handler): self` и alias `onPush(?callable $handler): self` — обработчик HTTP/2 Server Push `callable(ServerRequestInterface $request): iterable<PushRequest>`. Получает основной клиентский HTTP/2-запрос и возвращает `iterable` объектов [`PushRequest`](#pushrequest-и-server-push); `null` очищает обработчик. Подробности в разделе [PushRequest и Server Push](#pushrequest-и-server-push).
- `onUpgrade(string $protocol, callable $handler): self` — регистрирует обработчик `Upgrade` для протокола (регистронезависимо, например `websocket`). Обработчик получает `UpgradeContext`.
- `start(): void` — биндит сокет и запускает accept-watcher (не включает event loop).
- `serve(): void` — `start()` при необходимости и запуск `EventLoop::run()`.
- `stop(?float $timeout = null): void` — graceful shutdown через `TcpServer`.
- `isRunning()`, `getAddress()`, `getHost()`, `getPort()`, `getConnectionCount()`, `getServer(): TcpServer`, `getOptions(): HttpServerOptions`.
- Если handler не задан, возвращается `404 Not Found`.

Сервер поддерживает HTTP/1.1 keep-alive, pipelining (ответы в порядке запросов), `Expect: 100-continue`, `Content-Length` и chunked-тела, абсолютную форму request-target, `OPTIONS *`, HTTP/1.0 (с keep-alive только по явному заголовку). Форма `application/x-www-form-urlencoded` разбирается в `getParsedBody()`, cookies — в `getCookieParams()`.

### HttpServerOptions

[`HttpServerOptions`](src/HttpServerOptions.php):

| Опция | По умолчанию | Описание |
|-------|--------------|----------|
| `maxRequestLineBytes` | `8192` | Максимум байт request line; превышение — `414`. |
| `maxHeaderBytes` | `65536` | Максимум суммарного размера заголовков (и `MAX_HEADER_LIST_SIZE` в HTTP/2); превышение — `431`/отказ потока. |
| `maxHeaderCount` | `100` | Максимум количества HTTP/1.1-заголовков; превышение — `431`. |
| `maxBodyBytes` | `16777216` | Максимум тела запроса; превышение по `Content-Length` или в chunked/HTTP/2 — `413`. `0` запрещает непустые тела. |
| `keepAliveTimeout` | `0.0` | Таймаут простоя keep-alive-соединения и ожидания первых данных при определении HTTP/2 preface, сек; `0.0` — без таймаута. |
| `readChunkSize` | `8192` | Размер порции чтения из сокета. |
| `includeDateHeader` | `true` | Автоматически добавлять `Date` к ответам, если его нет. |
| `http2Enabled` | `true` | Включает HTTP/2: ALPN `h2` поверх TLS, h2c prior knowledge и `Upgrade: h2c` на plain TCP. При `false` TLS-соединение с выбранным ALPN `h2` закрывается, а h2c preface обрабатывается как HTTP/1.1 и даёт `505`. |
| `http2MaxConcurrentStreams` | `100` | `SETTINGS_MAX_CONCURRENT_STREAMS`, которое объявляет сервер; лишние потоки отклоняются `REFUSED_STREAM`. |
| `http2MaxFrameSize` | `16384` | `SETTINGS_MAX_FRAME_SIZE` и максимальный принимаемый размер payload фрейма (диапазон `16384..16777215`). |
| `http2InitialWindowSize` | `65535` | `SETTINGS_INITIAL_WINDOW_SIZE` для приёма данных на поток (диапазон `0..2147483647`). |
| `compression` | `new CompressionOptions()` | Настройки сжатия ответов; сжатие включено по умолчанию, отключается через `new CompressionOptions(enabled: false)`. Подробнее — в разделе [Сжатие ответов](#сжатие-ответов). |

Некорректные значения (отрицательные лимиты, неконечные таймауты, выход за диапазоны) отклоняются `InvalidArgumentException`.

### Router

[`Router`](src/Router.php) реализует `RequestHandlerInterface`:

- `new Router(RequestHandlerInterface|callable|null $notFoundHandler = null)` — обработчик для несовпавших путей (по умолчанию `404`).
- `get/post/put/patch/delete/options/head/any(string $path, callable|RequestHandlerInterface $handler): self`, а также `addRoute(string $method, string $path, ...)`, где `ANY`/`*` соответствует любому методу.
- Параметры пути: `{name}` (сегмент без `/`) и `{name:regex}` — например `/users/{id:\d+}`, вложенные квантификаторы вроде `[A-Z]{2}\d{2}` поддерживаются. Значения декодируются `rawurldecode` и доступны как атрибуты запроса (`$request->getAttribute('id')`), плюс `_route_params` (массив) и `_route` (шаблон маршрута).
- Маршруты проверяются в порядке регистрации — побеждает первый совпавший. Совпадение путей строгое (trailing slash учитывается).
- `HEAD` использует явный `HEAD`/`ANY`-маршрут, иначе fallback на `GET`.
- При совпадении пути, но не метода возвращается `405` с заголовком `Allow`; для `GET` в `Allow` добавляется `HEAD`.
- Callable-обработчики могут возвращать `ResponseInterface` или `Future`.

### StaticFileHandler

[`StaticFileHandler`](src/StaticFileHandler.php) — раздача файлов из каталога:

```text
new StaticFileHandler(
    string $rootDirectory,
    ?RequestHandlerInterface $fallback = null,
    string $indexFile = 'index.html',
    ?StaticFileHandlerOptions $options = null,
)
```

- Обслуживает `GET` и `HEAD`; для остальных методов вызывает `fallback` или возвращает `405` с `Allow: GET, HEAD`.
- Каталог заменяется на `indexFile`, для файлов отдаются `Content-Type` (по расширению, иначе `application/octet-stream`), `Content-Length`, `Last-Modified`, `ETag`, `Accept-Ranges: bytes`, `Vary: Accept-Encoding` (если включено `varyAcceptEncoding`) и `Cache-Control` (по умолчанию `public, max-age=3600`).
- Поддерживает условные запросы `If-None-Match` (включая `*` и weak-теги) и `If-Modified-Since` (`304` с `ETag`, `Last-Modified`, `Cache-Control`, `Vary` и, для precompressed-варианта, `Content-Encoding`), а также одиночный `Range: bytes=...` (`206`, `Content-Range`; невалидный диапазон — `416`). Множественные диапазоны не поддерживаются и отдаются как полный файл. `Range` обслуживается только для identity-варианта: precompressed-сайдкар при наличии `Range` не выбирается.
- Автоматически отдаёт precompressed-сайдкары `<файл>.br`, `<файл>.zst`, `<файл>.gz` (с `Content-Encoding: br`/`zstd`/`gzip` и собственным `ETag`), если `Accept-Encoding` клиента их допускает и сайдкар не старше исходного файла; выбирается наиболее приоритетная по `Accept-Encoding` и `precompressedEncodings` кодировка. Если сайдкара нет, файл может сжиматься на лету штатным серверным сжатием.
- Защита от path traversal: `..`, обратные слэши, NUL, `//`, выход symlink за корень отклоняются (`404`); отсутствующий файл уходит в `fallback` или `404`. Ответы `404`, `405`, `416` получают `Cache-Control` из `errorCacheControl` (по умолчанию `no-store`).
- Тело файла читается потоково (`Stream`/`RangeStream`), без загрузки целиком в память.
- Типичное подключение: `$server->setHandler(new StaticFileHandler(__DIR__ . '/public', $router));` — статика отдаётся из каталога, остальное уходит в роутер.

#### StaticFileHandlerOptions

[`StaticFileHandlerOptions`](src/StaticFileHandlerOptions.php) — четвёртый опциональный параметр `StaticFileHandler`:

| Опция | По умолчанию | Описание |
|-------|--------------|----------|
| `maxAge` | `3600` | Значение `max-age` в `Cache-Control`, сек; не может быть отрицательным. |
| `public` | `true` | Добавлять директиву `public` (если не задан `private`). |
| `private` | `false` | Добавлять `private` вместо `public`. |
| `immutable` | `false` | Добавлять `immutable`. |
| `noCache` | `false` | `Cache-Control: no-cache` (имеет приоритет над `maxAge`/`public`/`private`; `noStore` важнее). |
| `noStore` | `false` | `Cache-Control: no-store`. |
| `staleWhileRevalidate` | `null` | Добавлять `stale-while-revalidate=<секунды>`, если задано. |
| `extraCacheControl` | `[]` | Дополнительные директивы `Cache-Control`; дубликаты по имени игнорируются. |
| `etag` | `true` | Отдавать `ETag` и участвовать в `If-None-Match`. |
| `lastModified` | `true` | Отдавать `Last-Modified` и участвовать в `If-Modified-Since`. |
| `conditionalRequests` | `true` | Включить обработку условных запросов (`304`). |
| `varyAcceptEncoding` | `true` | Добавлять `Vary: Accept-Encoding`. |
| `servePrecompressed` | `true` | Отдавать precompressed-сайдкары `.br`/`.zst`/`.gz`. |
| `precompressedEncodings` | `['br', 'zstd', 'gzip']` | Разрешённые и приоритетные кодировки сайдкаров; `deflate` не поддерживается. |
| `errorCacheControl` | `'no-store'` | Значение `Cache-Control` для `404`/`405`/`416`; пустая строка отключает заголовок. |

```php
<?php

declare(strict_types=1);

use Renesans\Http\StaticFileHandler;
use Renesans\Http\StaticFileHandlerOptions;

$static = new StaticFileHandler(
    __DIR__ . '/public',
    options: new StaticFileHandlerOptions(
        maxAge: 31536000,
        immutable: true,
        staleWhileRevalidate: 60,
        servePrecompressed: true,
    ),
);
```

### PushRequest и Server Push

[`PushRequest`](src/PushRequest.php) описывает ресурс, который сервер отправит клиенту через HTTP/2 `PUSH_PROMISE`:

```text
new PushRequest(
    string $path,
    string $method = 'GET',
    array $headers = [],
)
```

- `$path` начинается с `/` и не содержит управляющих символов, пробелов и `#`; иначе `InvalidArgumentException`.
- `$method` — только `GET` или `HEAD` (без учёта регистра, нормализуется к верхнему регистру); иначе `InvalidArgumentException`.
- `$headers` — `array<string, string|list<string>>`; имена приводятся к нижнему регистру и валидируются как HTTP-token, значения не могут содержать NUL/CR/LF; дубликаты имён объединяются в список. Невалидные имена/значения отклоняются `InvalidArgumentException`.
- Псевдозаголовки запроса (`:method`, `:scheme`, `:authority`, `:path`) формируются сервером: метод и путь из `PushRequest`, схема и authority — из основного запроса.

Серверный push включается через `setPushHandler()` (alias `onPush()`):

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\HttpServer;
use Renesans\Http\Message\Response;
use Renesans\Http\PushRequest;

/** @var HttpServer $server */
$server->setPushHandler(static function (ServerRequestInterface $request): iterable {
    if ($request->getUri()->getPath() !== '/index') {
        return [];
    }

    return [
        new PushRequest('/style.css?v=1', 'GET', ['X-Push' => 'yes']),
        new PushRequest('/script.js', 'GET'),
    ];
});

$server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
    $path = $request->getUri()->getPath();

    return new Response(200, ['Content-Type' => 'text/plain'], 'body:' . $path);
});
```

Поведение:

- Обработчик push вызывается только для основных клиентских HTTP/2-запросов (не для pushed-потоков) и не рекурсивно; для HTTP/1.1 не вызывается.
- Учитывается `SETTINGS_ENABLE_PUSH` клиента (в том числе изменения в `SETTINGS`): при `0` push-промисы не отправляются, а push-обработчик не вызывается.
- Для каждого `PushRequest` сервер выделяет чётный stream ID (`2`, `4`, ...), отправляет `PUSH_PROMISE` с флагом `END_HEADERS` и без `END_STREAM` (при больших блоках заголовков — с `CONTINUATION`) и затем обслуживает pushed-запрос обычным handler'ом и middleware с версией протокола `2.0`.
- Соблюдаются flow control и лимит `http2MaxConcurrentStreams`; `RST_STREAM` от клиента отменяет push, `GOAWAY` закрывает соединение по обычным правилам.
- Ошибка dispatch pushed-запроса (исключение handler'а/error handler'а) даёт pushed-ответ `500`; исключение или невалидный результат самого push-обработчика (в том числе элемент iterable, не являющийся `PushRequest`) безопасно игнорируются и не ломают основной запрос.
- Push работает как при h2c (prior knowledge и `Upgrade: h2c`), так и поверх TLS с ALPN `h2`.
- Сервер по-прежнему не принимает `PUSH_PROMISE` от клиента (ошибка `PROTOCOL_ERROR`) и объявляет в своих `SETTINGS` `ENABLE_PUSH=0`.

### MiddlewareDispatcher

[`MiddlewareDispatcher`](src/MiddlewareDispatcher.php) — самостоятельный PSR-15-конвейер: `new MiddlewareDispatcher($handler)`, `withMiddleware(...$middleware): self` (переданные middleware становятся внешними и выполняются первыми), `withAddedMiddleware($middleware): self` (добавляет в конец цепочки, ближе к handler). Методы `with*` возвращают новый экземпляр. `handle()` поддерживает callable-middleware/handler и `Future`.

### UpgradeContext и WebSocket

```php
use Renesans\Http\UpgradeContext;

$server->onUpgrade('websocket', static function (UpgradeContext $context): void {
    $key = $context->getRequest()->getHeaderLine('Sec-WebSocket-Key');
    $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));

    $context->accept(new Response(101, [
        'Upgrade' => 'websocket',
        'Connection' => 'Upgrade',
        'Sec-WebSocket-Accept' => $accept,
    ]));

    $connection = $context->getConnection();
    $data = $context->getBufferedData();
});
```

[`UpgradeContext`](src/UpgradeContext.php):

- `getRequest(): ServerRequestInterface`, `getConnection(): Connection`, `getBufferedData(): string` — байты, уже прочитанные после заголовков запроса (начало WebSocket-кадра и т.п.).
- `accept(ResponseInterface $response): void` — отправляет ответ `101`; повторный вызов бросает `LogicException`.
- `isAccepted(): bool` — был ли отправлен ответ.

Upgrade срабатывает только если в `Connection` есть токен `upgrade` и протокол из `Upgrade` зарегистрирован через `onUpgrade()`. Если обработчик не зарегистрирован, запрос идёт в обычный handler. Если обработчик бросил исключение, вызывается error handler; если `accept()` не вызывался, отправляется ответ ошибки, иначе соединение просто закрывается. Обработчик выполняется синхронно в корутине соединения и после его возврата сервер забирает соединение (для WebSocket-сервера это штатный сценарий).

### StreamingBody

[`StreamingBody`](src/StreamingBody.php) — обёртка `StreamInterface` для потоковой отдачи ответа без буферизации:

```text
new StreamingBody(StreamInterface|resource|callable|iterable $source)
```

Источник может быть:

- `StreamInterface` — делегирование напрямую;
- ресурс потока — чтение через `fread`;
- callable — вызывается лениво при первом чтении и может вернуть `StreamInterface`, ресурс, `Traversable`, строку, скалярное значение/Stringable, `null`/`false` (пустое тело);
- `iterable`/`Traversable` — поток строковых чанков (генератор, `Iterator`); чанки отдаются по мере итерации.

`StreamingBody` не seekable и не writable (если только это не делегат), `getSize()` возвращает `null` для генераторов/труб, `getMetadata()` сообщает `stream_type: streaming`. Любая ошибка чтения источника прерывает соединение, не завершая chunked-поток.

## Потоковые запросы и ответы

- Тело входящего запроса доступно как `StreamInterface` и читается инкрементально прямо в handler: `$chunk = $request->getBody()->read(8192)`. Чанки приходят по мере сети; для chunked-запросов trailers вычитываются при достижении конца тела. Если handler не дочитал тело, сервер вычитает остаток после отправки ответа (для keep-alive) или закрывает соединение.
- Потоковый ответ: верните `Response` с телом `StreamingBody` или любым `StreamInterface` с неизвестным размером (`getSize() === null`). В HTTP/1.1 такой ответ передаётся `Transfer-Encoding: chunked` (для HTTP/1.0 — raw-телом с закрытием соединения), в HTTP/2 — `DATA`-фреймами с учётом flow control.
- Небольшие ответы с известным размером (≤ 64 KiB) отправляются одним буфером с автоматическим `Content-Length`.
- Для `HEAD`, `204`, `304` тело не передаётся; для `HEAD` может сохраняться `Content-Length`. Если клиент оборвал поток, сервер закрывает соединение.
- В HTTP/2 запросы обрабатываются конкурентно: каждый поток исполняется в отдельной корутине, тело потока тоже потоковое (`read()` получает чанки до `END_STREAM`). Ответы идут `HEADERS`/`DATA`-фреймами с разбиением по `http2MaxFrameSize` и соблюдением окон flow control. Сервер шлёт `WINDOW_UPDATE` по мере вычитывания входящих данных.
- Потоковые ответы поддерживают серверное сжатие: `ResponseCompressor` оборачивает тело в `CompressedStream`, сжимая чанки инкрементально, и не отправляет `Content-Length`. Если поток завершился раньше `minSize` байт, сжатие не применяется.

## Сжатие ответов

Сервер сжимает ответы автоматически в сериализаторе (`ResponseCompressor::transform()` вызывается после middleware и handler'а, поэтому `HEAD` и статусы учитываются уже для готового ответа). Включается настройкой `HttpServerOptions::compression`, по умолчанию `new CompressionOptions()` — сжатие включено; отключить можно `new CompressionOptions(enabled: false)`.

Пространство имён: `Renesans\Http\Compression`. Классы:

- [`CompressionAlgorithm`](src/Compression/CompressionAlgorithm.php) — enum кодировок `gzip`, `deflate`, `zstd`, `br`; `fromToken()` понимает `x-gzip` как `gzip`, `token()` возвращает токен.
- [`CompressionOptions`](src/Compression/CompressionOptions.php) — параметры сжатия.
- [`AcceptEncoding`](src/Compression/AcceptEncoding.php) — разбор `Accept-Encoding` (q-значения, `*`, алиасы, приоритеты) и переговоры кодировки.
- [`CompressionEncoder`](src/Compression/CompressionEncoder.php) — потоковый кодировщик (`encode`/`finish`/`close`, `encodeAll`).
- [`CompressedStream`](src/Compression/CompressedStream.php) — `StreamInterface`-обёртка, сжимающая исходный поток на лету.
- [`ResponseCompressor`](src/Compression/ResponseCompressor.php) — выбор кодировки и преобразование ответа (`Content-Encoding`, `Vary`, ослабление `ETag`, пересчёт `Content-Length` и потоковая обёртка тела).

[`CompressionOptions`](src/Compression/CompressionOptions.php):

| Параметр | По умолчанию | Описание |
|----------|--------------|----------|
| `enabled` | `true` | Включает серверное сжатие ответов. |
| `algorithms` | `['zstd', 'br', 'gzip', 'deflate']` | Поддерживаемые кодировки в порядке приоритета сервера (при равных q-весах клиента выбирается более ранняя). |
| `gzipLevel` | `6` | Уровень gzip, `1..9`. |
| `deflateLevel` | `6` | Уровень deflate, `1..9`. |
| `zstdLevel` | `3` | Уровень zstd, `1..22`. |
| `brotliLevel` | `4` | Уровень brotli, `0..11`. |
| `minSize` | `1024` | Минимальный размер тела в байтах для сжатия (неотрицательный). |
| `compressibleTypes` | `text/*`, `application/json`, `application/*+json`, `application/javascript`, `application/x-javascript`, `application/xml`, `application/*+xml`, `application/xhtml+xml`, `application/wasm`, `application/x-www-form-urlencoded`, `image/svg+xml`, `font/ttf`, `font/otf` | MIME-шаблоны (с `*`), которые сжимаются; расширение проверяется по `Content-Type` без параметров. |
| `addVary` | `true` | Добавлять/дополнять `Vary: Accept-Encoding` у сжатого ответа (без дублирования, с учётом существующего `Vary`). |
| `weakEtag` | `true` | Ослаблять сильный `ETag` (`"..."` → `W/"..."`) при сжатии ответа. |

Некорректные уровни, отрицательный `minSize`, пустой или неизвестный список кодировок, дубликаты и невалидные MIME-шаблоны отклоняются `InvalidArgumentException`.

Поведение:

- Переговоры учитывают `Accept-Encoding` со значениями q (`gzip;q=0.5, br;q=1.0`), `*`, `x-gzip` и `q=0` (исключение кодировки); без заголовка или с `identity` ответ не сжимается. При равном q побеждает кодировка, раньше указанная в `algorithms`.
- Не сжимаются: `HEAD`, ответы `1xx`/`204`/`205`/`206`/`304`, уже имеющие `Content-Encoding`, ответы с `Content-Range`, с `Cache-Control: no-transform`, с не-сжимаемым или отсутствующим `Content-Type`, пустые тела и тела меньше `minSize`.
- Для ответов с известным размером до 64 KiB тело сжимается целиком, выставляются `Content-Encoding`, `Content-Length` сжатого тела (и `Transfer-Encoding` удаляется); для больших известных и потоковых тел тело оборачивается в `CompressedStream` с потоковым сжатием без `Content-Length`.
- У сжатого ответа обновляются `Content-Encoding`, `Content-Length` (для буферизованных), при необходимости `Vary: Accept-Encoding` и `ETag` (ослабляется).
- Работает для HTTP/1.1 (включая chunked-потоковые ответы) и HTTP/2, в том числе для `StreamingBody`.
- Для статики precompressed-сайдкары `.br`/`.zst`/`.gz` обрабатывает `StaticFileHandler` до сериализатора; уже сжатый ответ с `Content-Encoding` сервер повторно не сжимает. Если сайдкара нет, статика сжимается штатным серверным сжатием.

Пример настройки:

```php
<?php

declare(strict_types=1);

use Renesans\Http\Compression\CompressionOptions;
use Renesans\Http\HttpServerOptions;

$options = new HttpServerOptions(
    compression: new CompressionOptions(
        algorithms: ['br', 'zstd', 'gzip'],
        brotliLevel: 5,
        minSize: 2048,
        compressibleTypes: ['text/*', 'application/json', 'application/*+json'],
    ),
);
```

## Кеширование ответов

Пакет предоставляет in-memory кеш HTTP-ответов уровня приложения через PSR-15 middleware. Пространство имён: `Renesans\Http\Cache`. Классы:

- [`ResponseCacheMiddleware`](src/Cache/ResponseCacheMiddleware.php) — middleware, реализующий `MiddlewareInterface`; конструктор `new ResponseCacheMiddleware(?ResponseCacheOptions $options = null, ?MemoryResponseCacheStore $store = null)`.
- [`ResponseCacheOptions`](src/Cache/ResponseCacheOptions.php) — параметры кеширования.
- [`MemoryResponseCacheStore`](src/Cache/MemoryResponseCacheStore.php) — in-memory хранилище с бакетами по базовому ключу, учётом `Vary`, истечением TTL, вытеснением по давности.
- [`CacheEntry`](src/Cache/CacheEntry.php) — запись кеша (ключ, метод, схема, authority, путь, target, `Vary`, статус, заголовки, тело, `storedAt`, `expiresAt`).

[`ResponseCacheOptions`](src/Cache/ResponseCacheOptions.php):

| Параметр | По умолчанию | Описание |
|----------|--------------|----------|
| `defaultTtl` | `60` | TTL записей по умолчанию, секунды (int/float, неотрицательный). |
| `cacheableStatuses` | `[200, 203, 204, 300, 301, 404, 410]` | Кэшируемые статусы (100..599, дубликаты убираются). |
| `cacheableMethods` | `['GET', 'HEAD']` | Кэшируемые методы; остальные дают `BYPASS`. |
| `maxEntries` | `1000` | Максимум записей в хранилище; при переполнении вытесняется самая старая запись. |
| `maxBodyBytes` | `1048576` | Максимальный размер тела для кеширования; тела больше лимита не кешируются. |
| `respectCacheControl` | `true` | Учитывать заголовки `Cache-Control` запроса и ответа. |
| `bypassWithAuthorization` | `true` | Не кешировать и не отдавать из кеша запросы с непустым `Authorization` (`BYPASS`). |
| `bypassWithCookie` | `true` | То же для запросов с `Cookie`/cookie-параметрами (`BYPASS`). |
| `addXCacheHeader` | `true` | Добавлять заголовок `X-Cache` со значением `HIT`/`MISS`/`BYPASS`. |
| `xCacheHeader` | `null` | Явное переопределение `addXCacheHeader` (если задано, имеет приоритет). |
| `xCacheHeaderName` | `'X-Cache'` | Имя заголовка статуса кеша (должно быть валидным HTTP-token). |
| `ttl` | `null` | Явный TTL записей; если `null`, используется `defaultTtl`. |

Некорректные значения отклоняются `InvalidArgumentException` (отрицательный/неконечный TTL, пустые списки статусов/методов, статусы вне 100..599, невалидное имя `X-Cache`).

Поведение:

- Ключ записи — `METHOD scheme://authority/path?query` (схема и authority нормализуются в нижний регистр, пустые схема/authority дополняются `http` и `Host`). Заголовки `Vary` из ответа разделяют представления: значения запроса нормализуются (нижний регистр, схлопывание пробелов), `Vary: *` не кешируется.
- При промахе ответ кешируется, если статус входит в `cacheableStatuses`, метод разрешён, `Vary` не `*`, тело имеет известный размер (`StreamInterface::getSize() !== null`) и укладывается в `maxBodyBytes`, а TTL больше нуля. Потоковые тела с неизвестным размером и тела сверх лимита не кешируются.
- При `respectCacheControl: true` учитываются `Cache-Control` ответа: `no-store`, `private`, `no-cache` запрещают кеширование; `s-maxage` (приоритетно) или `max-age` переопределяют TTL (валидное целое число секунд, `max-age=0` не кешируется); невалидное значение `max-age` — ответ не кешируется. Также запросы с `Cache-Control: no-store`/`no-cache` получают `BYPASS`.
- По умолчанию запросы с `Authorization` или `Cookie` обходят кеш (`BYPASS`), не читая и не записывая хранилище; это отключается опциями `bypassWithAuthorization: false` / `bypassWithCookie: false`.
- `X-Cache` (`xCacheHeaderName`) выставляется для каждого ответа: `HIT` — отдан из кеша, `MISS` — обработан handler'ом (в том числе если ответ не подлежит кешированию), `BYPASS` — метод/авторизация/cookie/Cache-Control запроса обошли кеш. В кешируемые заголовки `X-Cache` не сохраняется и перезаписывается при выдаче. Отключается `addXCacheHeader: false` или `xCacheHeader: false`.
- Ответы из кеша возвращаются с независимым потоком тела; заголовки и версия протокола восстанавливаются из записи.
- Публичные методы управления: `clear(): void` — очистить хранилище; `invalidate(string $uri, ?string $method = null, ?string $host = null, ?string $scheme = null): int` — удалить подходящие записи (по пути/URI, опционально методу, host и схеме), возвращает число удалённых; `getStats()` и alias `stats(): array` — счётчики `hits`, `misses`, `bypasses`, `stores`, `evictions`, `expired`, `entries`; `getEntryCount(): int` — текущее число записей.
- Middleware регистрируется первым, как внешний слой: `$server->use($cache)` до других middleware и handler'а. Сжатие выполняется позже в сериализаторе ответа, поэтому в кеше хранятся несжатые тела, а один и тот же кешированный ответ сжимается под `Accept-Encoding` конкретного клиента; заголовки `Content-Encoding`/`Vary` и сжатое тело формируются на выдаче (и не попадают в кеш).

Пример:

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Cache\ResponseCacheMiddleware;
use Renesans\Http\Cache\ResponseCacheOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;

$server = new HttpServer(
    '127.0.0.1:8080',
    options: new HttpServerOptions(),
);

$cache = new ResponseCacheMiddleware(new ResponseCacheOptions(
    defaultTtl: 30,
    maxEntries: 500,
    maxBodyBytes: 512 * 1024,
));

$server->use($cache);

$server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
    return new Response(
        200,
        ['Content-Type' => 'application/json', 'Cache-Control' => 'public, max-age=30'],
        json_encode(['path' => $request->getUri()->getPath()], JSON_THROW_ON_ERROR),
    );
});

$cache->invalidate('/health');
$stats = $cache->getStats();
```

## TLS, ALPN и HTTP/2 на сервере

TLS завершается на транспортном слое `TcpServer` (пакет `renesans/server`): передайте `ServerOptions` с `TlsOptions` в конструктор `HttpServer`. Для перезагрузки сертификатов без рестарта используйте `HttpServer::reloadTlsCertificates()` (алиас `reload()`): обновляется SSL-контекст listen-сокета, новые handshake получают новый сертификат, существующие соединения не рвутся. `HttpKernel` дополнительно поддерживает `http.shutdown_timeout` (по умолчанию `5.0`) для мягкой остановки по `SIGTERM`/`SIGINT`. Неблокирующий handshake, таймаут, проверка файлов сертификата/ключа и метаданные соединения описаны в [`renesans/server`](../server/README.md).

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
```

Поведение ALPN:

- Если клиент и сервер согласовали `h2` (выбранный протокол доступен в `Connection::getTlsAlpnProtocol()`), `HttpServer` обслуживает соединение только как HTTP/2 over TLS: ждёт обязательный клиентский префейс `PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n`. При неверном префейсе отправляется `GOAWAY(PROTOCOL_ERROR)` и соединение закрывается.
- Если согласован `http/1.1` или ALPN не использовался/не согласован, соединение обслуживается как HTTP/1.1. Cleartext h2c prior knowledge поверх TLS игнорируется: preface разбирается как HTTP/1.1 и даёт `505`.
- При `http2Enabled: false` соединение с ALPN `h2` закрывается без ответа.
- h2c prior knowledge и `Upgrade: h2c` работают только для plain TCP (`TlsOptions` не задан).

Поддерживаются два способа h2c:

1. **Prior knowledge** — plain TCP-соединение сразу начинается с префейса `PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n` (`Renesans\Http2\ConnectionPreface::BYTES`). Сервер проверяет начало первого чтения; при совпадении переключается на HTTP/2, отправляет свои `SETTINGS` и обслуживает потоки. Если первые байты не совпадают с префейсом, это обычный HTTP/1.1.
2. **`Upgrade: h2c`** — HTTP/1.1-запрос с `Connection: Upgrade`, `Upgrade: h2c` и ровно одним заголовком `HTTP2-Settings` (base64url-encoded payload SETTINGS). Требуется версия `1.1`; иначе, при отсутствии/дублировании `HTTP2-Settings`, неверном base64url или некорректном payload сервер отвечает `400`. После проверки отправляется `101 Switching Protocols`, настройки клиента применяются, а исходный запрос обслуживается как поток `1`; затем сервер ждёт префейс и последующие фреймы.

Поведение и ограничения HTTP/2:

- Заголовки проходят строгую валидацию `Renesans\Http2\Server\RequestHeaderValidator`: псевдозаголовки `:method`, `:scheme`, `:authority`, `:path` (порядок, дубликаты, допустимые значения), `:path = *` только для `OPTIONS`, обязательные `:method`/`:scheme`/`:path`, authority из `:authority` или `Host`, конфликт `:authority`/`Host` и `Content-Length`; запрещены connection-specific заголовки (`connection`, `keep-alive`, `proxy-connection`, `transfer-encoding`, `upgrade`), `TE` допускается только со значением `trailers`, имена только в нижнем регистре. Ошибки дают `GOAWAY(PROTOCOL_ERROR)` или `RST_STREAM`.
- Поддерживаются `CONTINUATION` для больших блоков заголовков (в пределах `maxHeaderBytes`), `SETTINGS`/`SETTINGS ACK`, `PING`/`PING ACK`, `WINDOW_UPDATE`, `RST_STREAM`, клиентский `GOAWAY`.
- `PUSH_PROMISE` от клиента не принимается (`PROTOCOL_ERROR`), в своих `SETTINGS` сервер объявляет `ENABLE_PUSH=0`. Сервер может отправлять собственные push-промисы через `setPushHandler()`/`onPush()`, соблюдая `SETTINGS_ENABLE_PUSH` клиента — см. [PushRequest и Server Push](#pushrequest-и-server-push).
- Превышение `http2MaxConcurrentStreams` — отказ `REFUSED_STREAM`; превышение `maxBodyBytes`/`maxHeaderBytes` — отказ потока/соединения; нарушение framing/HPACK завершается `GOAWAY` с соответствующим `ErrorCode` (`FRAME_SIZE_ERROR`, `COMPRESSION_ERROR`, `PROTOCOL_ERROR`).
- В HTTP/2 middleware, router, error handler и `StreamingBody` работают так же, как в HTTP/1.1; `getProtocolVersion()` равен `2.0`, `SERVER_PROTOCOL` — `HTTP/2.0`.
- TLS-терминация выполняется `TcpServer` (OpenSSL); `HttpServer` выбирает протокол по ALPN-метаданным `Connection` и не поддерживает несколько сертификатов/SNI-выбор на одном сокете. HTTP/2 поверх TLS возможен только при согласованном ALPN `h2`.

## Лимиты и таймауты

- Ошибки парсинга HTTP/1.1 отдаются с кодами: `400` (некорректный запрос/заголовки/тело), `414` (слишком длинная request line), `431` (превышены `maxHeaderBytes`/`maxHeaderCount`), `413` (тело больше `maxBodyBytes`), `501` (неизвестный `Transfer-Encoding`), `505` (неподдерживаемая версия), `500` — внутренние ошибки; после ответа с ошибкой соединение закрывается.
- При `Expect: 100-continue` промежуточный `100 Continue` отправляется только если тело укладывается в лимит; при превышении клиент получает `413` без чтения тела.
- `maxBodyBytes = 0` запрещает тела; `Content-Length` с неверным синтаксисом или конфликтующие значения отклоняются.
- Таймауты чтения/записи сокета задаются `ServerOptions` (`readTimeout`/`writeTimeout`) в `renesans/server`; `keepAliveTimeout` в `HttpServerOptions` управляет простоем между запросами HTTP/1.1 и ожиданием первых байт preface/запроса. `stop($timeout)` ждёт завершения активных запросов до указанного времени.
- Сервер не потокобезопасен: один процесс, один event loop.

## Интеграция

- [`renesans/server`](../server/README.md) — транспорт (`TcpServer`, `Connection`, `ServerOptions`, `TlsOptions`).
- [`renesans/http-message`](../http-message/README.md) — PSR-7 `Request`/`Response`/`ServerRequest`/`Stream`.
- [`renesans/http2`](../http2/README.md) — кодек фреймов (включая `Frame::pushPromise()`), HPACK, `Settings`, валидация заголовков и `ConnectionPreface`.
- [`renesans/websocket`](../websocket/README.md) — `WebSocketServer::attach(HttpServer $http)` регистрирует `onUpgrade('websocket', ...)`.
- [`renesans/http-client`](../http-client/README.md) — клиент для HTTP/1.1, HTTPS (ALPN `h2`) и h2c (prior knowledge и `Upgrade: h2c`).
- [`renesans/coroutine`](../coroutine/README.md), [`renesans/event-loop`](../event-loop/README.md) — handler'ы, middleware и обработчики upgrade могут использовать `delay`, `async`, `await` и `Future`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/http/tests
```
