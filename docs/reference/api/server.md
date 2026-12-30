# Пакет `renesans/server`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Server`, `Renesans\Server\Exception`. Публичных типов: 11.

## `Renesans\Server\Connection`

**final class** · namespace `Renesans\Server`

**Methods**

- `public function close(): void`
- `public function getId(): int`
- `public function getLocalAddress(): string`
- `public function getOptions(): Renesans\Server\ServerOptions`
- `public function getRemoteAddress(): string`
- `public function getStream(): mixed`
- `public function getTlsAlpnProtocol(): ?string`
- `public function getTlsCipher(): ?string`
- `public function getTlsProtocol(): ?string`
- `public function isClosed(): bool`
- `public function isReadEof(): bool`
- `public function isTls(): bool`
- `public function read(int $maxLength = 0, ?float $timeout = null): string`
- `public function readExactly(int $length, ?float $timeout = null): string`
- `public function readLine(int $maxLength = 8192, ?float $timeout = null): ?string`
- `public function write(string $data, ?float $timeout = null): void`

## `Renesans\Server\Exception\ConnectionClosedException`

**final class** · namespace `Renesans\Server\Exception`

- Наследует: `Renesans\Server\Exception\ServerException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Server\Exception\LimitExceededException`

**final class** · namespace `Renesans\Server\Exception`

- Наследует: `Renesans\Server\Exception\ServerException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Server\Exception\ServerAlreadyRunningException`

**final class** · namespace `Renesans\Server\Exception`

- Наследует: `Renesans\Server\Exception\ServerException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Server\Exception\ServerException`

**class** · namespace `Renesans\Server\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Server\Exception\TimeoutException`

**final class** · namespace `Renesans\Server\Exception`

- Наследует: `Renesans\Server\Exception\ServerException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Server\ServerOptions`

**final class** · namespace `Renesans\Server`

**Properties**

- `public readonly ?Renesans\Server\TlsOptions $tls`
- `public readonly bool $allowInfiniteTimeouts`
- `public readonly bool $reusePort`
- `public readonly float $idleTimeout`
- `public readonly float $readTimeout`
- `public readonly float $writeTimeout`
- `public readonly int $backlog`
- `public readonly int $maxConnections`
- `public readonly int $maxTotalReadBufferBytes`
- `public readonly int $readChunkSize`

**Methods**

- `public function __construct(int $backlog = 511, int $maxConnections = 10000, float $readTimeout = 15.0, float $writeTimeout = 30.0, int $readChunkSize = 65536, bool $reusePort = false, ?Renesans\Server\TlsOptions $tls = null, float $idleTimeout = 60.0, bool $allowInfiniteTimeouts = false, int $maxTotalReadBufferBytes = 67108864)`

## `Renesans\Server\TcpServer`

**final class** · namespace `Renesans\Server`

**Methods**

- `public function __construct(string $address = '127.0.0.1:0', ?Renesans\Server\ServerOptions $options = null, ?Renesans\EventLoop\EventLoop $loop = null)`
- `public function __destruct()`
- `public function getAcceptBackoffCount(): int`
- `public function getAcceptFailureCount(): int`
- `public function getAddress(): string`
- `public function getConnectionCount(): int`
- `public function getConsecutiveAcceptFailures(): int`
- `public function getHost(): string`
- `public function getLoop(): Renesans\EventLoop\EventLoop`
- `public function getPort(): int`
- `public function getTlsOptions(): ?Renesans\Server\TlsOptions`
- `public function isRunning(): bool`
- `public function onConnection(callable $handler): Renesans\Server\TcpServer`
- `public function reload(?Renesans\Server\TlsOptions $tls = null): void`
- `public function reloadTlsCertificates(?Renesans\Server\TlsOptions $tls = null): void`
- `public function serve(): void`
- `public function setAcceptErrorHandler(?callable $handler): Renesans\Server\TcpServer`
- `public function start(): void`
- `public function stop(?float $timeout = null): void`

## `Renesans\Server\TlsOptions`

**final class** · namespace `Renesans\Server`

**Properties**

- `public readonly ?string $ciphers`
- `public readonly ?string $localKey`
- `public readonly ?string $passphrase`
- `public readonly array $alpnProtocols`
- `public readonly bool $allowSelfSigned`
- `public readonly bool $verifyPeer`
- `public readonly bool $verifyPeerName`
- `public readonly float $handshakeTimeout`
- `public readonly string $localCert`
- `public readonly string $minimumTlsVersion`

**Methods**

- `public function __construct(string $localCert, ?string $localKey = null, ?string $passphrase = null, array $alpnProtocols = [], bool $verifyPeer = false, ?string $ciphers = null, float $handshakeTimeout = 5.0, bool $allowSelfSigned = false, bool $verifyPeerName = true, string $minimumTlsVersion = '1.2')`
- `public function cryptoMethod(): int`

## `Renesans\Server\UdpDatagram`

**final readonly class** · namespace `Renesans\Server`

**Properties**

- `public readonly string $data`
- `public readonly string $local`
- `public readonly string $peer`

**Methods**

- `public function __construct(string $data, string $peer, string $local)`

## `Renesans\Server\UdpSocket`

**final class** · namespace `Renesans\Server`

**Methods**

- `public function __construct(string $address = '127.0.0.1:0', ?Renesans\EventLoop\EventLoop $loop = null, bool $reusePort = false)`
- `public function __destruct()`
- `public function getAddress(): string`
- `public function getHost(): string`
- `public function getPort(): int`
- `public function isRunning(): bool`
- `public function onDatagram(callable $handler): Renesans\Server\UdpSocket`
- `public function sendTo(string $data, string $peer): int`
- `public function start(): void`
- `public function stop(): void`

