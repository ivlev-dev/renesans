# Жизненный цикл HTTP/1.1 и HTTP/2 запроса

Пакеты: [`renesans/server`](../../packages/server/README.md),
[`renesans/http`](../../packages/http/README.md),
[`renesans/http2`](../../packages/http2/README.md),
[`renesans/http-message`](../../packages/http-message/README.md),
[`renesans/http-client`](../../packages/http-client/README.md).

## HTTP/1.1

```mermaid
sequenceDiagram
    participant Client
    participant Tcp as TcpServer + Connection
    participant Http as HttpServer
    participant Parser as HTTP/1.1 Parser
    participant MW as MiddlewareDispatcher
    participant Handler as Router or StaticFileHandler
    participant Serializer as Response Serializer + Compressor
    participant Cache as ResponseCacheMiddleware

    Client->>Tcp: TCP connect + request bytes
    Tcp->>Http: onConnection coroutine
    Http->>Parser: parse request line + headers + body
    Parser-->>Http: ServerRequest
    Http->>MW: handle(request)
    MW->>Cache: process(request)
    alt cache HIT
        Cache-->>MW: cached Response
    else MISS or BYPASS
        Cache->>Handler: next.handle(request)
        Handler-->>Cache: Response or Future
        Cache->>Cache: store if cacheable
        Cache-->>MW: Response with X-Cache
    end
    MW-->>Http: Response
    Http->>Serializer: transform(response)
    Serializer->>Serializer: accept-encoding + gzip/zstd/br
    Serializer-->>Http: encoded Response
    Http->>Tcp: write status + headers + body
    Tcp-->>Client: HTTP/1.1 response
```

Особенности HTTP/1.1:

- keep-alive, pipelining с ответами в порядке запросов, `Expect: 100-continue`, `Content-Length` и
  chunked-тела, HTTP/1.0 только с явным keep-alive;
- лимиты `maxRequestLineBytes` (414), `maxHeaderBytes`/`maxHeaderCount` (431), `maxBodyBytes` (413),
  неизвестный `Transfer-Encoding` (501), неподдерживаемая версия (505);
- `application/x-www-form-urlencoded` разбирается в `getParsedBody()`, cookies — в `getCookieParams()`;
- `StreamingBody` или поток с `getSize() === null` отдаётся chunked (HTTP/1.1) без буферизации;
- `upgrade` (`Connection: upgrade` + зарегистрированный протокол) передаёт соединение в
  `UpgradeContext` (`101 Switching Protocols`), например для WebSocket.

## HTTP/2

```mermaid
sequenceDiagram
    participant Client
    participant TLS as TcpServer TLS + ALPN
    participant Http as HttpServer HTTP/2
    participant Conn as H2Connection per socket
    participant Stream as Stream coroutine
    participant MW as Middleware + Handler
    participant Serializer as Serializer + Compressor

    Client->>TLS: TLS handshake with ALPN h2
    TLS-->>Http: Connection with alpn = h2
    Client->>Http: PRI * HTTP/2.0 preface + SETTINGS
    Http->>Conn: send server SETTINGS
    Client->>Conn: HEADERS stream 1 + DATA
    Conn->>Stream: spawn coroutine for stream 1
    Stream->>MW: handle(ServerRequest v2.0)
    MW->>Serializer: Response
    Serializer-->>Stream: body DATA frames + WINDOW_UPDATE
    Stream->>Conn: HEADERS + DATA respecting flow control
    Conn-->>Client: HTTP/2 response on stream 1
    Note over Conn,Client: parallel streams are multiplexed on one socket
```

HTTP/2 поддерживает:

- h2c prior knowledge (`PRI * HTTP/2.0...`), `Upgrade: h2c` (с `HTTP2-Settings`) и HTTPS с ALPN `h2`;
- фреймы `HEADERS`/`CONTINUATION`/`DATA`/`SETTINGS`/`PING`/`WINDOW_UPDATE`/`RST_STREAM`/`GOAWAY`;
- строгую валидацию заголовков (`RequestHeaderValidator`): псевдозаголовки, запрет
  connection-specific заголовков, нижний регистр, `TE: trailers`;
- HPACK с Huffman и динамической таблицей;
- `http2MaxConcurrentStreams`, `http2MaxFrameSize`, `http2InitialWindowSize`, лимиты тела/заголовков;
- server push через `setPushHandler()`/`onPush()` и `PushRequest` (с учётом `SETTINGS_ENABLE_PUSH`);
- те же middleware, router, error handler и `StreamingBody`, что и в HTTP/1.1.

## Статика, сжатие и кэш

```mermaid
flowchart LR
    Req["Request"] --> Cache["ResponseCacheMiddleware"]
    Cache -->|BYPASS or MISS| Static["StaticFileHandler"]
    Static -->|file exists| File["Stream / RangeStream"]
    Static -->|not found| Router["Router fallback"]
    Cache -->|HIT| Resp["Response"]
    File --> Resp
    Router --> Resp
    Resp --> Compress["ResponseCompressor in serializer"]
    Compress --> Wire["Wire bytes"]
```

- `ResponseCacheMiddleware` ставится первым (внешним слоем): хранит несжатые тела, учитывает
  `Vary`, `Cache-Control`, `Authorization`/`Cookie` bypass, `X-Cache: HIT/MISS/BYPASS`;
- `StaticFileHandler` отдаёт `ETag`/`Last-Modified`/`Range`/`304`, защищён от path traversal и
  выбирает precompressed `.br`/`.zst`/`.gz`, если сайдкар не старше оригинала;
- `ResponseCompressor` работает после handler/middleware: согласует `Accept-Encoding`, сжимает
  буферизованные тела (≤ 64 KiB) или оборачивает поток в `CompressedStream`, добавляет `Vary`,
  ослабляет `ETag`.

## Обработка ошибок и graceful shutdown

- исключения handler/middleware попадают в `setErrorHandler()`; если он не задан или сам упал,
  возвращается стандартный `500`;
- невалидный результат handler (не `ResponseInterface`) → `500`;
- `stop($timeout)` перестаёт принимать новые соединения и ждёт завершения активных handler'ов;
- `HttpKernel::run()` по `SIGTERM`/`SIGINT` вызывает `stop($shutdownTimeout)` и
  `Application::shutdown()`.

## HTTP-клиент

`HttpClient` (PSR-18) использует тот же event loop и корутины: keep-alive пул для HTTP/1.1,
мультиплексирование потоков на одном HTTP/2-соединении, ALPN `h2` с fallback, h2c prior knowledge
и `Upgrade: h2c`, server push, редиректы, таймауты, сжатие и потоковые тела. Вне корутины
синхронный вызов сам прокручивает event loop до получения ответа.
