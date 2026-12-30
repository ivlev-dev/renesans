# Пакет `renesans/http-server`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Http`. Публичных типов: 5.

## `Renesans\Http\HttpServer`

**final class** · namespace `Renesans\Http`

**Methods**

- `public function __construct(string $address = '127.0.0.1:0', ?Renesans\Server\ServerOptions $serverOptions = null, ?Renesans\EventLoop\EventLoop $loop = null, ?Renesans\Http\HttpServerOptions $options = null, ?Renesans\Http\RequestScopeInterface $requestScope = null, ?Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher = null, ?Psr\Log\LoggerInterface $logger = null)`
- `public function getAddress(): string`
- `public function getConnectionCount(): int`
- `public function getErrorRenderer(): ?Renesans\Http\Dev\ErrorRendererInterface`
- `public function getEventDispatcher(): ?Psr\EventDispatcher\EventDispatcherInterface`
- `public function getHost(): string`
- `public function getLogger(): ?Psr\Log\LoggerInterface`
- `public function getLoop(): Renesans\EventLoop\EventLoop`
- `public function getOptions(): Renesans\Http\HttpServerOptions`
- `public function getPort(): int`
- `public function getRequestScope(): ?Renesans\Http\RequestScopeInterface`
- `public function getServer(): Renesans\Server\TcpServer`
- `public function isErrorDebugEnabled(): bool`
- `public function isProblemDetailsEnabled(): bool`
- `public function isRunning(): bool`
- `public function onPush(?callable $handler): Renesans\Http\HttpServer`
- `public function onUpgrade(string $protocol, Renesans\Http\UpgradeHandlerInterface|callable $handler): Renesans\Http\HttpServer`
- `public function onWebTransport(callable $handler): Renesans\Http\HttpServer` — Registers a handler for HTTP/2 connections that should be served by an external HTTP/2 protocol stack such as WebTransport over HTTP/2. When set, every HTTP/2 connection detected by HttpServer (TLS ALPN h2 or a cleartext prior-knowledge connection preface) is handed to this handler along with the Connection and any bytes already buffered after the client connection preface. The handler receives the raw Connection and is expected to pump it (for example Http2WebTransportServer::serve()) until it closes. HTTP/1.1 requests on the same HttpServer continue through the normal request pipeline, and clear-text h2c upgrade requests are not routed to this handler (they keep using the built-in HTTP/2 layer). While this handler is set, ordinary PSR HTTP/2 requests on HTTP/2 connections are not served by the built-in HTTP/2 layer: this is an explicit, connection-level mutually exclusive mode, not simultaneous PSR HTTP/2 and WebTransport multiplexing.
- `public function reload(?Renesans\Server\TlsOptions $tls = null): void`
- `public function reloadTlsCertificates(?Renesans\Server\TlsOptions $tls = null): void`
- `public function serve(): void`
- `public function setErrorDebug(bool $enabled = true): Renesans\Http\HttpServer`
- `public function setErrorHandler(?callable $handler): Renesans\Http\HttpServer`
- `public function setErrorRenderer(?Renesans\Http\Dev\ErrorRendererInterface $renderer): Renesans\Http\HttpServer`
- `public function setEventDispatcher(?Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher): Renesans\Http\HttpServer`
- `public function setHandler(Psr\Http\Server\RequestHandlerInterface|callable $handler): Renesans\Http\HttpServer`
- `public function setLogger(?Psr\Log\LoggerInterface $logger): Renesans\Http\HttpServer`
- `public function setProblemDetails(bool $enabled = true): Renesans\Http\HttpServer`
- `public function setPushHandler(?callable $handler): Renesans\Http\HttpServer`
- `public function setRequestScope(?Renesans\Http\RequestScopeInterface $requestScope): Renesans\Http\HttpServer`
- `public function start(): void`
- `public function stop(?float $timeout = null): void`
- `public function use(Psr\Http\Server\MiddlewareInterface|callable $middleware): Renesans\Http\HttpServer`

## `Renesans\Http\HttpServerOptions`

**final class** · namespace `Renesans\Http`

**Properties**

- `public readonly Renesans\Http\Compression\CompressionOptions $compression`
- `public readonly bool $http2Enabled`
- `public readonly bool $includeDateHeader`
- `public readonly float $keepAliveTimeout`
- `public readonly float $requestBodyTimeout`
- `public readonly float $requestHeaderTimeout`
- `public readonly int $http2InitialWindowSize`
- `public readonly int $http2MaxConcurrentStreams`
- `public readonly int $http2MaxFrameSize`
- `public readonly int $maxBodyBytes`
- `public readonly int $maxHeaderBytes`
- `public readonly int $maxHeaderCount`
- `public readonly int $maxLeadingEmptyLines`
- `public readonly int $maxMultipartFieldBytes`
- `public readonly int $maxRequestLineBytes`
- `public readonly int $readChunkSize`

**Methods**

- `public function __construct(int $maxRequestLineBytes = 8192, int $maxHeaderBytes = 65536, int $maxHeaderCount = 100, int $maxBodyBytes = 16777216, float $keepAliveTimeout = 30.0, int $readChunkSize = 8192, bool $includeDateHeader = true, bool $http2Enabled = true, int $http2MaxConcurrentStreams = 100, int $http2MaxFrameSize = 16384, int $http2InitialWindowSize = 65535, Renesans\Http\Compression\CompressionOptions $compression = new \Renesans\Http\Compression\CompressionOptions(...), float $requestHeaderTimeout = 10.0, float $requestBodyTimeout = 30.0, int $maxLeadingEmptyLines = 8, int $maxMultipartFieldBytes = 1048576)`

## `Renesans\Http\PushRequest`

**final class** · namespace `Renesans\Http`

**Properties**

- `public readonly array $headers`
- `public readonly string $method`
- `public readonly string $path`

**Methods**

- `public function __construct(string $path, string $method = 'GET', array $headers = [])`

## `Renesans\Http\UpgradeContext`

**final class** · namespace `Renesans\Http`

**Methods**

- `public function accept(Psr\Http\Message\ResponseInterface $response): void` — Legacy raw-upgrade API: immediately serializes the response. In a middleware-aware {@see UpgradeHandlerInterface} handler return a response from handleUpgrade() instead, so middleware can post-process it. Headers added by middleware around the handshake are merged into the response (protocol/framing headers of the handler take precedence).
- `public function afterUpgrade(callable $callback): void` — Registers a continuation for middleware-aware upgrade handlers. It runs after the 101 response has been sent and the connection has been handed over, inside the same request scope as the handshake.
- `public function getBufferedData(): string`
- `public function getConnection(): Renesans\Server\Connection`
- `public function getRequest(): Psr\Http\Message\ServerRequestInterface`
- `public function isAccepted(): bool`

## `Renesans\Http\UpgradeHandlerInterface`

**interface** · namespace `Renesans\Http`

Middleware-aware HTTP upgrade handler (for example WebSocket handshake). The handler is invoked inside the server's PSR-15 middleware pipeline, so global middleware (auth, rate limit, CSRF, security headers, tracing, ...) can inspect, modify or reject the upgrade request before the 101 response is sent. Return a response to finish the handshake decision: - \`101 Switching Protocols\` accepts the upgrade. Middleware post-processing is applied first, then the server sends the response and runs callbacks registered with {@see UpgradeContext::afterUpgrade()}. - any other status rejects the upgrade. The response is sent and the connection is closed.

**Methods**

- `public function handleUpgrade(Psr\Http\Message\ServerRequestInterface $request, Renesans\Http\UpgradeContext $context): Psr\Http\Message\ResponseInterface`

