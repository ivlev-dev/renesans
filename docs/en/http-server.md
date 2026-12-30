# HTTP server, routing and middleware

Renesans ships its own HTTP/1.1 and HTTP/2 server on top of its TCP/TLS transport
(`renesans/server`) and PSR-7 messages (`renesans/http-message`). `renesans/http` is a
compatibility metapackage installing `renesans/http-core` (router, PSR-15 middleware, CORS,
compression, response cache, static files, multipart, SSE, versioning, serialization, errors,
lifecycle events, dev/maintenance) and `renesans/http-server` (`HttpServer`, `HttpServerOptions`,
HTTP/1.1/HTTP-2 transport, upgrade/push, `onWebTransport()`, `Server/*`). Both share namespace
`Renesans\Http\` without duplicate classes (`http-server -> http-core`); HTTP tests stay in
`packages/http/tests`. There is no PHP-FPM/RoadRunner adapter: run the server directly or under
[`renesans/runtime`](https://github.com/ivlev-dev/renesans/blob/main/packages/runtime/README.md).

## Minimal server and router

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
    return new Response(
        200,
        ['Content-Type' => 'application/json'],
        json_encode(['id' => $request->getAttribute('id')], JSON_THROW_ON_ERROR),
    );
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

`Router` supports `get/post/put/patch/delete/options/head/any`, parameters `{name}` and
`{name:regex}`, request attributes `id`, `_route_params`, `_route`, `405` with `Allow` and `HEAD`
fallback to `GET`. Paths are normalized before matching: `rawurldecode` up to segments (`%2F`
is treated as `/`), `.`/`..` segments are collapsed and never leak into parameters; the method
index cache is limited to allowlisted/registered methods (unknown methods fall back to the `*`
index without growing the cache).

Inside server handlers/middleware/coroutines `Loop::get()` returns that `HttpServer`'s loop (the
pipeline runs inside `Loop::scoped()`); for independent scenarios in one process create
`new EventLoop()` and run inside `Loop::scoped($loop, fn () => ...)`. `Loop::set()`/`reset()` only
manage the process-wide fallback loop. HTTP tests (including HTTP/2, TLS/ALPN, upgrade, slowloris)
live in `packages/http/tests`; testing router/middleware without sockets only needs
`renesans/http-core`.

## PSR-15 middleware

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

$server->use(static function (
    ServerRequestInterface $request,
    RequestHandlerInterface $next,
): ResponseInterface {
    $started = microtime(true);
    $response = $next->handle($request->withAttribute('started', $started));

    return $response->withHeader(
        'X-Response-Time',
        sprintf('%.3fms', (microtime(true) - $started) * 1000),
    );
});

$server->setErrorHandler(static function (Throwable $error, ?ServerRequestInterface $request): ResponseInterface {
    return new Renesans\Http\Message\Response(
        500,
        ['Content-Type' => 'application/json'],
        json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR),
    );
});
```

The first registered middleware is the outermost. Middleware and handlers may return a `Future` and
use coroutines (`async`/`await`/`delay`). The server supports keep-alive, pipelining, chunked and
streaming bodies, request header/body timeouts, body/header limits, HTTP/2 multiplexing, flow
control, `SETTINGS`/`PING`/`GOAWAY`, h2c prior knowledge/`Upgrade: h2c`, TLS/ALPN (`h2`,
`http/1.1`), and server push (`setPushHandler()`). `HttpServerOptions` configures limits
(`maxRequestLineBytes`, `maxHeaderBytes`, `maxHeaderCount`, `maxBodyBytes`, timeouts,
`http2Enabled`, `http2MaxConcurrentStreams`, compression, etc.).

HTTP/1.1 hardening: `Transfer-Encoding` in `HTTP/1.0` and `Transfer-Encoding` + `Content-Length`
in requests are rejected with `400`; the response serializer verifies declared `Content-Length`
against the actual body, switches to chunked/close on mismatch and removes `Content-Length` when
using chunked. HTTP/2 validates incoming headers per RFC 9113: connection-specific headers are
forbidden, `te` may only be `trailers`, `content-length` is checked for numeric/conflicting/
overflow values and against actual DATA length, and pseudo-headers in regular header positions are
rejected. An optional PSR-3 `LoggerInterface` can be passed to the `HttpServer` constructor or
`setLogger()`/`getLogger()`; HTTP/2 connection/stream errors are logged instead of swallowed.
`ServerOptions::allowInfiniteTimeouts` defaults to `false`; exceeding the read-buffer limit closes
the connection with `LimitExceededException`, and accept errors (`EMFILE`/`ENFILE`) use exponential
backoff (metrics via `TcpServer::getAcceptFailureCount()`/`getConsecutiveAcceptFailures()`/
`getAcceptBackoffCount()` and `setAcceptErrorHandler()`).

## Static files, compression and response cache

```php
use Renesans\Http\StaticFileHandler;
use Renesans\Http\StaticFileHandlerOptions;
use Renesans\Http\Cache\ResponseCacheMiddleware;
use Renesans\Http\Cache\ResponseCacheOptions;
use Renesans\Http\Compression\CompressionOptions;
use Renesans\Http\HttpServerOptions;

$static = new StaticFileHandler(
    __DIR__ . '/public',
    $router,
    'index.html',
    new StaticFileHandlerOptions(
        maxAge: 31536000,
        immutable: true,
        staleWhileRevalidate: 60,
        servePrecompressed: true, // .br, .zst, .gz
    ),
);

$cache = new ResponseCacheMiddleware(new ResponseCacheOptions(
    defaultTtl: 30,
    maxEntries: 500,
    maxBodyBytes: 512 * 1024,
    bypassWithAuthorization: true,
    bypassWithCookie: true,
));

$server->use($cache); // outermost
$server->setHandler($static);

// optional separate HttpServer with compression options
$compressed = new HttpServer(
    '127.0.0.1:8081',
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

Compression is enabled by default (`zstd`, `br`, `gzip`, `deflate`) and negotiates `Accept-Encoding`
with q-values; it skips `HEAD`/`1xx`/`204`/`205`/`206`/`304`, responses with `Content-Encoding`,
`Content-Range`, `no-transform` and small bodies. `ResponseCacheMiddleware` understands `Vary`,
`Cache-Control`, adds `X-Cache: HIT/MISS/BYPASS`, and stores uncompressed bodies; by default
`requireExplicitCacheability: true` (only responses with explicit `public`/`max-age`/`s-maxage` are
cached; set it to `false` for the legacy `defaultTtl` behavior). For multi-worker deployments a
`RedisResponseCacheStore` is available. `StaticFileHandler` sends
`X-Content-Type-Options: nosniff` by default (`nosniff: false` opts out);
`HttpServerOptions::maxMultipartFieldBytes` defaults to 1 MiB and returns `413` on oversized
multipart fields.

## TLS, HTTP/2 and HTTP client

```php
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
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
```

`reloadTlsCertificates()`/`reload()` reload the certificate files without restarting; an invalid
certificate throws `ServerException` and keeps the old context. The PSR-18 client
`Renesans\Http\Client\HttpClient` supports HTTP/1.1, HTTPS with ALPN `h2`, h2c, keep-alive pooling,
redirects, gzip/deflate/br/zstd, streaming requests/responses and server push. Its TLS floor is
TLS 1.2+ (`TLSv1.2 | TLSv1.3`, no downgrade); responses carrying both `Transfer-Encoding` and
`Content-Length` are rejected with `ProtocolException` (HTTP/1.1 and HTTP/2 readers), and HTTP/2
requests forbid connection-specific headers and `TE` except `te: trailers`.

## Skeleton middleware pipeline

The [`skeleton`](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md) wires `config/http.php` into `HttpKernel` in this order:

1. `RequestIdMiddleware` — `X-Request-Id` and request attribute `request_id`;
2. `SecurityHeadersMiddleware` — strict CSP (`CspBuilder::strict()`), `X-Frame-Options: DENY`,
   `X-Content-Type-Options: nosniff`, `Referrer-Policy`, COOP/CORP, removes `Server`/`X-Powered-By`;
   `Strict-Transport-Security` only for secure requests (with `trustedProxies`);
3. `SessionMiddleware` — file sessions in `SESSION_PATH`, cookie `HttpOnly`, `SameSite=Lax`,
   `Secure` in production;
4. `RateLimitMiddleware` — per-IP and per-route limits from `config/auth.php`, `429` +
   `RateLimit-*`/`Retry-After`;
5. `AuthMiddleware` — resolves session/API token/remember-me into `AuthContext`;
6. `CsrfMiddleware` — requires `X-CSRF-Token` or form `_token` for `POST`/`PUT`/`PATCH`/`DELETE`;
7. `Router`.

Health endpoints are `GET /health`, `GET /health/live`, `GET /health/ready` (and
`GET /auth/csrf` returns a CSRF token for the session cookie).

## Hot-path performance

- `Router` indexes dynamic routes by first segment (11.1→5.1 µs) with a linear fallback for small
  tables;
- `CorsMiddleware` caches preflight decisions (10.6→5.0 µs);
- HTTP/2 HPACK uses a bounded cache and native Huffman table (repeated decodes 81.9→0.43 µs,
  unique 576B 82.3→44.9 µs);
- sessions reuse the request clock/`writeAt`/`readAt` (~6–8%), small non-seekable uploads are
  buffered in memory (59.6→30.1 µs), and `TimerQueue` allocations are lower (−4 MB peak);
- `SecurityHeadersMiddleware` caches CSP parsing (5.13→0.72 µs) and `ResponseCacheMiddleware`
  stores uncompressed bodies.

## Limitations

- No template engine (API-only); responses are PSR-7 objects, JSON or static files.
- No PHP-FPM/RoadRunner/OpenSwoole adapters for production; use the built-in server/runtime.
- `ResponseCacheMiddleware` is in-memory per process by default; use `RedisResponseCacheStore` for
  shared multi-worker cache.
- HTTP/2 is implemented for TCP/TLS and h2c; server push support depends on clients. The shared
  connection layer lives in `Renesans\Http2\Connection\*` (used by server, client and
  WebTransport over HTTP/2); `HttpServer::onWebTransport()` hands h2 connections to an external
  WebTransport handler. CORS rejects `allowedOrigins: ['*']` with `allowCredentials: true`
  (`InvalidArgumentException`); with credentials a concrete origin is returned.
- `StaticFileHandler` serves files from a fixed root and rejects traversal; it does not generate
  directory listings.
- `setErrorHandler()` is the application-level boundary; in `HttpKernel` use middleware
  (`TracingMiddleware`, `AccessLogMiddleware`, error handling) for production observability.

See also: [Sessions, cookies and CSRF](../guides/sessions-cookies-csrf.md),
[Security headers](../guides/security.md), [Observability](../guides/observability-logging.md).
