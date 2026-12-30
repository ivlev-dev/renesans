# Пакет `renesans/http-message`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Http\Message`. Публичных типов: 14.

## `Renesans\Http\Message\HttpExceptionInterface`

**interface** · namespace `Renesans\Http\Message`

- Расширяет интерфейсы: `Stringable`, `Throwable`

**Methods**

- `public function getHeaders(): array`
- `public function getStatusCode(): int`

## `Renesans\Http\Message\ReasonPhrases`

**final class** · namespace `Renesans\Http\Message`

**Methods**

- `public static function get(int $code): string`

## `Renesans\Http\Message\Request`

**class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\MessageInterface`, `Psr\Http\Message\RequestInterface`

**Methods**

- `public function __construct(string $method, Psr\Http\Message\UriInterface|string $uri, array $headers = [], mixed $body = null, string $version = '1.1')`
- `public function getBody(): Psr\Http\Message\StreamInterface`
- `public function getHeader(string $name): array`
- `public function getHeaderLine(string $name): string`
- `public function getHeaders(): array`
- `public function getMethod(): string`
- `public function getProtocolVersion(): string`
- `public function getRequestTarget(): string`
- `public function getUri(): Psr\Http\Message\UriInterface`
- `public function hasHeader(string $name): bool`
- `public function withAddedHeader($name, $value): static`
- `public function withBody(Psr\Http\Message\StreamInterface $body): static`
- `public function withHeader($name, $value): static`
- `public function withMethod(string $method): static`
- `public function withProtocolVersion(string $version): static`
- `public function withRequestTarget(string $requestTarget): static`
- `public function withUri(Psr\Http\Message\UriInterface $uri, bool $preserveHost = false): static`
- `public function withoutHeader(string $name): static`

## `Renesans\Http\Message\RequestFactory`

**final class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\RequestFactoryInterface`

**Methods**

- `public function createRequest(string $method, $uri): Psr\Http\Message\RequestInterface`

## `Renesans\Http\Message\Response`

**final class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\MessageInterface`, `Psr\Http\Message\ResponseInterface`

**Methods**

- `public function __construct(int $status = 200, array $headers = [], mixed $body = null, string $version = '1.1', string $reason = '')`
- `public function getBody(): Psr\Http\Message\StreamInterface`
- `public function getHeader(string $name): array`
- `public function getHeaderLine(string $name): string`
- `public function getHeaders(): array`
- `public function getProtocolVersion(): string`
- `public function getReasonPhrase(): string`
- `public function getStatusCode(): int`
- `public function hasHeader(string $name): bool`
- `public function withAddedHeader($name, $value): static`
- `public function withBody(Psr\Http\Message\StreamInterface $body): static`
- `public function withHeader($name, $value): static`
- `public function withProtocolVersion(string $version): static`
- `public function withStatus(int $code, string $reasonPhrase = ''): static`
- `public function withoutHeader(string $name): static`

## `Renesans\Http\Message\ResponseFactory`

**final class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\ResponseFactoryInterface`

**Methods**

- `public function createResponse(int $code = 200, string $reasonPhrase = ''): Psr\Http\Message\ResponseInterface`

## `Renesans\Http\Message\ServerRequest`

**class** · namespace `Renesans\Http\Message`

- Наследует: `Renesans\Http\Message\Request`
- Реализует: `Psr\Http\Message\MessageInterface`, `Psr\Http\Message\RequestInterface`, `Psr\Http\Message\ServerRequestInterface`

**Methods**

- `public function __construct(string $method, Psr\Http\Message\UriInterface|string $uri, array $headers = [], mixed $body = null, string $version = '1.1', array $serverParams = [])`
- `public function getAttribute($name, $default = null)`
- `public function getAttributes(): array`
- `public function getCookieParams(): array`
- `public function getParsedBody()`
- `public function getQueryParams(): array`
- `public function getServerParams(): array`
- `public function getUploadedFiles(): array`
- `public function withAttribute($name, $value): static`
- `public function withCookieParams(array $cookies): static`
- `public function withParsedBody($data): static`
- `public function withQueryParams(array $query): static`
- `public function withUploadedFiles(array $uploadedFiles): static`
- `public function withUri(Psr\Http\Message\UriInterface $uri, bool $preserveHost = false): static`
- `public function withoutAttribute($name): static`

## `Renesans\Http\Message\ServerRequestFactory`

**final class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\ServerRequestFactoryInterface`

**Methods**

- `public function createServerRequest(string $method, $uri, array $serverParams = []): Psr\Http\Message\ServerRequestInterface`

## `Renesans\Http\Message\Stream`

**final class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\StreamInterface`, `Stringable`

**Methods**

- `public function __construct(mixed $stream = '')`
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
- `public function seek(int $offset, int $whence = Renesans\Http\Message\SEEK_SET): void`
- `public function tell(): int`
- `public function write(string $string): int`

## `Renesans\Http\Message\StreamFactory`

**final class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\StreamFactoryInterface`

**Methods**

- `public function createStream(string $content = ''): Psr\Http\Message\StreamInterface`
- `public function createStreamFromFile(string $filename, string $mode = 'r'): Psr\Http\Message\StreamInterface`
- `public function createStreamFromResource($resource): Psr\Http\Message\StreamInterface`

## `Renesans\Http\Message\UploadedFile`

**final class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\UploadedFileInterface`, `Stringable`

**Methods**

- `public function __construct(Psr\Http\Message\StreamInterface|string $file, int $size, int $error, ?string $clientFilename = null, ?string $clientMediaType = null)`
- `public function __toString(): string`
- `public function getClientFilename(): ?string`
- `public function getClientMediaType(): ?string`
- `public function getError(): int`
- `public function getSize(): int`
- `public function getStream(): Psr\Http\Message\StreamInterface`
- `public function moveTo(string $targetPath): void`

## `Renesans\Http\Message\UploadedFileFactory`

**final class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\UploadedFileFactoryInterface`

**Methods**

- `public function createUploadedFile(Psr\Http\Message\StreamInterface $stream, ?int $size = null, int $error = Renesans\Http\Message\UPLOAD_ERR_OK, ?string $clientFilename = null, ?string $clientMediaType = null): Psr\Http\Message\UploadedFileInterface`

## `Renesans\Http\Message\Uri`

**final class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\UriInterface`, `Stringable`

**Methods**

- `public function __construct(string $uri = '')`
- `public function __toString(): string`
- `public function getAuthority(): string`
- `public function getFragment(): string`
- `public function getHost(): string`
- `public function getPath(): string`
- `public function getPort(): ?int`
- `public function getQuery(): string`
- `public function getScheme(): string`
- `public function getUserInfo(): string`
- `public function withFragment(string $fragment): Psr\Http\Message\UriInterface`
- `public function withHost(string $host): Psr\Http\Message\UriInterface`
- `public function withPath(string $path): Psr\Http\Message\UriInterface`
- `public function withPort(?int $port): Psr\Http\Message\UriInterface`
- `public function withQuery(string $query): Psr\Http\Message\UriInterface`
- `public function withScheme(string $scheme): Psr\Http\Message\UriInterface`
- `public function withUserInfo(string $user, ?string $password = null): Psr\Http\Message\UriInterface`

## `Renesans\Http\Message\UriFactory`

**final class** · namespace `Renesans\Http\Message`

- Реализует: `Psr\Http\Message\UriFactoryInterface`

**Methods**

- `public function createUri(string $uri = ''): Psr\Http\Message\UriInterface`

