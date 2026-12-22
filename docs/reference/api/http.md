# Пакет `renesans/http`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Http`, `Renesans\Http\Cache`, `Renesans\Http\Compression`, `Renesans\Http\Cors`, `Renesans\Http\Dev`, `Renesans\Http\Error`, `Renesans\Http\Events`, `Renesans\Http\Exception`, `Renesans\Http\Maintenance`, `Renesans\Http\Multipart`, `Renesans\Http\Routing`, `Renesans\Http\Routing\Exception`, `Renesans\Http\Serialization`, `Renesans\Http\Sse`, `Renesans\Http\Versioning`. Публичных типов: 77.

## `Renesans\Http\Cache\CacheEntry`

**final class** · namespace `Renesans\Http\Cache`

**Properties**

- `public readonly array $headers`
- `public readonly array $varyNames`
- `public readonly array $varyValues`
- `public readonly float $expiresAt`
- `public readonly float $storedAt`
- `public readonly int $status`
- `public readonly string $authority`
- `public readonly string $baseKey`
- `public readonly string $body`
- `public readonly string $method`
- `public readonly string $path`
- `public readonly string $protocolVersion`
- `public readonly string $reasonPhrase`
- `public readonly string $scheme`
- `public readonly string $target`

**Methods**

- `public function __construct(string $baseKey, string $method, string $scheme, string $authority, string $path, string $target, array $varyNames, array $varyValues, int $status, string $reasonPhrase, string $protocolVersion, array $headers, string $body, float $storedAt, float $expiresAt)`
- `public function hasSameVary(array $varyNames, array $varyValues): bool`
- `public function matches(callable $requestValueResolver): bool`

## `Renesans\Http\Cache\MemoryResponseCacheStore`

**final class** · namespace `Renesans\Http\Cache`

In-memory response cache store with Vary buckets and O(1) LRU eviction.

- Реализует: `Renesans\Http\Cache\ResponseCacheStoreInterface`

**Properties**

- `public int $evictionCount = 0`
- `public int $expiredCount = 0`

**Methods**

- `public function clear(): void`
- `public function count(): int`
- `public function get(string $baseKey, callable $requestValueResolver): ?Renesans\Http\Cache\CacheEntry`
- `public function getEvictionCount(): int`
- `public function getExpiredCount(): int`
- `public function put(Renesans\Http\Cache\CacheEntry $entry, int $maxEntries): bool`
- `public function removeWhere(callable $predicate): int`

## `Renesans\Http\Cache\RedisResponseCacheStore`

**final class** · namespace `Renesans\Http\Cache`

Redis-backed response cache store for multi-worker deployments. Layout under the configured prefix: - &lt;prefix&gt;bucket:&lt;sha256(baseKey)&gt; — serialized list of Vary representations; - &lt;prefix&gt;lru — sorted set of "&lt;bucketHash&gt;\|&lt;varySignature&gt;" scored by last use. All operations are executed through RedisClient and therefore must run in a coroutine. Bucket updates are read-modify-write; concurrent writers for the same baseKey are last-writer-wins.

- Реализует: `Renesans\Http\Cache\ResponseCacheStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:http:cache:')`
- `public function clear(): void`
- `public function count(): int`
- `public function get(string $baseKey, callable $requestValueResolver): ?Renesans\Http\Cache\CacheEntry`
- `public function getEvictionCount(): int`
- `public function getExpiredCount(): int`
- `public function put(Renesans\Http\Cache\CacheEntry $entry, int $maxEntries): bool`
- `public function removeWhere(callable $predicate): int`

## `Renesans\Http\Cache\ResponseCacheMiddleware`

**final class** · namespace `Renesans\Http\Cache`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(?Renesans\Http\Cache\ResponseCacheOptions $options = null, ?Renesans\Http\Cache\ResponseCacheStoreInterface $store = null)`
- `public function clear(): void`
- `public function getEntryCount(): int`
- `public function getStats(): array`
- `public function invalidate(string $uri, ?string $method = null, ?string $host = null, ?string $scheme = null): int`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`
- `public function stats(): array`

## `Renesans\Http\Cache\ResponseCacheOptions`

**final class** · namespace `Renesans\Http\Cache`

**Cases / Constants**

- `public const array DEFAULT_METHODS = [0 => 'GET', 1 => 'HEAD']`
- `public const array DEFAULT_STATUSES = [0 => 200, 1 => 203, 2 => 204, 3 => 300, 4 => 301, 5 => 404, 6 => 410]`

**Properties**

- `public readonly ?bool $xCacheHeader`
- `public readonly array $cacheableMethods`
- `public readonly array $cacheableStatuses`
- `public readonly bool $addXCacheHeader`
- `public readonly bool $bypassWithAuthorization`
- `public readonly bool $bypassWithCookie`
- `public readonly bool $respectCacheControl`
- `public readonly int $maxBodyBytes`
- `public readonly int $maxEntries`
- `public readonly int|float $defaultTtl`
- `public readonly int|float $ttl`
- `public readonly string $xCacheHeaderName`

**Methods**

- `public function __construct(int|float $defaultTtl = 60, array $cacheableStatuses = self::DEFAULT_STATUSES, array $cacheableMethods = self::DEFAULT_METHODS, int $maxEntries = 1000, int $maxBodyBytes = 1048576, bool $respectCacheControl = true, bool $bypassWithAuthorization = true, bool $bypassWithCookie = true, bool $addXCacheHeader = true, string $xCacheHeaderName = 'X-Cache', int|float|null $ttl = null, ?bool $xCacheHeader = null)`

## `Renesans\Http\Cache\ResponseCacheStoreInterface`

**interface** · namespace `Renesans\Http\Cache`

**Methods**

- `public function clear(): void`
- `public function count(): int`
- `public function get(string $baseKey, callable $requestValueResolver): ?Renesans\Http\Cache\CacheEntry`
- `public function getEvictionCount(): int`
- `public function getExpiredCount(): int`
- `public function put(Renesans\Http\Cache\CacheEntry $entry, int $maxEntries): bool`
- `public function removeWhere(callable $predicate): int`

## `Renesans\Http\Compression\AcceptEncoding`

**final class** · namespace `Renesans\Http\Compression`

**Methods**

- `public static function negotiate(array $headerValues, Renesans\Http\Compression\CompressionOptions $options, ?array $algorithms = null): ?Renesans\Http\Compression\CompressionAlgorithm`
- `public static function negotiateTokens(array $headerValues, array $availableTokens, array $priorityTokens): ?string`

## `Renesans\Http\Compression\CompressedStream`

**final class** · namespace `Renesans\Http\Compression`

- Реализует: `Psr\Http\Message\StreamInterface`, `Stringable`

**Methods**

- `public function __construct(Psr\Http\Message\StreamInterface $source, Renesans\Http\Compression\CompressionAlgorithm $algorithm, Renesans\Http\Compression\CompressionOptions $options, string $prefix = '')`
- `public function __toString(): string`
- `public function close(): void`
- `public function detach()`
- `public function eof(): bool`
- `public function getContents(): string`
- `public function getMetadata(?string $key = null)`
- `public function getSize(): ?int`
- `public function isReadable(): bool`
- `public function isSeekable(): bool`
- `public function isWritable(): bool`
- `public function read(int $length): string`
- `public function rewind(): void`
- `public function seek(int $offset, int $whence = SEEK_SET): void`
- `public function tell(): int`
- `public function write(string $string): int`

## `Renesans\Http\Compression\CompressionAlgorithm`

**final enum** · namespace `Renesans\Http\Compression`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function fromToken(string $token): ?Renesans\Http\Compression\CompressionAlgorithm`
- `public static function isSupportedToken(string $token): bool`
- `public function token(): string`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Http\Compression\CompressionEncoder`

**final class** · namespace `Renesans\Http\Compression`

**Methods**

- `public function __construct(Renesans\Http\Compression\CompressionAlgorithm $algorithm, Renesans\Http\Compression\CompressionOptions $options)`
- `public function close(): void`
- `public function encode(string $chunk): string`
- `public static function encodeAll(Renesans\Http\Compression\CompressionAlgorithm $algorithm, Renesans\Http\Compression\CompressionOptions $options, string $data): string`
- `public function finish(): string`

## `Renesans\Http\Compression\CompressionOptions`

**final class** · namespace `Renesans\Http\Compression`

**Cases / Constants**

- `public const array DEFAULT_ALGORITHMS = [0 => 'zstd', 1 => 'br', 2 => 'gzip', 3 => 'deflate']`
- `public const array DEFAULT_COMPRESSIBLE_TYPES = [0 => 'text/*', 1 => 'application/json', 2 => 'application/*+json', 3 => 'application/javascript', 4 => 'application/x-javascript', 5 => 'application/xml', 6 => 'application/*+xml', 7 => 'application/xhtml+xml', 8 => 'application/wasm', 9 => 'application/x-www-form-urlencoded', 10 => 'image/svg+xml', 11 => 'font/ttf', 12 => 'font/otf']`

**Properties**

- `public readonly array $algorithms`
- `public readonly array $compressibleTypes`
- `public readonly bool $addVary`
- `public readonly bool $enabled`
- `public readonly bool $weakEtag`
- `public readonly int $brotliLevel`
- `public readonly int $deflateLevel`
- `public readonly int $gzipLevel`
- `public readonly int $minSize`
- `public readonly int $zstdLevel`

**Methods**

- `public function __construct(bool $enabled = true, array $algorithms = self::DEFAULT_ALGORITHMS, int $gzipLevel = 6, int $zstdLevel = 3, int $brotliLevel = 4, int $deflateLevel = 6, int $minSize = 1024, array $compressibleTypes = self::DEFAULT_COMPRESSIBLE_TYPES, bool $addVary = true, bool $weakEtag = true)`
- `public function algorithmList(): array`
- `public function isCompressibleType(string $contentType): bool`
- `public function levelFor(Renesans\Http\Compression\CompressionAlgorithm $algorithm): int`

## `Renesans\Http\Compression\ResponseCompressor`

**final class** · namespace `Renesans\Http\Compression`

**Methods**

- `public static function transform(Psr\Http\Message\ResponseInterface $response, ?Psr\Http\Message\ServerRequestInterface $request, string $method, Renesans\Http\Compression\CompressionOptions $options): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Cors\CorsMiddleware`

**final class** · namespace `Renesans\Http\Cors`

PSR-15 CORS middleware with configurable origins (exact, "\*" or glob patterns such as "https://\*.example.com"), methods, headers, credentials, exposed headers and preflight handling.

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Http\Cors\CorsOptions|array $options = new \Renesans\Http\Cors\CorsOptions(...))`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Cors\CorsOptions`

**final class** · namespace `Renesans\Http\Cors`

**Properties**

- `public readonly ?int $maxAge`
- `public readonly array $allowedHeaders`
- `public readonly array $allowedMethods`
- `public readonly array $allowedOrigins`
- `public readonly array $exposedHeaders`
- `public readonly bool $allowCredentials`
- `public readonly bool $preflightEnabled`

**Methods**

- `public function __construct(array $allowedOrigins = [0 => '*'], array $allowedMethods = [0 => 'GET', 1 => 'HEAD', 2 => 'POST', 3 => 'PUT', 4 => 'PATCH', 5 => 'DELETE', 6 => 'OPTIONS'], array $allowedHeaders = [0 => '*'], array $exposedHeaders = [], bool $allowCredentials = false, ?int $maxAge = null, bool $preflightEnabled = true)`
- `public static function fromArray(array $options): Renesans\Http\Cors\CorsOptions`

## `Renesans\Http\Dev\ErrorRenderer`

**final class** · namespace `Renesans\Http\Dev`

Negotiates between a human-readable HTML error page (browsers) and Problem Details JSON (API clients) based on the Accept header.

- Реализует: `Renesans\Http\Dev\ErrorRendererInterface`

**Methods**

- `public function __construct(Renesans\Http\Dev\HtmlErrorRenderer $html = new \Renesans\Http\Dev\HtmlErrorRenderer(...), Renesans\Http\Dev\JsonErrorRenderer $json = new \Renesans\Http\Dev\JsonErrorRenderer(...), bool $preferHtml = false)`
- `public function render(Throwable $error, ?Psr\Http\Message\ServerRequestInterface $request = null, bool $debug = false): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Dev\ErrorRendererInterface`

**interface** · namespace `Renesans\Http\Dev`

Renders an uncaught request error into an HTTP response. Implementations receive the current debug flag explicitly so the same renderer instance can serve both development and production configurations.

**Methods**

- `public function render(Throwable $error, ?Psr\Http\Message\ServerRequestInterface $request = null, bool $debug = false): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Dev\HtmlErrorRenderer`

**final class** · namespace `Renesans\Http\Dev`

Renders an HTML error page. With debug enabled it exposes the exception, trace, masked request context, a bounded source snippet and runtime information for local development. Without debug it returns a generic page that never leaks internal details.

- Реализует: `Renesans\Http\Dev\ErrorRendererInterface`

**Methods**

- `public function __construct(?Renesans\Http\Error\ExceptionMapper $mapper = null, ?string $projectRoot = null, int $contextLines = 10)`
- `public function render(Throwable $error, ?Psr\Http\Message\ServerRequestInterface $request = null, bool $debug = false): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Dev\JsonErrorRenderer`

**final class** · namespace `Renesans\Http\Dev`

Renders errors as RFC 9457 Problem Details JSON. In production the mapper hides internal messages and never includes a trace; when debug is enabled it adds the exception class and stack trace, matching the framework's existing Problem Details behaviour.

- Реализует: `Renesans\Http\Dev\ErrorRendererInterface`

**Methods**

- `public function __construct(?Renesans\Http\Error\ExceptionMapper $mapper = null)`
- `public function render(Throwable $error, ?Psr\Http\Message\ServerRequestInterface $request = null, bool $debug = false): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Error\ExceptionMapper`

**final class** · namespace `Renesans\Http\Error`

Maps framework, validation, authentication, authorization and routing exceptions to HTTP status codes and Problem Details responses.

**Methods**

- `public function statusFor(Throwable $error): int`
- `public function toResponse(Throwable $error, bool $debug = false): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Error\ProblemDetails`

**final class** · namespace `Renesans\Http\Error`

Builds RFC 9457 Problem Details responses (application/problem+json).

**Methods**

- `public static function create(int $status, ?string $detail = null, array $errors = [], array $headers = [], ?Throwable $error = null, bool $debug = false): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Events\RequestEvent`

**abstract class** · namespace `Renesans\Http\Events`

- Реализует: `Psr\EventDispatcher\StoppableEventInterface`

**Methods**

- `public function __construct(Psr\Http\Message\ServerRequestInterface $request)`
- `public function getRequest(): Psr\Http\Message\ServerRequestInterface`
- `public function getRequestId(): ?string`
- `public function getRoute(): string`
- `public function isPropagationStopped(): bool`
- `public function stopPropagation(): void`

## `Renesans\Http\Events\RequestFailed`

**final class** · namespace `Renesans\Http\Events`

- Наследует: `Renesans\Http\Events\RequestEvent`
- Реализует: `Psr\EventDispatcher\StoppableEventInterface`

**Cases / Constants**

- `public const string NAME = 'http.request_failed'`

**Methods**

- `public function __construct(Psr\Http\Message\ServerRequestInterface $request, Throwable $error, ?Psr\Http\Message\ResponseInterface $response = null)`
- `public function getError(): Throwable`
- `public function getResponse(): ?Psr\Http\Message\ResponseInterface`
- `public function name(): string`

## `Renesans\Http\Events\RequestHandled`

**final class** · namespace `Renesans\Http\Events`

- Наследует: `Renesans\Http\Events\RequestEvent`
- Реализует: `Psr\EventDispatcher\StoppableEventInterface`

**Cases / Constants**

- `public const string NAME = 'http.request_handled'`

**Methods**

- `public function __construct(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Message\ResponseInterface $response)`
- `public function getResponse(): Psr\Http\Message\ResponseInterface`
- `public function name(): string`

## `Renesans\Http\Events\RequestReceived`

**final class** · namespace `Renesans\Http\Events`

- Наследует: `Renesans\Http\Events\RequestEvent`
- Реализует: `Psr\EventDispatcher\StoppableEventInterface`

**Cases / Constants**

- `public const string NAME = 'http.request_received'`

**Methods**

- `public function __construct(Psr\Http\Message\ServerRequestInterface $request)`
- `public function name(): string`

## `Renesans\Http\Exception\BadRequestException`

**class** · namespace `Renesans\Http\Exception`

- Наследует: `Renesans\Http\Exception\HttpException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Bad Request', array $headers = [], ?Throwable $previous = null)`

## `Renesans\Http\Exception\HttpException`

**class** · namespace `Renesans\Http\Exception`

Base HTTP exception carrying a status code and optional response headers.

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(int $statusCode, string $message = '', array $headers = [], ?Throwable $previous = null)`
- `public function getHeaders(): array`
- `public function getStatusCode(): int`

## `Renesans\Http\Exception\MethodNotAllowedException`

**class** · namespace `Renesans\Http\Exception`

- Наследует: `Renesans\Http\Exception\HttpException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(array $allowedMethods = [], string $message = 'Method Not Allowed', ?Throwable $previous = null)`
- `public function getAllowedMethods(): array`

## `Renesans\Http\Exception\NotAcceptableException`

**class** · namespace `Renesans\Http\Exception`

- Наследует: `Renesans\Http\Exception\HttpException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Not Acceptable', array $headers = [], ?Throwable $previous = null)`

## `Renesans\Http\Exception\NotFoundException`

**class** · namespace `Renesans\Http\Exception`

- Наследует: `Renesans\Http\Exception\HttpException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Not Found', array $headers = [], ?Throwable $previous = null)`

## `Renesans\Http\Exception\UnprocessableEntityException`

**class** · namespace `Renesans\Http\Exception`

- Наследует: `Renesans\Http\Exception\HttpException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Unprocessable Content', array $headers = [], ?Throwable $previous = null)`

## `Renesans\Http\Exception\UnsupportedMediaTypeException`

**class** · namespace `Renesans\Http\Exception`

- Наследует: `Renesans\Http\Exception\HttpException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Unsupported Media Type', array $headers = [], ?Throwable $previous = null)`

## `Renesans\Http\HttpServer`

**final class** · namespace `Renesans\Http`

**Methods**

- `public function __construct(string $address = '127.0.0.1:0', ?Renesans\Server\ServerOptions $serverOptions = null, ?Renesans\EventLoop\EventLoop $loop = null, ?Renesans\Http\HttpServerOptions $options = null, ?Renesans\Http\RequestScopeInterface $requestScope = null, ?Psr\EventDispatcher\EventDispatcherInterface $eventDispatcher = null)`
- `public function getAddress(): string`
- `public function getConnectionCount(): int`
- `public function getErrorRenderer(): ?Renesans\Http\Dev\ErrorRendererInterface`
- `public function getEventDispatcher(): ?Psr\EventDispatcher\EventDispatcherInterface`
- `public function getHost(): string`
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
- `public readonly int $maxRequestLineBytes`
- `public readonly int $readChunkSize`

**Methods**

- `public function __construct(int $maxRequestLineBytes = 8192, int $maxHeaderBytes = 65536, int $maxHeaderCount = 100, int $maxBodyBytes = 16777216, float $keepAliveTimeout = 30.0, int $readChunkSize = 8192, bool $includeDateHeader = true, bool $http2Enabled = true, int $http2MaxConcurrentStreams = 100, int $http2MaxFrameSize = 16384, int $http2InitialWindowSize = 65535, Renesans\Http\Compression\CompressionOptions $compression = new \Renesans\Http\Compression\CompressionOptions(...), float $requestHeaderTimeout = 10.0, float $requestBodyTimeout = 30.0, int $maxLeadingEmptyLines = 8)`

## `Renesans\Http\Maintenance\MaintenanceMiddleware`

**final class** · namespace `Renesans\Http\Maintenance`

PSR-15 maintenance mode gate. When maintenance is enabled, requests receive 503 with Retry-After and Cache-Control: no-store. Bypass is available for allowlisted IP/CIDR addresses (optionally resolving clients behind trusted proxies), a shared secret supplied via header, query or cookie, health paths and exceptPaths. Upgrade handshakes also pass through this middleware and are rejected during maintenance unless their path is explicitly excepted.

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Http\Maintenance\MaintenanceMode $mode, ?Renesans\Http\Maintenance\MaintenanceOptions $options = null)`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Maintenance\MaintenanceMode`

**final class** · namespace `Renesans\Http\Maintenance`

Maintenance mode flag backed by an explicit boolean, a flag file or a resolver. Resolution priority: resolver, then flag file, then the explicit boolean. enable()/disable() update the runtime flag and, when a flag file is set, create or remove that file.

**Methods**

- `public function __construct(bool $enabled = false, ?string $flagFile = null, ?callable $resolver = null)`
- `public function disable(): void`
- `public function enable(): void`
- `public function flagFile(): ?string`
- `public static function fromFlagFile(string $path): Renesans\Http\Maintenance\MaintenanceMode`
- `public static function fromResolver(callable $resolver, bool $enabled = false): Renesans\Http\Maintenance\MaintenanceMode`
- `public function isEnabled(): bool`

## `Renesans\Http\Maintenance\MaintenanceOptions`

**final readonly class** · namespace `Renesans\Http\Maintenance`

Configuration for MaintenanceMiddleware.

**Properties**

- `public readonly ?string $retryAfterDate`
- `public readonly ?string $secret`
- `public readonly array $allowIps`
- `public readonly array $exceptPaths`
- `public readonly array $trustedProxies`
- `public readonly int $retryAfterSeconds`
- `public readonly string $message`
- `public readonly string $secretCookie`
- `public readonly string $secretHeader`
- `public readonly string $secretQuery`
- `public readonly string $title`

**Methods**

- `public function __construct(string|int $retryAfter = 3600, array $allowIps = [], array $trustedProxies = [], ?string $secret = null, string $secretHeader = 'X-Maintenance-Secret', string $secretQuery = 'maintenance_secret', string $secretCookie = 'maintenance_secret', array $exceptPaths = [0 => '/health', 1 => '/health/*'], string $title = 'Service Unavailable', string $message = 'The service is temporarily unavailable for maintenance. Please try again later.')`
- `public function retryAfterHeader(): string`

## `Renesans\Http\MiddlewareDispatcher`

**final class** · namespace `Renesans\Http`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(Psr\Http\Server\RequestHandlerInterface|callable $handler)`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function withAddedMiddleware(Psr\Http\Server\MiddlewareInterface|callable $middleware): Renesans\Http\MiddlewareDispatcher` — Appends middleware to the end of the chain, making it innermost next to the handler.
- `public function withMiddleware(Psr\Http\Server\MiddlewareInterface|callable ...$middleware): Renesans\Http\MiddlewareDispatcher` — Prepends middleware so that the passed middleware are outermost and the first one runs first.

## `Renesans\Http\Multipart\MalformedMultipartException`

**final class** · namespace `Renesans\Http\Multipart`

- Наследует: `Renesans\Http\Exception\BadRequestException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Malformed multipart/form-data payload', ?Throwable $previous = null)`

## `Renesans\Http\Multipart\MultipartLimitExceededException`

**final class** · namespace `Renesans\Http\Multipart`

- Наследует: `Renesans\Http\Exception\HttpException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Multipart payload limit exceeded')`

## `Renesans\Http\Multipart\MultipartParser`

**final class** · namespace `Renesans\Http\Multipart`

Streaming-independent (in-memory) parser for multipart/form-data payloads. Supports nested field names (field\[\], field\[key\]), multiple files, binary content, filename sanitization and configurable resource limits.

**Methods**

- `public function __construct(int $maxParts = 1000, int $maxPartHeaderBytes = 16384, ?int $maxFileBytes = null, ?int $maxFieldBytes = null)`
- `public static function extractBoundary(string $contentType): ?string`
- `public static function isMultipartFormData(string $contentType): bool`
- `public function parse(string $contentType, string $body): Renesans\Http\Multipart\MultipartResult`

## `Renesans\Http\Multipart\MultipartResult`

**final class** · namespace `Renesans\Http\Multipart`

**Methods**

- `public function __construct(array $fields, array $files)`
- `public function getFields(): array`
- `public function getFiles(): array`

## `Renesans\Http\PushRequest`

**final class** · namespace `Renesans\Http`

**Properties**

- `public readonly array $headers`
- `public readonly string $method`
- `public readonly string $path`

**Methods**

- `public function __construct(string $path, string $method = 'GET', array $headers = [])`

## `Renesans\Http\RequestScopeInterface`

**interface** · namespace `Renesans\Http`

Runs a single HTTP request inside an isolated request scope. The HTTP layer invokes run() once for every HTTP/1.1 request (including each request on a keep-alive connection), for every HTTP/2 stream, for every pushed stream and for upgrade handlers. Implementations must release all request-scoped resources before run() returns or throws, including when the callback fails.

**Methods**

- `public function run(callable $callback): mixed`

## `Renesans\Http\Router`

**final class** · namespace `Renesans\Http`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(Psr\Http\Server\RequestHandlerInterface|callable|null $notFoundHandler = null, ?Renesans\Http\Routing\ControllerResolver $controllerResolver = null, ?Renesans\Http\Routing\ArgumentResolver $argumentResolver = null, ?Renesans\Http\Serialization\ContentNegotiator $contentNegotiator = null)`
- `public function addRoute(string $method, string $path, Psr\Http\Server\RequestHandlerInterface|callable|array $handler, Psr\Http\Server\MiddlewareInterface|callable|array $middleware = []): Renesans\Http\Router`
- `public function any(string $path, Psr\Http\Server\RequestHandlerInterface|callable|array $handler, Psr\Http\Server\MiddlewareInterface|callable|array $middleware = []): Renesans\Http\Router`
- `public function delete(string $path, Psr\Http\Server\RequestHandlerInterface|callable|array $handler, Psr\Http\Server\MiddlewareInterface|callable|array $middleware = []): Renesans\Http\Router`
- `public function get(string $path, Psr\Http\Server\RequestHandlerInterface|callable|array $handler, Psr\Http\Server\MiddlewareInterface|callable|array $middleware = []): Renesans\Http\Router`
- `public function getArgumentResolver(): Renesans\Http\Routing\ArgumentResolver`
- `public function getContentNegotiator(): Renesans\Http\Serialization\ContentNegotiator`
- `public function getControllerResolver(): Renesans\Http\Routing\ControllerResolver`
- `public function getServiceResolver(): ?Renesans\Http\Routing\ServiceResolverInterface`
- `public function group(string $prefix, callable $routes, Psr\Http\Server\MiddlewareInterface|callable|array $middleware = [], string $namePrefix = ''): Renesans\Http\Router` — Registers a group of routes with a shared prefix, middleware and name prefix. The third argument accepts either middleware (single/list) or an options array with keys "middleware", "name"/"namePrefix"/"as".
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function head(string $path, Psr\Http\Server\RequestHandlerInterface|callable|array $handler, Psr\Http\Server\MiddlewareInterface|callable|array $middleware = []): Renesans\Http\Router`
- `public function middleware(Psr\Http\Server\MiddlewareInterface|callable|array ...$middleware): Renesans\Http\Router`
- `public function name(string $name): Renesans\Http\Router`
- `public function options(string $path, Psr\Http\Server\RequestHandlerInterface|callable|array $handler, Psr\Http\Server\MiddlewareInterface|callable|array $middleware = []): Renesans\Http\Router`
- `public function patch(string $path, Psr\Http\Server\RequestHandlerInterface|callable|array $handler, Psr\Http\Server\MiddlewareInterface|callable|array $middleware = []): Renesans\Http\Router`
- `public function post(string $path, Psr\Http\Server\RequestHandlerInterface|callable|array $handler, Psr\Http\Server\MiddlewareInterface|callable|array $middleware = []): Renesans\Http\Router`
- `public function put(string $path, Psr\Http\Server\RequestHandlerInterface|callable|array $handler, Psr\Http\Server\MiddlewareInterface|callable|array $middleware = []): Renesans\Http\Router`
- `public function route(string $name, array $parameters = [], array $query = []): string` — Generates a URL path for a named route, substituting route parameters and appending any remaining parameters (plus explicit $query) as query string.
- `public function routeExists(string $name): bool`
- `public function setArgumentResolver(Renesans\Http\Routing\ArgumentResolver $resolver): Renesans\Http\Router`
- `public function setBodyMapper(mixed $bodyMapper): Renesans\Http\Router`
- `public function setContentNegotiator(Renesans\Http\Serialization\ContentNegotiator $negotiator): Renesans\Http\Router`
- `public function setControllerResolver(Renesans\Http\Routing\ControllerResolver $resolver): Renesans\Http\Router`
- `public function setMethodNotAllowedHandler(Psr\Http\Server\RequestHandlerInterface|callable|null $handler): Renesans\Http\Router`
- `public function setNotFoundHandler(Psr\Http\Server\RequestHandlerInterface|callable $handler): Renesans\Http\Router`
- `public function setServiceResolver(?Renesans\Http\Routing\ServiceResolverInterface $resolver): Renesans\Http\Router`
- `public function setValidator(mixed $validator): Renesans\Http\Router`
- `public function throwHttpExceptions(bool $enabled = true): Renesans\Http\Router`

## `Renesans\Http\Routing\ArgumentResolver`

**final class** · namespace `Renesans\Http\Routing`

Resolves controller arguments from the current request: - route parameters (with scalar casting) and query parameters, - ServerRequestInterface / UriInterface instances, - services from an optional ServiceResolverInterface, - DTOs mapped from the request body via an optional body mapper (duck-typed Renesans\\Serializer\\RequestMapper is supported), with optional payload validation.

**Methods**

- `public function __construct(mixed $bodyMapper = null, mixed $validator = null, ?Renesans\Http\Routing\ServiceResolverInterface $services = null)`
- `public function getBodyMapper(): mixed`
- `public function getServiceResolver(): ?Renesans\Http\Routing\ServiceResolverInterface`
- `public function getValidator(): mixed`
- `public function resolve(ReflectionFunctionAbstract $function, Psr\Http\Message\ServerRequestInterface $request): array`
- `public function setBodyMapper(mixed $bodyMapper): Renesans\Http\Routing\ArgumentResolver`
- `public function setServiceResolver(?Renesans\Http\Routing\ServiceResolverInterface $services): Renesans\Http\Routing\ArgumentResolver`
- `public function setValidator(mixed $validator): Renesans\Http\Routing\ArgumentResolver`

## `Renesans\Http\Routing\BodyMapperInterface`

**interface** · namespace `Renesans\Http\Routing`

Maps a request body to a typed DTO. Renesans\\Serializer\\RequestMapper matches this method signature and can be passed directly as a duck-typed mapper.

**Methods**

- `public function map(Psr\Http\Message\ServerRequestInterface $request, string $class): object`

## `Renesans\Http\Routing\ControllerResolver`

**final class** · namespace `Renesans\Http\Routing`

Resolves callables, \[ClassName::class, 'method'\] pairs and "Class@method" strings into an invokable controller plus its reflection metadata.

**Methods**

- `public function __construct(?Renesans\Http\Routing\ServiceResolverInterface $services = null)`
- `public function getServiceResolver(): ?Renesans\Http\Routing\ServiceResolverInterface`
- `public function resolve(Psr\Http\Server\RequestHandlerInterface|callable|array $handler): Renesans\Http\Routing\ResolvedController`
- `public function setServiceResolver(?Renesans\Http\Routing\ServiceResolverInterface $services): Renesans\Http\Routing\ControllerResolver`

## `Renesans\Http\Routing\Exception\ArgumentResolutionException`

**final class** · namespace `Renesans\Http\Routing\Exception`

- Наследует: `Renesans\Http\Exception\BadRequestException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public static function forParameter(string $name, string $reason, ?Throwable $previous = null): Renesans\Http\Routing\Exception\ArgumentResolutionException`

## `Renesans\Http\Routing\Exception\ControllerResolutionException`

**final class** · namespace `Renesans\Http\Routing\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public static function forHandler(mixed $handler, string $reason): Renesans\Http\Routing\Exception\ControllerResolutionException`

## `Renesans\Http\Routing\Exception\RouteNotFoundException`

**final class** · namespace `Renesans\Http\Routing\Exception`

- Наследует: `Renesans\Http\Exception\NotFoundException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public static function forName(string $name): Renesans\Http\Routing\Exception\RouteNotFoundException`

## `Renesans\Http\Routing\PayloadValidatorInterface`

**interface** · namespace `Renesans\Http\Routing`

Validates a mapped request payload. Renesans\\Validation\\Validator::validateOrThrow() matches this contract and can be passed as a duck-typed validator.

**Methods**

- `public function validate(object $payload): void`

## `Renesans\Http\Routing\ResolvedController`

**final class** · namespace `Renesans\Http\Routing`

**Methods**

- `public function __construct(ReflectionFunctionAbstract $reflection, Closure $invoker)`
- `public function getReflection(): ReflectionFunctionAbstract`
- `public function invoke(array $arguments): mixed`

## `Renesans\Http\Routing\ServiceResolverInterface`

**interface** · namespace `Renesans\Http\Routing`

Minimal service locator contract used by controller and argument resolution. It intentionally does not depend on PSR-11 so the HTTP package stays standalone.

**Methods**

- `public function get(string $id): mixed`
- `public function has(string $id): bool`

## `Renesans\Http\Serialization\CallbackFormatter`

**final class** · namespace `Renesans\Http\Serialization`

Adapter for a custom serializer (for example an XML formatter built on Renesans\\Serializer\\Normalizer + Renesans\\Serializer\\XmlEncoder).

- Реализует: `Renesans\Http\Serialization\PayloadFormatterInterface`

**Methods**

- `public function __construct(string $mediaType, callable $callback)`
- `public function format(mixed $value, callable $normalize): string`
- `public function mediaType(): string`

## `Renesans\Http\Serialization\ContentNegotiator`

**final class** · namespace `Renesans\Http\Serialization`

Negotiates the response representation from Accept and serializes handler results (arrays, DTOs, JsonSerializable, scalars, null). JSON always works out of the box; XML (or any other media type) is enabled by passing a PayloadFormatterInterface, e.g. an adapter around Renesans\\Serializer.

**Methods**

- `public function __construct(mixed $normalizer = null, ?Renesans\Http\Serialization\PayloadFormatterInterface $xmlFormatter = null)`
- `public function negotiate(string $acceptHeader): string` — Returns the canonical media type that should be produced for the given Accept header, or throws NotAcceptableException (406).
- `public function normalize(mixed $value, bool $xml = false): mixed`
- `public function toResponse(mixed $result, ?Psr\Http\Message\ServerRequestInterface $request = null, int $status = 200): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Serialization\DefaultPayloadNormalizer`

**final class** · namespace `Renesans\Http\Serialization`

Dependency-free normalizer for arrays, scalars, JsonSerializable values, dates, enums, traversables and plain DTOs with public properties.

- Реализует: `Renesans\Http\Serialization\PayloadNormalizerInterface`

**Methods**

- `public function normalize(mixed $value, bool $xml = false): mixed`

## `Renesans\Http\Serialization\JsonFormatter`

**final class** · namespace `Renesans\Http\Serialization`

- Реализует: `Renesans\Http\Serialization\PayloadFormatterInterface`

**Methods**

- `public function format(mixed $value, callable $normalize): string`
- `public function mediaType(): string`

## `Renesans\Http\Serialization\PayloadFormatterInterface`

**interface** · namespace `Renesans\Http\Serialization`

**Methods**

- `public function format(mixed $value, callable $normalize): string`
- `public function mediaType(): string` — Canonical media type produced by this formatter, e.g. application/xml.

## `Renesans\Http\Serialization\PayloadNormalizerInterface`

**interface** · namespace `Renesans\Http\Serialization`

**Methods**

- `public function normalize(mixed $value, bool $xml = false): mixed`

## `Renesans\Http\Serialization\SerializationException`

**final class** · namespace `Renesans\Http\Serialization`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Http\Sse\SseEvent`

**final readonly class** · namespace `Renesans\Http\Sse`

Immutable Server-Sent Event according to the WHATWG EventSource format.

**Properties**

- `public readonly ?int $retry`
- `public readonly ?string $comment`
- `public readonly ?string $event`
- `public readonly ?string $id`
- `public readonly string $data`

**Methods**

- `public function __construct(string $data = '', ?string $id = null, ?string $event = null, ?int $retry = null, ?string $comment = null)`
- `public static function comment(string $comment): Renesans\Http\Sse\SseEvent`
- `public function format(): string` — Serializes the event including the terminating blank line.
- `public static function json(array $payload, ?string $event = null, ?string $id = null, ?int $retry = null): Renesans\Http\Sse\SseEvent`
- `public static function message(string $data, ?string $event = null, ?string $id = null, ?int $retry = null): Renesans\Http\Sse\SseEvent`

## `Renesans\Http\Sse\SseResponse`

**final class** · namespace `Renesans\Http\Sse`

Factory and helpers for Server-Sent Events responses.

**Cases / Constants**

- `public const string CONTENT_TYPE = 'text/event-stream'`

**Methods**

- `public static function create(Traversable|callable|array $events, array $headers = []): Psr\Http\Message\ResponseInterface`
- `public static function encode(Traversable|callable|array $events): Generator`
- `public static function fromRequest(Psr\Http\Message\ServerRequestInterface $request, Traversable|callable|array $events, array $headers = []): Psr\Http\Message\ResponseInterface`
- `public static function lastEventId(Psr\Http\Message\ServerRequestInterface $request): ?string`

## `Renesans\Http\StaticFileHandler`

**final class** · namespace `Renesans\Http`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(string $rootDirectory, ?Psr\Http\Server\RequestHandlerInterface $fallback = null, string $indexFile = 'index.html', ?Renesans\Http\StaticFileHandlerOptions $options = null)`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\StaticFileHandlerOptions`

**final class** · namespace `Renesans\Http`

**Cases / Constants**

- `public const array DEFAULT_PRECOMPRESSED_ENCODINGS = [0 => 'br', 1 => 'zstd', 2 => 'gzip']`

**Properties**

- `public readonly ?int $staleWhileRevalidate`
- `public readonly array $extraCacheControl`
- `public readonly array $precompressedEncodings`
- `public readonly bool $conditionalRequests`
- `public readonly bool $etag`
- `public readonly bool $immutable`
- `public readonly bool $lastModified`
- `public readonly bool $noCache`
- `public readonly bool $noStore`
- `public readonly bool $private`
- `public readonly bool $public`
- `public readonly bool $servePrecompressed`
- `public readonly bool $varyAcceptEncoding`
- `public readonly int $maxAge`
- `public readonly string $errorCacheControl`

**Methods**

- `public function __construct(int $maxAge = 3600, bool $public = true, bool $private = false, bool $immutable = false, bool $noCache = false, bool $noStore = false, ?int $staleWhileRevalidate = null, array $extraCacheControl = [], bool $etag = true, bool $lastModified = true, bool $conditionalRequests = true, bool $varyAcceptEncoding = true, bool $servePrecompressed = true, array $precompressedEncodings = self::DEFAULT_PRECOMPRESSED_ENCODINGS, string $errorCacheControl = 'no-store')`
- `public function cacheControlHeader(): string`

## `Renesans\Http\StreamingBody`

**final class** · namespace `Renesans\Http`

- Реализует: `Psr\Http\Message\StreamInterface`, `Stringable`

**Methods**

- `public function __construct(mixed $source)`
- `public function __toString(): string`
- `public function close(): void`
- `public function detach()`
- `public function eof(): bool`
- `public function getContents(): string`
- `public function getMetadata(?string $key = null)`
- `public function getSize(): ?int`
- `public function isReadable(): bool`
- `public function isSeekable(): bool`
- `public function isWritable(): bool`
- `public function read(int $length): string`
- `public function rewind(): void`
- `public function seek(int $offset, int $whence = SEEK_SET): void`
- `public function tell(): int`
- `public function write(string $string): int`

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

## `Renesans\Http\Versioning\ApiDeprecation`

**final readonly class** · namespace `Renesans\Http\Versioning`

Deprecation metadata (RFC 8594 / RFC 9745 style headers) for an API version or an individual endpoint.

**Cases / Constants**

- `public const string HEADER_DEPRECATION = 'Deprecation'`
- `public const string HEADER_LINK = 'Link'`
- `public const string HEADER_SUNSET = 'Sunset'`
- `public const string HEADER_WARNING = 'Warning'`

**Properties**

- `public readonly ?string $link`
- `public readonly ?string $since`
- `public readonly ?string $sunset`
- `public readonly ?string $warning`

**Methods**

- `public function __construct(?string $sunset = null, ?string $link = null, ?string $warning = null, ?string $since = null)`
- `public static function fromArray(array $config): Renesans\Http\Versioning\ApiDeprecation`
- `public function headers(string $subject = 'This API endpoint'): array`
- `public static function until(?string $sunset, ?string $link = null, ?string $warning = null): Renesans\Http\Versioning\ApiDeprecation`

## `Renesans\Http\Versioning\ApiVersion`

**final readonly class** · namespace `Renesans\Http\Versioning`

- Реализует: `JsonSerializable`, `Stringable`

**Properties**

- `public readonly int $major`
- `public readonly int $minor`
- `public readonly int $patch`

**Methods**

- `public function __construct(int $major, int $minor = 0, int $patch = 0)`
- `public function __toString(): string`
- `public function compareTo(Renesans\Http\Versioning\ApiVersion $other): int`
- `public function equals(Renesans\Http\Versioning\ApiVersion $other): bool`
- `public function isAtLeast(Renesans\Http\Versioning\ApiVersion $other): bool`
- `public function isGreaterThan(Renesans\Http\Versioning\ApiVersion $other): bool`
- `public function isLessThan(Renesans\Http\Versioning\ApiVersion $other): bool`
- `public function jsonSerialize(): string`
- `public static function parse(string $version): Renesans\Http\Versioning\ApiVersion`
- `public function toShortString(): string`
- `public function toString(): string`
- `public static function tryParse(string $version): ?Renesans\Http\Versioning\ApiVersion`

## `Renesans\Http\Versioning\ApiVersionMiddleware`

**final class** · namespace `Renesans\Http\Versioning`

Resolves the requested API version, rejects invalid/unsupported versions with Problem Details, stores the version in a request attribute, adds the X-API-Version response header and emits deprecation headers for deprecated versions.

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Http\Versioning\ApiVersionMiddlewareOptions|array|null $options = null, Renesans\Http\Versioning\ApiVersionResolverInterface|callable|null $resolver = null)`
- `public function options(): Renesans\Http\Versioning\ApiVersionMiddlewareOptions`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Versioning\ApiVersionMiddlewareOptions`

**final readonly class** · namespace `Renesans\Http\Versioning`

**Properties**

- `public readonly ?Renesans\Http\Versioning\ApiVersion $defaultVersion`
- `public readonly array $deprecated`
- `public readonly array $supported`
- `public readonly bool $addHeaderToResponses`
- `public readonly bool $enabled`
- `public readonly int $invalidFormatStatus`
- `public readonly int $unsupportedStatus`
- `public readonly string $attributeName`
- `public readonly string $responseHeaderName`

**Methods**

- `public function __construct(array $supported = [], array $deprecated = [], Renesans\Http\Versioning\ApiVersion|string|null $defaultVersion = null, string $attributeName = 'api_version', string $responseHeaderName = 'X-API-Version', int $unsupportedStatus = 406, int $invalidFormatStatus = 400, bool $enabled = true, bool $addHeaderToResponses = true)`
- `public function deprecationFor(Renesans\Http\Versioning\ApiVersion $version): ?Renesans\Http\Versioning\ApiDeprecation`
- `public static function fromArray(array $options): Renesans\Http\Versioning\ApiVersionMiddlewareOptions`
- `public function isSupported(Renesans\Http\Versioning\ApiVersion $version): bool`
- `public function supportedVersionStrings(): array`

## `Renesans\Http\Versioning\ApiVersionResolution`

**final readonly class** · namespace `Renesans\Http\Versioning`

**Properties**

- `public readonly ?Renesans\Http\Versioning\ApiVersion $version`
- `public readonly ?Renesans\Http\Versioning\ApiVersionSource $source`
- `public readonly ?string $error`
- `public readonly ?string $raw`

**Methods**

- `public function __construct(?Renesans\Http\Versioning\ApiVersion $version = null, ?Renesans\Http\Versioning\ApiVersionSource $source = null, ?string $raw = null, ?string $error = null)`
- `public static function found(Renesans\Http\Versioning\ApiVersion $version, Renesans\Http\Versioning\ApiVersionSource $source, ?string $raw = null): Renesans\Http\Versioning\ApiVersionResolution`
- `public function hasVersion(): bool`
- `public static function invalid(Renesans\Http\Versioning\ApiVersionSource $source, string $raw, string $error): Renesans\Http\Versioning\ApiVersionResolution`
- `public function isValid(): bool`
- `public static function none(): Renesans\Http\Versioning\ApiVersionResolution`

## `Renesans\Http\Versioning\ApiVersionResolver`

**final class** · namespace `Renesans\Http\Versioning`

Resolves the requested API version from the configured sources in priority order: X-API-Version header, Accept media type parameter (version=...), and path prefix (/v1, /api/v1, configurable).

- Реализует: `Renesans\Http\Versioning\ApiVersionResolverInterface`

**Cases / Constants**

- `public const array DEFAULT_PATH_PATTERNS = [0 => '/api/v{version}', 1 => '/v{version}']`
- `public const array DEFAULT_PRIORITY = [0 => Renesans\Http\Versioning\ApiVersionSource::Header ('header'), 1 => Renesans\Http\Versioning\ApiVersionSource::Accept ('accept'), 2 => Renesans\Http\Versioning\ApiVersionSource::Path ('path')]`

**Methods**

- `public function __construct(array $priority = self::DEFAULT_PRIORITY, string $headerName = 'X-API-Version', string $acceptParameter = 'version', array $pathPatterns = self::DEFAULT_PATH_PATTERNS)`
- `public function resolve(Psr\Http\Message\ServerRequestInterface $request): Renesans\Http\Versioning\ApiVersionResolution`

## `Renesans\Http\Versioning\ApiVersionResolverInterface`

**interface** · namespace `Renesans\Http\Versioning`

**Methods**

- `public function resolve(Psr\Http\Message\ServerRequestInterface $request): Renesans\Http\Versioning\ApiVersionResolution`

## `Renesans\Http\Versioning\ApiVersionSource`

**final enum** · namespace `Renesans\Http\Versioning`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Http\Versioning\DeprecationHeaders`

**final class** · namespace `Renesans\Http\Versioning`

Helper for applying deprecation headers to an individual response.

**Methods**

- `public static function apply(Psr\Http\Message\ResponseInterface $response, Renesans\Http\Versioning\ApiDeprecation|array $deprecation, string $subject = 'This API endpoint'): Psr\Http\Message\ResponseInterface`
- `public static function forVersion(Psr\Http\Message\ResponseInterface $response, string $version, Renesans\Http\Versioning\ApiDeprecation|array $deprecation): Psr\Http\Message\ResponseInterface`
- `public static function headers(Renesans\Http\Versioning\ApiDeprecation|array $deprecation, string $subject = 'This API endpoint'): array`

## `Renesans\Http\Versioning\DeprecationMiddleware`

**final class** · namespace `Renesans\Http\Versioning`

Adds Deprecation/Sunset/Link/Warning headers to responses for selected endpoints (path patterns, HTTP methods and/or an arbitrary predicate such as a route name attribute).

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Http\Versioning\ApiDeprecation|array $deprecation, array $paths = [0 => '*'], array $methods = [], ?callable $predicate = null, string $subject = 'This API endpoint')`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

