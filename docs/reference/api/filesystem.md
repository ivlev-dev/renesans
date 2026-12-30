# Пакет `renesans/filesystem`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Filesystem`, `Renesans\Filesystem\Exception`, `Renesans\Filesystem\S3`, `Renesans\Filesystem\Upload`. Публичных типов: 25.

## `Renesans\Filesystem\Exception\FileNotFoundException`

**final class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `Renesans\Filesystem\Exception\FilesystemException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Filesystem\Exception\FilesystemException`

**class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Filesystem\Exception\InvalidConfigurationException`

**final class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `Renesans\Filesystem\Exception\FilesystemException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Filesystem\Exception\InvalidPathException`

**final class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `Renesans\Filesystem\Exception\FilesystemException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Filesystem\Exception\InvalidUploadException`

**final class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `Renesans\Filesystem\Exception\UploadException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Filesystem\Exception\S3Exception`

**final class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `Renesans\Filesystem\Exception\FilesystemException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message, int $statusCode = 0, ?string $errorCode = null, ?string $requestId = null, ?Throwable $previous = null)`
- `public function errorCode(): ?string`
- `public function getErrorCode(): ?string`
- `public function getRequestId(): ?string`
- `public function getStatusCode(): int`
- `public function requestId(): ?string`
- `public function statusCode(): int`

## `Renesans\Filesystem\Exception\UnableToDeleteFileException`

**final class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `Renesans\Filesystem\Exception\FilesystemException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Filesystem\Exception\UnableToReadFileException`

**final class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `Renesans\Filesystem\Exception\FilesystemException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Filesystem\Exception\UnableToWriteFileException`

**final class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `Renesans\Filesystem\Exception\FilesystemException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Filesystem\Exception\UploadException`

**class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `Renesans\Filesystem\Exception\FilesystemException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Filesystem\Exception\UploadTooLargeException`

**final class** · namespace `Renesans\Filesystem\Exception`

- Наследует: `Renesans\Filesystem\Exception\UploadException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Filesystem\ExclusiveFilesystemInterface`

**interface** · namespace `Renesans\Filesystem`

**Methods**

- `public function writeStreamExclusive(string $path, Psr\Http\Message\StreamInterface $stream, array $options = []): bool`

## `Renesans\Filesystem\FileMetadata`

**final class** · namespace `Renesans\Filesystem`

**Properties**

- `public readonly ?Renesans\Filesystem\Visibility $visibility`
- `public readonly ?string $mimeType`
- `public readonly bool $isDirectory`
- `public readonly int $lastModified`
- `public readonly int $size`
- `public readonly string $path`

**Methods**

- `public function __construct(string $path, int $size, int $lastModified, ?string $mimeType = null, bool $isDirectory = false, ?Renesans\Filesystem\Visibility $visibility = null)`

## `Renesans\Filesystem\FilesystemInterface`

**interface** · namespace `Renesans\Filesystem`

**Methods**

- `public function copy(string $source, string $destination, array $options = []): void`
- `public function delete(array|string $paths): bool`
- `public function deleteDirectory(string $directory): bool`
- `public function exists(string $path): bool`
- `public function get(string $path): string`
- `public function lastModified(string $path): int`
- `public function listContents(string $directory = '', bool $recursive = false): iterable`
- `public function makeDirectory(string $path): bool`
- `public function mimeType(string $path): ?string`
- `public function missing(string $path): bool`
- `public function move(string $source, string $destination, array $options = []): void`
- `public function path(string $path): string`
- `public function put(string $path, Psr\Http\Message\StreamInterface|string $contents, array $options = []): void`
- `public function putFile(string $path, string $sourcePath, array $options = []): void`
- `public function read(string $path): Psr\Http\Message\StreamInterface`
- `public function size(string $path): int`
- `public function temporaryUrl(string $path, DateTimeInterface|int $expires): string`
- `public function url(string $path, ?int $ttl = null): string`
- `public function writeStream(string $path, Psr\Http\Message\StreamInterface $stream, array $options = []): void`

## `Renesans\Filesystem\LocalFilesystem`

**final class** · namespace `Renesans\Filesystem`

- Реализует: `Renesans\Filesystem\ExclusiveFilesystemInterface`, `Renesans\Filesystem\FilesystemInterface`

**Methods**

- `public function __construct(string $root, ?string $baseUrl = null, ?Renesans\Filesystem\UrlSigner $signer = null, int $filePermissions = 420, int $directoryPermissions = 493, bool $createRoot = true)`
- `public function copy(string $source, string $destination, array $options = []): void`
- `public function delete(array|string $paths): bool`
- `public function deleteDirectory(string $directory): bool`
- `public function exists(string $path): bool`
- `public function get(string $path): string`
- `public function lastModified(string $path): int`
- `public function listContents(string $directory = '', bool $recursive = false): iterable`
- `public function makeDirectory(string $path): bool`
- `public function mimeType(string $path): ?string`
- `public function missing(string $path): bool`
- `public function move(string $source, string $destination, array $options = []): void`
- `public function path(string $path): string`
- `public function put(string $path, Psr\Http\Message\StreamInterface|string $contents, array $options = []): void`
- `public function putFile(string $path, string $sourcePath, array $options = []): void`
- `public function read(string $path): Psr\Http\Message\StreamInterface`
- `public function size(string $path): int`
- `public function temporaryUrl(string $path, DateTimeInterface|int $expires): string`
- `public function url(string $path, ?int $ttl = null): string`
- `public function writeStream(string $path, Psr\Http\Message\StreamInterface $stream, array $options = []): void`
- `public function writeStreamExclusive(string $path, Psr\Http\Message\StreamInterface $stream, array $options = []): bool`

## `Renesans\Filesystem\PathNormalizer`

**final class** · namespace `Renesans\Filesystem`

**Methods**

- `public static function encodePath(string $path): string`
- `public static function normalize(string $path): string`
- `public static function normalizeFile(string $path): string`

## `Renesans\Filesystem\S3\S3Filesystem`

**final class** · namespace `Renesans\Filesystem\S3`

- Реализует: `Renesans\Filesystem\ExclusiveFilesystemInterface`, `Renesans\Filesystem\FilesystemInterface`

**Methods**

- `public function __construct(Renesans\Filesystem\S3\S3Options $options, Psr\Http\Client\ClientInterface $client, ?callable $clock = null)`
- `public function copy(string $source, string $destination, array $options = []): void`
- `public function delete(array|string $paths): bool`
- `public function deleteDirectory(string $directory): bool`
- `public function exists(string $path): bool`
- `public function get(string $path): string`
- `public function lastModified(string $path): int`
- `public function listContents(string $directory = '', bool $recursive = false): iterable`
- `public function makeDirectory(string $path): bool`
- `public function mimeType(string $path): ?string`
- `public function missing(string $path): bool`
- `public function move(string $source, string $destination, array $options = []): void`
- `public function path(string $path): string`
- `public function put(string $path, Psr\Http\Message\StreamInterface|string $contents, array $options = []): void`
- `public function putFile(string $path, string $sourcePath, array $options = []): void`
- `public function read(string $path): Psr\Http\Message\StreamInterface`
- `public function size(string $path): int`
- `public function temporaryUrl(string $path, DateTimeInterface|int $expires): string`
- `public function url(string $path, ?int $ttl = null): string`
- `public function writeStream(string $path, Psr\Http\Message\StreamInterface $stream, array $options = []): void`
- `public function writeStreamExclusive(string $path, Psr\Http\Message\StreamInterface $stream, array $options = []): bool`

## `Renesans\Filesystem\S3\S3Options`

**final class** · namespace `Renesans\Filesystem\S3`

**Properties**

- `public readonly ?string $endpoint`
- `public readonly ?string $publicBaseUrl`
- `public readonly ?string $sessionToken`
- `public readonly bool $allowInsecureHttp`
- `public readonly bool $pathStyle`
- `public readonly bool $useSsl`
- `public readonly string $accessKey`
- `public readonly string $bucket`
- `public readonly string $defaultAcl`
- `public readonly string $prefix`
- `public readonly string $region`
- `public readonly string $secretKey`

**Methods**

- `public function __construct(string $bucket, string $accessKey, string $secretKey, string $region = 'us-east-1', ?string $endpoint = null, ?string $sessionToken = null, bool $pathStyle = true, string $prefix = '', ?string $publicBaseUrl = null, bool $useSsl = true, string $defaultAcl = '', bool $allowInsecureHttp = false)`
- `public function normalizedPrefix(): string`
- `public function resolvedEndpoint(): string`

## `Renesans\Filesystem\S3\SigV4Signer`

**final class** · namespace `Renesans\Filesystem\S3`

**Methods**

- `public function __construct(string $accessKey, string $secretKey, string $region, ?string $sessionToken = null, string $service = 's3')`
- `public static function canonicalQuery(array $query): string`
- `public static function canonicalUri(string $path): string`
- `public function presign(string $method, string $path, array $query, array $headers, int $timestamp, int $expires): string`
- `public function signRequest(string $method, string $path, array $query, array $headers, string $payloadHash, int $timestamp): array`
- `public static function signingKey(string $secretKey, string $dateStamp, string $region, string $service): string`
- `public static function uriEncode(string $value, bool $encodeSlash = true): string`

## `Renesans\Filesystem\SignedUrl`

**final class** · namespace `Renesans\Filesystem`

**Properties**

- `public readonly array $extra`
- `public readonly int $expiresAt`
- `public readonly string $method`
- `public readonly string $signature`
- `public readonly string $url`

**Methods**

- `public function __construct(string $url, int $expiresAt, string $signature, string $method = 'GET', array $extra = [])`

## `Renesans\Filesystem\Upload\StoredFile`

**final class** · namespace `Renesans\Filesystem\Upload`

**Properties**

- `public readonly ?Renesans\Filesystem\Visibility $visibility`
- `public readonly ?string $url`
- `public readonly int $size`
- `public readonly string $mimeType`
- `public readonly string $originalName`
- `public readonly string $path`

**Methods**

- `public function __construct(string $path, string $originalName, int $size, string $mimeType, ?string $url = null, ?Renesans\Filesystem\Visibility $visibility = null)`

## `Renesans\Filesystem\Upload\UploadManager`

**final class** · namespace `Renesans\Filesystem\Upload`

**Methods**

- `public function __construct(Renesans\Filesystem\FilesystemInterface $filesystem)`
- `public function store(Psr\Http\Message\UploadedFileInterface $file, string $directory, ?string $name = null, Renesans\Filesystem\Upload\UploadOptions|array $options = []): Renesans\Filesystem\Upload\StoredFile`

## `Renesans\Filesystem\Upload\UploadOptions`

**final class** · namespace `Renesans\Filesystem\Upload`

**Properties**

- `public readonly ?Renesans\Filesystem\Visibility $visibility`
- `public readonly array $allowedExtensions`
- `public readonly array $allowedMimeTypes`
- `public readonly array $deniedExtensions`
- `public readonly array $deniedMimeTypes`
- `public readonly array $putOptions`
- `public readonly bool $preserveOriginalName`
- `public readonly bool $randomName`
- `public readonly int $maxSize`

**Methods**

- `public function __construct(int $maxSize = 10485760, array $allowedExtensions = [], array $deniedExtensions = [], array $allowedMimeTypes = [], array $deniedMimeTypes = [], bool $randomName = true, bool $preserveOriginalName = false, ?Renesans\Filesystem\Visibility $visibility = null, array $putOptions = [])`
- `public static function fromArray(array $options): Renesans\Filesystem\Upload\UploadOptions`

## `Renesans\Filesystem\UrlSigner`

**final class** · namespace `Renesans\Filesystem`

**Methods**

- `public function __construct(string $secret, ?string $previousSecret = null)`
- `public function buildUrl(string $baseUrl, string $path, int $expiresAt, string $method = 'GET', array $extra = []): Renesans\Filesystem\SignedUrl`
- `public function sign(string $path, int $expiresAt, string $method = 'GET', array $extra = []): string`
- `public function verify(string $path, string $signature, int $expiresAt, ?int $now = null, string $method = 'GET', array $extra = []): bool`

## `Renesans\Filesystem\Visibility`

**final enum** · namespace `Renesans\Filesystem`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

