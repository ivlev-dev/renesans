# Пакет `renesans/webdav`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\WebDav`, `Renesans\WebDav\Exceptions`. Публичных типов: 39.

## `Renesans\WebDav\AtomicDavBackendInterface`

**interface** · namespace `Renesans\WebDav`

- Расширяет интерфейсы: `Renesans\WebDav\DavBackendInterface`

**Methods**

- `public function replace(string $source, string $destination): void`

## `Renesans\WebDav\AtomicLockStoreAdapter`

**final class** · namespace `Renesans\WebDav`

- Реализует: `Renesans\WebDav\AtomicLockStoreInterface`, `Renesans\WebDav\LockStoreInterface`

**Methods**

- `public function __construct(Renesans\WebDav\LockStoreInterface $store, callable $transactionRunner)`
- `public function all(): array`
- `public function delete(string $token): void`
- `public function get(string $token): ?Renesans\WebDav\Lock`
- `public function save(Renesans\WebDav\Lock $lock): void`
- `public function transaction(callable $operation): mixed`

## `Renesans\WebDav\AtomicLockStoreInterface`

**interface** · namespace `Renesans\WebDav`

- Расширяет интерфейсы: `Renesans\WebDav\LockStoreInterface`

**Methods**

- `public function transaction(callable $operation): mixed`

## `Renesans\WebDav\AtomicPropertyStoreInterface`

**interface** · namespace `Renesans\WebDav`

- Расширяет интерфейсы: `Renesans\WebDav\PropertyStoreInterface`

**Methods**

- `public function update(string $path, callable $mutator): void`

## `Renesans\WebDav\DavBackendInterface`

**interface** · namespace `Renesans\WebDav`

**Methods**

- `public function copy(string $source, string $destination, bool $deep = true): void`
- `public function createCollection(string $path): void`
- `public function delete(string $path): void`
- `public function list(string $path): array`
- `public function move(string $source, string $destination): void`
- `public function read(string $path): Psr\Http\Message\StreamInterface`
- `public function stat(string $path): ?Renesans\WebDav\DavResource`
- `public function write(string $path, Psr\Http\Message\StreamInterface $content): void`

## `Renesans\WebDav\DavException`

**class** · namespace `Renesans\WebDav`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = '', int $status = 500, ?string $condition = null, ?Throwable $previous = null)`
- `public function getCondition(): ?string`
- `public function getStatus(): int`

## `Renesans\WebDav\DavProperty`

**final readonly class** · namespace `Renesans\WebDav`

**Properties**

- `public readonly Renesans\WebDav\PropertyName $name`
- `public readonly bool $trustedXml`
- `public readonly string $xmlValue`

**Methods**

- `public function __construct(Renesans\WebDav\PropertyName $name, string $xmlValue = '', bool $trustedXml = false)`
- `public function localName(): string`
- `public function namespace(): string`
- `public static function text(string $namespace, string $name, string $text): Renesans\WebDav\DavProperty`

## `Renesans\WebDav\DavResource`

**final readonly class** · namespace `Renesans\WebDav`

**Properties**

- `public readonly ?DateTimeImmutable $lastModified`
- `public readonly ?int $contentLength`
- `public readonly ?string $contentType`
- `public readonly ?string $displayName`
- `public readonly ?string $etag`
- `public readonly Renesans\WebDav\ResourceType $type`
- `public readonly string $path`

**Methods**

- `public function __construct(string $path, Renesans\WebDav\ResourceType $type, ?int $contentLength = null, ?string $contentType = null, ?string $etag = null, ?DateTimeImmutable $lastModified = null, ?string $displayName = null)`
- `public function getName(): string`
- `public function getQuotedEtag(): ?string`
- `public function isCollection(): bool`
- `public function withPath(string $path): Renesans\WebDav\DavResource`

## `Renesans\WebDav\DavServer`

**final class** · namespace `Renesans\WebDav`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(Renesans\WebDav\DavBackendInterface|callable $backend, ?Renesans\WebDav\PropertyStoreInterface $properties = null, ?Renesans\WebDav\LockStoreInterface $locks = null, ?Renesans\WebDav\DavServerOptions $options = null, ?Renesans\WebDav\Internal\FileMutex $mutex = null)`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\WebDav\DavServerOptions`

**final readonly class** · namespace `Renesans\WebDav`

**Properties**

- `public readonly bool $allowInfinitePropfind`
- `public readonly bool $createLockNullResources`
- `public readonly int $defaultLockTimeout`
- `public readonly int $maxLockTimeout`
- `public readonly int $maxUploadBytes`
- `public readonly string $basePath`

**Methods**

- `public function __construct(string $basePath = '', bool $allowInfinitePropfind = false, bool $createLockNullResources = true, int $defaultLockTimeout = 3600, int $maxLockTimeout = 86400, int $maxUploadBytes = 67108864)`

## `Renesans\WebDav\Exceptions\AccessDeniedException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Forbidden', ?string $condition = null)`

## `Renesans\WebDav\Exceptions\BadRequestException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Bad Request', ?string $condition = null)`

## `Renesans\WebDav\Exceptions\ConflictException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Conflict')`

## `Renesans\WebDav\Exceptions\InsufficientStorageException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Insufficient Storage')`

## `Renesans\WebDav\Exceptions\LockedException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Locked', ?string $condition = null)`

## `Renesans\WebDav\Exceptions\MethodNotAllowedException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Method Not Allowed')`

## `Renesans\WebDav\Exceptions\NotFoundException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Not Found')`

## `Renesans\WebDav\Exceptions\NotImplementedException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Not Implemented')`

## `Renesans\WebDav\Exceptions\PayloadTooLargeException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Payload Too Large')`

## `Renesans\WebDav\Exceptions\PreconditionFailedException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Precondition Failed')`

## `Renesans\WebDav\Exceptions\UnsupportedMediaTypeException`

**final class** · namespace `Renesans\WebDav\Exceptions`

- Наследует: `Renesans\WebDav\DavException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Unsupported Media Type')`

## `Renesans\WebDav\FileLockStore`

**final class** · namespace `Renesans\WebDav`

- Реализует: `Renesans\WebDav\AtomicLockStoreInterface`, `Renesans\WebDav\LockStoreInterface`

**Methods**

- `public function __construct(string $directory)`
- `public function all(): array`
- `public function delete(string $token): void`
- `public function get(string $token): ?Renesans\WebDav\Lock`
- `public function save(Renesans\WebDav\Lock $lock): void`
- `public function transaction(callable $operation): mixed`

## `Renesans\WebDav\InMemoryLockStore`

**final class** · namespace `Renesans\WebDav`

- Реализует: `Renesans\WebDav\AtomicLockStoreInterface`, `Renesans\WebDav\LockStoreInterface`

**Methods**

- `public function all(): array`
- `public function delete(string $token): void`
- `public function get(string $token): ?Renesans\WebDav\Lock`
- `public function isEmpty(): bool`
- `public function save(Renesans\WebDav\Lock $lock): void`
- `public function transaction(callable $operation): mixed`

## `Renesans\WebDav\InMemoryPropertyStore`

**final class** · namespace `Renesans\WebDav`

- Реализует: `Renesans\WebDav\AtomicPropertyStoreInterface`, `Renesans\WebDav\PropertyStoreInterface`

**Methods**

- `public function get(string $path): array`
- `public function remove(string $path): void`
- `public function set(string $path, array $properties): void`
- `public function update(string $path, callable $mutator): void`

## `Renesans\WebDav\LocalDavBackend`

**final class** · namespace `Renesans\WebDav`

- Реализует: `Renesans\WebDav\AtomicDavBackendInterface`, `Renesans\WebDav\DavBackendInterface`

**Methods**

- `public function __construct(string $root, bool $createRoot = true, ?int $maxUploadBytes = null)`
- `public function copy(string $source, string $destination, bool $deep = true): void`
- `public function createCollection(string $path): void`
- `public function delete(string $path): void`
- `public static function isReservedName(string $name): bool`
- `public function list(string $path): array`
- `public function move(string $source, string $destination): void`
- `public function read(string $path): Psr\Http\Message\StreamInterface`
- `public function replace(string $source, string $destination): void`
- `public function stat(string $path): ?Renesans\WebDav\DavResource`
- `public function write(string $path, Psr\Http\Message\StreamInterface $content): void`

## `Renesans\WebDav\Lock`

**final readonly class** · namespace `Renesans\WebDav`

**Cases / Constants**

- `public const DEPTH_INFINITY = -1`
- `public const DEPTH_ZERO = 0`

**Properties**

- `public readonly ?int $createdAt`
- `public readonly ?int $expiresAt`
- `public readonly Renesans\WebDav\LockScope $scope`
- `public readonly int $depth`
- `public readonly int $timeout`
- `public readonly string $ownerXml`
- `public readonly string $path`
- `public readonly string $token`

**Methods**

- `public function __construct(string $token, string $path, Renesans\WebDav\LockScope $scope, int $depth = self::DEPTH_INFINITY, string $ownerXml = '', int $timeout = 3600, ?int $expiresAt = null, ?int $createdAt = null)`
- `public function covers(string $path): bool`
- `public function isDeep(): bool`
- `public function isExpired(?int $now = null): bool`
- `public function overlaps(string $path, int $depth): bool`
- `public function withTimeout(int $timeout, int $now): Renesans\WebDav\Lock`

## `Renesans\WebDav\LockInfo`

**final readonly class** · namespace `Renesans\WebDav`

**Properties**

- `public readonly Renesans\WebDav\LockScope $scope`
- `public readonly string $ownerXml`

**Methods**

- `public function __construct(Renesans\WebDav\LockScope $scope, string $ownerXml = '')`

## `Renesans\WebDav\LockManager`

**final class** · namespace `Renesans\WebDav`

**Methods**

- `public function __construct(Renesans\WebDav\LockStoreInterface $store, int $defaultTimeout = 3600, int $maxTimeout = 86400, ?Renesans\WebDav\Internal\FileMutex $mutex = null)`
- `public function activeLocks(): array`
- `public function create(string $path, Renesans\WebDav\LockScope $scope, int $depth, string $ownerXml, ?int $timeout = null, ?int $now = null): Renesans\WebDav\Lock`
- `public function createUnchecked(string $path, Renesans\WebDav\LockScope $scope, int $depth, string $ownerXml, ?int $timeout = null, ?int $now = null): Renesans\WebDav\Lock`
- `public function deleteUnderPath(string $path): void`
- `public function exclusive(callable $operation): mixed`
- `public function findConflicts(string $path, Renesans\WebDav\LockScope $scope, int $depth): array`
- `public function get(string $token): ?Renesans\WebDav\Lock`
- `public function getApplicableLocks(string $path): array`
- `public function getDescendantLocks(string $path): array`
- `public function refresh(string $token, ?int $timeout = null, ?int $now = null): ?Renesans\WebDav\Lock`
- `public function release(string $token): bool`
- `public function tokenValidForPath(string $token, string $path): bool`

## `Renesans\WebDav\LockScope`

**final enum** · namespace `Renesans\WebDav`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\WebDav\LockStoreInterface`

**interface** · namespace `Renesans\WebDav`

**Methods**

- `public function all(): array`
- `public function delete(string $token): void`
- `public function get(string $token): ?Renesans\WebDav\Lock`
- `public function save(Renesans\WebDav\Lock $lock): void`

## `Renesans\WebDav\PathNormalizer`

**final class** · namespace `Renesans\WebDav`

**Methods**

- `public static function basename(string $path): string`
- `public static function containsReservedSegment(string $path): bool`
- `public static function fromUriPath(string $rawPath, string $basePath = ''): string`
- `public static function isDescendant(string $path, string $ancestor): bool`
- `public static function join(string $base, string $path): string`
- `public static function normalize(string $path): string`
- `public static function normalizeBasePath(string $basePath): string`
- `public static function parent(string $path): ?string`

## `Renesans\WebDav\PropertyName`

**final readonly class** · namespace `Renesans\WebDav`

**Properties**

- `public readonly string $name`
- `public readonly string $namespace`

**Methods**

- `public function __construct(string $namespace, string $name)`
- `public function equals(Renesans\WebDav\PropertyName $other): bool`
- `public static function isValidLocalName(string $name): bool`
- `public static function isValidNamespace(string $namespace): bool`
- `public function key(): string`

## `Renesans\WebDav\PropertyResult`

**final readonly class** · namespace `Renesans\WebDav`

**Properties**

- `public readonly Renesans\WebDav\PropertyName $name`
- `public readonly int $status`

**Methods**

- `public function __construct(Renesans\WebDav\PropertyName $name, int $status)`

## `Renesans\WebDav\PropertyStoreInterface`

**interface** · namespace `Renesans\WebDav`

**Methods**

- `public function get(string $path): array`
- `public function remove(string $path): void`
- `public function set(string $path, array $properties): void`

## `Renesans\WebDav\PropertyUpdate`

**final readonly class** · namespace `Renesans\WebDav`

**Properties**

- `public readonly array $items`

**Methods**

- `public function __construct(array $items)`

## `Renesans\WebDav\PropertyUpdateItem`

**final readonly class** · namespace `Renesans\WebDav`

**Properties**

- `public readonly Renesans\WebDav\PropertyName $name`
- `public readonly bool $set`
- `public readonly string $xmlValue`

**Methods**

- `public function __construct(bool $set, Renesans\WebDav\PropertyName $name, string $xmlValue = '')`

## `Renesans\WebDav\PropfindRequest`

**final readonly class** · namespace `Renesans\WebDav`

**Cases / Constants**

- `public const MODE_ALLPROP = 'allprop'`
- `public const MODE_PROP = 'prop'`
- `public const MODE_PROPNAME = 'propname'`

**Properties**

- `public readonly array $properties`
- `public readonly string $mode`

**Methods**

- `public function __construct(string $mode = self::MODE_ALLPROP, array $properties = [])`
- `public function isAllprop(): bool`
- `public function isPropname(): bool`

## `Renesans\WebDav\PropfindResponse`

**final readonly class** · namespace `Renesans\WebDav`

**Properties**

- `public readonly array $missing`
- `public readonly array $properties`
- `public readonly bool $propname`
- `public readonly string $href`

**Methods**

- `public function __construct(string $href, array $properties = [], array $missing = [], bool $propname = false)`

## `Renesans\WebDav\ResourceType`

**final enum** · namespace `Renesans\WebDav`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

