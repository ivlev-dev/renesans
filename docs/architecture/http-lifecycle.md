# Жизненный цикл HTTP/1.1 и HTTP/2 запроса

Пакеты: [`renesans/server`](https://github.com/ivlev-dev/renesans/blob/main/packages/server/README.md),
[`renesans/http`](https://github.com/ivlev-dev/renesans/blob/main/packages/http/README.md) (метапакет),
[`renesans/http-core`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-core/README.md) (прикладной слой:
`Router`, middleware, CORS, compression, cache, static, SSE, errors, events, versioning),
[`renesans/http-server`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-server/README.md) (`HttpServer`, `HttpServerOptions`,
HTTP/1.1/HTTP-2 транспорт, upgrade/push, `Server/*`),
[`renesans/http2`](https://github.com/ivlev-dev/renesans/blob/main/packages/http2/README.md),
[`renesans/http-message`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-message/README.md),
[`renesans/http-client`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-client/README.md).

`renesans/http` не содержит исходников: это метапакет совместимости, устанавливающий
`http-core` + `http-server`. Оба пакета делят namespace `Renesans\Http\` без одноимённых
классов; `http-server` зависит от `http-core`, обратной зависимости нет. HTTP-тесты остаются в
`packages/http/tests`.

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

- каждый запрос на keep-alive-соединении выполняется в отдельном `RequestScopeInterface::run()`
  (в `HttpKernel` — `Container::withScope()`), scope освобождается после отправки ответа, в том числе
  при ошибке; один и тот же `Scoped`-сервис не переиспользуется между запросами;
- keep-alive, pipelining с ответами в порядке запросов, `Expect: 100-continue`, `Content-Length` и
  chunked-тела, HTTP/1.0 только с явным keep-alive;
- лимиты `maxRequestLineBytes` (414), `maxHeaderBytes`/`maxHeaderCount` (431), `maxBodyBytes` (413),
  неизвестный `Transfer-Encoding` (501), неподдерживаемая версия (505);
- `application/x-www-form-urlencoded` разбирается в `getParsedBody()`, cookies — в `getCookieParams()`;
- HTTP/1.0 с `Transfer-Encoding` и запросы с `Transfer-Encoding` + `Content-Length` отклоняются
  `400`; сериализатор проверяет `Content-Length` ответа против фактического тела и удаляет
  `Content-Length` при переходе на chunked;
- путь нормализуется Router'ом (`rawurldecode` до сегментов, `%2F` → `/`, схлопывание `.`/`..`);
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

- отдельный request scope на каждый stream (включая stream 1 после h2c `Upgrade` и pushed-потоки):
  `Scoped`-сервисы изолированы между параллельными потоками и освобождаются после завершения потока;
- h2c prior knowledge (`PRI * HTTP/2.0...`), `Upgrade: h2c` (с `HTTP2-Settings`) и HTTPS с ALPN `h2`;
- фреймы `HEADERS`/`CONTINUATION`/`DATA`/`SETTINGS`/`PING`/`WINDOW_UPDATE`/`RST_STREAM`/`GOAWAY`;
- строгую валидацию заголовков (`RequestHeaderValidator` + `Http2RequestValidator`):
  псевдозаголовки только в начале блока, запрет connection-specific заголовков, нижний регистр,
  `TE: trailers` (иное значение `te` отклоняется), проверка нечисловых/конфликтующих/переполняющих
  `content-length` и несоответствия фактическим DATA; ошибки потоков/соединений логируются через
  опциональный PSR-3 logger (`HttpServer` конструктор/`setLogger()`);
- HPACK с Huffman и динамической таблицей;
- `http2MaxConcurrentStreams`, `http2MaxFrameSize`, `http2InitialWindowSize`, лимиты тела/заголовков;
- server push через `setPushHandler()`/`onPush()` и `PushRequest` (с учётом `SETTINGS_ENABLE_PUSH`);
- общий connection-слой `Renesans\Http2\Connection\*` (`ConnectionCore`, `SettingsState`,
  `StreamRegistry`, `FlowControl`, `HeaderBlockAssembler`, `FrameValidator`, `PriorityStore`)
  используется HTTP/2-сервером, HTTP/2-клиентом и `Http2WebTransportAdapter`; публичные
  проводные классы `Renesans\Http2\FrameParser`/`FrameCodec`/`Hpack*` сохранены;
- те же middleware, router, error handler и `StreamingBody`, что и в HTTP/1.1.
- `HttpServer::onWebTransport(callable $handler)` позволяет полностью передать HTTP/2-соединение
  в WebTransport over HTTP/2 (draft-16, `Http2WebTransportServer`); обычные PSR HTTP/2-запросы на
  этом экземпляре одновременно не обслуживаются, HTTP/1.1 и h2c upgrade работают как раньше.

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

- обработка ошибок — явный слой PSR-15 pipeline: error-boundary оборачивает каждый слой, поэтому
  исключение handler'а или middleware превращается в `Response` и проходит пост-обработку внешних
  middleware (security headers, cookies, request-id, tracing, метрики, access log);
- `setErrorHandler()` получает актуальный запрос с атрибутами middleware и `Router` (`_route`,
  `_route_params`, `request_id`, `AuthContext`, `Span`); если обработчик не задан или сам упал,
  возвращается стандартный `500`; поведение едино для HTTP/1.1 и HTTP/2;
- `SessionMiddleware` не сохраняет сессию и не выставляет session-cookie для ответа, сформированного
  error-boundary; контракт при исключении сохранён, при этом остальные cookies/заголовки применяются;
- невалидный результат handler (не `ResponseInterface`) → `500`;
- `stop($timeout)` перестаёт принимать новые соединения и ждёт завершения активных handler'ов;
- `HttpKernel::run()` по `SIGTERM`/`SIGINT` вызывает `stop($shutdownTimeout)` и
  `Application::shutdown()`.

## HTTP-клиент

`HttpClient` (PSR-18) использует тот же event loop и корутины: keep-alive пул для HTTP/1.1,
мультиплексирование потоков на одном HTTP/2-соединении, ALPN `h2` с fallback, h2c prior knowledge
и `Upgrade: h2c`, server push, редиректы, таймауты, сжатие и потоковые тела. Вне корутины
синхронный вызов сам прокручивает event loop до получения ответа.

## Request scope, ошибки и upgrade

- `HttpServer` оборачивает каждый HTTP/1.1 keep-alive запрос, каждый HTTP/2 stream (включая
  h2c/push) и upgrade-handshake в `RequestScopeInterface::run()` (по умолчанию
  `ContainerRequestScope` поверх `Container::withScope()`); scoped-сервисы освобождаются после
  завершения запроса даже при исключении.
- `ErrorHandlingHandler` находится внутри PSR-15 pipeline: ошибка на любом уровне превращается в
  `Response` error handler'ом, а внешние middleware (security headers, cookies, request-id,
  tracing) выполняют пост-обработку и для 500/ошибочных ответов. Error handler получает
  `RequestContext` с актуальными атрибутами (`_route`, `request_id`, `AuthContext`, `Span`).
- Lifecycle-события `RequestReceived`/`RequestHandled`/`RequestFailed` публикуются внутри request
  scope для обычных HTTP/1.1 и HTTP/2 запросов (включая push-потоки); для upgrade-handshake
  события не публикуются.
- Upgrade (WebSocket/custom) проходит через те же глобальные middleware до `101`; см.
  [`../guides/http-api.md`](../guides/http-api.md). `MaintenanceMiddleware` и dev-профайлер
  встраиваются в pipeline; `ProfilerMiddleware` в debug собирает профиль и добавляет toolbar,
  в production — no-op.
- Dev/production error renderer (`HtmlErrorRenderer`/`JsonErrorRenderer`) выбирает HTML-страницу
  (debug, с маскированием секретов) или Problem Details JSON; production generic 500 не раскрывает
  стектрейс/сообщение.
