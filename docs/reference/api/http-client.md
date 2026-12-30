# Пакет `renesans/http-client`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Http\Client`, `Renesans\Http\Client\Exception`. Публичных типов: 7.

## `Renesans\Http\Client\Exception\HttpClientException`

**class** · namespace `Renesans\Http\Client\Exception`

- Наследует: `RuntimeException`
- Реализует: `Psr\Http\Client\ClientExceptionInterface`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Http\Client\Exception\NetworkException`

**class** · namespace `Renesans\Http\Client\Exception`

- Наследует: `Renesans\Http\Client\Exception\HttpClientException`
- Реализует: `Psr\Http\Client\ClientExceptionInterface`, `Psr\Http\Client\NetworkExceptionInterface`, `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message, Psr\Http\Message\RequestInterface $request, ?Throwable $previous = null)`
- `public function getRequest(): Psr\Http\Message\RequestInterface`

## `Renesans\Http\Client\Exception\RequestException`

**class** · namespace `Renesans\Http\Client\Exception`

- Наследует: `Renesans\Http\Client\Exception\HttpClientException`
- Реализует: `Psr\Http\Client\ClientExceptionInterface`, `Psr\Http\Client\RequestExceptionInterface`, `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message, Psr\Http\Message\RequestInterface $request, ?Throwable $previous = null)`
- `public function getRequest(): Psr\Http\Message\RequestInterface`

## `Renesans\Http\Client\Exception\TimeoutException`

**final class** · namespace `Renesans\Http\Client\Exception`

- Наследует: `Renesans\Http\Client\Exception\NetworkException`
- Реализует: `Psr\Http\Client\ClientExceptionInterface`, `Psr\Http\Client\NetworkExceptionInterface`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Http\Client\Exception\TooManyRedirectsException`

**final class** · namespace `Renesans\Http\Client\Exception`

- Наследует: `Renesans\Http\Client\Exception\HttpClientException`
- Реализует: `Psr\Http\Client\ClientExceptionInterface`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Http\Client\HttpClient`

**final class** · namespace `Renesans\Http\Client`

- Реализует: `Psr\Http\Client\ClientInterface`

**Methods**

- `public function __construct(?Renesans\Http\Client\HttpClientOptions $options = null, ?Renesans\EventLoop\EventLoop $loop = null)`
- `public function close(): void`
- `public function getOptions(): Renesans\Http\Client\HttpClientOptions`
- `public function onPush(?callable $handler): Renesans\Http\Client\HttpClient`
- `public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function setPushHandler(?callable $handler): Renesans\Http\Client\HttpClient`
- `public function withOptions(Renesans\Http\Client\HttpClientOptions $options): Renesans\Http\Client\HttpClient` — Creates an independent client instance using the same event loop and the supplied options. The caller owns the returned client and should close it.

## `Renesans\Http\Client\HttpClientOptions`

**final class** · namespace `Renesans\Http\Client`

**Properties**

- `public readonly ?Closure $addressFilter` — Optional connection-time address filter: receives the resolved IP literal (the exact address that will be used for the TCP connect) and returns true to allow it. Returning false or throwing aborts the connection. When set, host names are always resolved and pinned to the validated address.
- `public readonly ?string $acceptEncoding`
- `public readonly ?string $caFile`
- `public readonly ?string $caPath`
- `public readonly ?string $dnsNameserver`
- `public readonly ?string $userAgent`
- `public readonly array $defaultHeaders`
- `public readonly array $sensitiveHeaders`
- `public readonly bool $allowSelfSigned`
- `public readonly bool $asyncDns`
- `public readonly bool $bufferRequestBodies`
- `public readonly bool $decompress`
- `public readonly bool $followRedirects`
- `public readonly bool $h2c`
- `public readonly bool $h2cUpgrade`
- `public readonly bool $http2`
- `public readonly bool $http2Push`
- `public readonly bool $keepAlive`
- `public readonly bool $verifyPeer`
- `public readonly bool $verifyPeerName`
- `public readonly float $connectTimeout`
- `public readonly float $dnsTimeout`
- `public readonly float $idleSweepInterval`
- `public readonly float $idleTimeout`
- `public readonly float $requestTimeout`
- `public readonly int $maxConnectionsPerOrigin`
- `public readonly int $maxConnectionsTotal`
- `public readonly int $maxHeaderBytes`
- `public readonly int $maxIdleConnectionsPerOrigin`
- `public readonly int $maxRedirects`
- `public readonly int $maxResponseBytes`
- `public readonly int $responseBufferThreshold`

**Methods**

- `public function __construct(float $connectTimeout = 5.0, float $requestTimeout = 30.0, float $idleTimeout = 30.0, int $maxRedirects = 10, bool $followRedirects = true, int $maxHeaderBytes = 65536, int $maxResponseBytes = 16777216, bool $decompress = true, bool $keepAlive = true, int $maxIdleConnectionsPerOrigin = 64, ?string $userAgent = 'Renesans HttpClient/0.1', array $defaultHeaders = [], bool $verifyPeer = true, bool $verifyPeerName = true, bool $allowSelfSigned = false, ?string $caFile = null, ?string $caPath = null, bool $http2 = true, bool $h2c = false, bool $h2cUpgrade = false, bool $bufferRequestBodies = false, int $responseBufferThreshold = 8192, bool $http2Push = false, ?string $acceptEncoding = null, int $maxConnectionsPerOrigin = 64, int $maxConnectionsTotal = 256, float $idleSweepInterval = 10.0, bool $asyncDns = true, ?string $dnsNameserver = null, float $dnsTimeout = 2.0, ?callable $addressFilter = null, ?array $sensitiveHeaders = null)`
- `public function getNormalizedDefaultHeaders(): array`
- `public function withAddressFilter(?callable $addressFilter): Renesans\Http\Client\HttpClientOptions` — Returns a copy of the options with a connection-time address filter.
- `public function withRedirectsDisabled(): Renesans\Http\Client\HttpClientOptions` — Returns a copy of the options with automatic redirects disabled.

