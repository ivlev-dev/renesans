# Пакет `renesans/mongodb`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\MongoDb`, `Renesans\MongoDb\Bson`, `Renesans\MongoDb\Exception`. Публичных типов: 24.

## `Renesans\MongoDb\Bson\Binary`

**final class** · namespace `Renesans\MongoDb\Bson`

**Properties**

- `public readonly int $subtype`
- `public readonly string $data`

**Methods**

- `public function __construct(string $data, int $subtype = 0)`

## `Renesans\MongoDb\Bson\DBPointer`

**final class** · namespace `Renesans\MongoDb\Bson`

**Properties**

- `public readonly Renesans\MongoDb\Bson\ObjectId $id`
- `public readonly string $namespace`

**Methods**

- `public function __construct(string $namespace, Renesans\MongoDb\Bson\ObjectId $id)`

## `Renesans\MongoDb\Bson\Decimal128`

**final class** · namespace `Renesans\MongoDb\Bson`

**Properties**

- `public readonly string $value`

**Methods**

- `public function __construct(string $value)`

## `Renesans\MongoDb\Bson\Decoder`

**final class** · namespace `Renesans\MongoDb\Bson`

**Methods**

- `public static function decodeDocument(string $bytes): array`
- `public static function decodeDocumentAt(string $bytes, int $offset, int $length, int $depth = 0): array`

## `Renesans\MongoDb\Bson\Encoder`

**final class** · namespace `Renesans\MongoDb\Bson`

**Cases / Constants**

- `public const MAX_DEPTH = 100`
- `public const MAX_DOCUMENT_SIZE = 16777216`

**Methods**

- `public static function encodeDocument(array $document): string`
- `public static function encodeValue(mixed $value): string`

## `Renesans\MongoDb\Bson\Int64`

**final class** · namespace `Renesans\MongoDb\Bson`

**Properties**

- `public readonly int $value`

**Methods**

- `public function __construct(int $value)`

## `Renesans\MongoDb\Bson\JavaScript`

**final class** · namespace `Renesans\MongoDb\Bson`

**Properties**

- `public readonly ?array $scope`
- `public readonly string $code`

**Methods**

- `public function __construct(string $code, ?array $scope = null)`

## `Renesans\MongoDb\Bson\MaxKey`

**final class** · namespace `Renesans\MongoDb\Bson`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\MongoDb\Bson\MinKey`

**final class** · namespace `Renesans\MongoDb\Bson`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\MongoDb\Bson\ObjectId`

**final class** · namespace `Renesans\MongoDb\Bson`

- Реализует: `Stringable`

**Methods**

- `public function __construct(string $bytes)`
- `public function __toString(): string`
- `public function equals(Renesans\MongoDb\Bson\ObjectId $other): bool`
- `public static function fromHex(string $hex): Renesans\MongoDb\Bson\ObjectId`
- `public static function generate(): Renesans\MongoDb\Bson\ObjectId`
- `public function getTimestamp(): int`
- `public function toBytes(): string`
- `public function toHex(): string`

## `Renesans\MongoDb\Bson\Regex`

**final class** · namespace `Renesans\MongoDb\Bson`

**Properties**

- `public readonly string $options`
- `public readonly string $pattern`

**Methods**

- `public function __construct(string $pattern, string $options = '')`

## `Renesans\MongoDb\Bson\Symbol`

**final class** · namespace `Renesans\MongoDb\Bson`

**Properties**

- `public readonly string $value`

**Methods**

- `public function __construct(string $value)`

## `Renesans\MongoDb\Bson\Timestamp`

**final class** · namespace `Renesans\MongoDb\Bson`

**Properties**

- `public readonly int $increment`
- `public readonly int $timestamp`

**Methods**

- `public function __construct(int $timestamp, int $increment)`

## `Renesans\MongoDb\Collection`

**final class** · namespace `Renesans\MongoDb`

**Methods**

- `public function __construct(Renesans\MongoDb\MongoClient $client, string $database, string $name)`
- `public function aggregate(array $pipeline): Renesans\MongoDb\Cursor`
- `public function countDocuments(array $filter = []): int`
- `public function createIndex(array $keys, array $options = []): string`
- `public function deleteMany(array $filter): Renesans\MongoDb\DeleteResult`
- `public function deleteOne(array $filter): Renesans\MongoDb\DeleteResult`
- `public function drop(): void`
- `public function find(array $filter = [], array $options = []): Renesans\MongoDb\Cursor`
- `public function findOne(array $filter = [], array $options = []): ?array`
- `public function insertMany(array $documents): array`
- `public function insertOne(array $document): Renesans\MongoDb\Bson\ObjectId|string`
- `public function name(): string`
- `public function updateMany(array $filter, array $update, array $options = []): Renesans\MongoDb\UpdateResult`
- `public function updateOne(array $filter, array $update, array $options = []): Renesans\MongoDb\UpdateResult`

## `Renesans\MongoDb\Cursor`

**final class** · namespace `Renesans\MongoDb`

- Реализует: `Iterator`, `Traversable`

**Methods**

- `public function __construct(Renesans\MongoDb\MongoClient $client, string $database, string $collection, array $firstBatch, int $cursorId, ?int $batchSize = null)`
- `public function __destruct()`
- `public function close(): void`
- `public function current(): mixed`
- `public function getId(): int`
- `public function key(): mixed`
- `public function next(): void`
- `public function rewind(): void`
- `public function toArray(): array`
- `public function valid(): bool`

## `Renesans\MongoDb\Database`

**final class** · namespace `Renesans\MongoDb`

**Methods**

- `public function __construct(Renesans\MongoDb\MongoClient $client, string $name)`
- `public function collection(string $name): Renesans\MongoDb\Collection`
- `public function command(array $command): array`
- `public function drop(): void`
- `public function listCollections(): array`
- `public function name(): string`

## `Renesans\MongoDb\DeleteResult`

**final class** · namespace `Renesans\MongoDb`

**Properties**

- `public readonly int $deletedCount`

**Methods**

- `public function __construct(int $deletedCount)`

## `Renesans\MongoDb\Exception\CommandException`

**final class** · namespace `Renesans\MongoDb\Exception`

- Наследует: `Renesans\MongoDb\Exception\MongoException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message, int $code = 0, ?string $codeName = null, ?Throwable $previous = null)`
- `public static function fromResponse(array $response, int $fallbackCode = 0): Renesans\MongoDb\Exception\CommandException`
- `public function getCodeName(): ?string`

## `Renesans\MongoDb\Exception\ConnectionException`

**class** · namespace `Renesans\MongoDb\Exception`

- Наследует: `Renesans\MongoDb\Exception\MongoException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\MongoDb\Exception\MongoException`

**class** · namespace `Renesans\MongoDb\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\MongoDb\Exception\TlsException`

**class** · namespace `Renesans\MongoDb\Exception`

- Наследует: `Renesans\MongoDb\Exception\ConnectionException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\MongoDb\MongoClient`

**final class** · namespace `Renesans\MongoDb`

**Methods**

- `public function __construct(?Renesans\MongoDb\MongoClientOptions $options = null, ?Renesans\EventLoop\EventLoop $loop = null)`
- `public function close(): void`
- `public function command(string $database, array $command): array`
- `public function database(string $name): Renesans\MongoDb\Database`
- `public function getOptions(): Renesans\MongoDb\MongoClientOptions`
- `public function isConnected(): bool`
- `public function selectCollection(string $database, string $collection): Renesans\MongoDb\Collection`
- `public function selectDatabase(string $name): Renesans\MongoDb\Database`

## `Renesans\MongoDb\MongoClientOptions`

**final class** · namespace `Renesans\MongoDb`

**Properties**

- `public readonly ?string $tlsCaFile`
- `public readonly ?string $tlsCertificateKeyFile`
- `public readonly ?string $tlsCertificateKeyFilePassword`
- `public readonly bool $tls`
- `public readonly bool $tlsAllowInvalidCertificates`
- `public readonly bool $tlsDisableOCSPEndpointCheck`
- `public readonly bool $tlsDisableOcspEndpointCheck`
- `public readonly bool $tlsInsecure`
- `public readonly float $acquireTimeout`
- `public readonly float $connectTimeout`
- `public readonly float $idleTimeout`
- `public readonly float $maxLifetime`
- `public readonly float $requestTimeout`
- `public readonly float $serverSelectionTimeout`
- `public readonly int $maxConnections`
- `public readonly int $maxIdle`
- `public readonly int $port`
- `public readonly string $appName`
- `public readonly string $authSource`
- `public readonly string $defaultDatabase`
- `public readonly string $host`
- `public readonly string $password`
- `public readonly string $username`

**Methods**

- `public function __construct(string $host = '127.0.0.1', int $port = 27017, string $username = '', string $password = '', string $authSource = 'admin', string $defaultDatabase = 'test', float $connectTimeout = 5.0, float $requestTimeout = 30.0, string $appName = 'renesans-mongodb', ?bool $tls = null, ?string $tlsCaFile = null, ?string $tlsCertificateKeyFile = null, ?string $tlsCertificateKeyFilePassword = null, bool $tlsAllowInvalidCertificates = false, bool $tlsInsecure = false, ?bool $tlsDisableOcspEndpointCheck = null, ?bool $tlsDisableOCSPEndpointCheck = null, float $serverSelectionTimeout = 30.0, int $maxConnections = 100, int $maxIdle = 10, float $idleTimeout = 60.0, float $maxLifetime = 0.0, float $acquireTimeout = 5.0)`
- `public function __debugInfo(): array`
- `public static function fromDsn(string $dsn): Renesans\MongoDb\MongoClientOptions`
- `public static function fromUri(string $uri): Renesans\MongoDb\MongoClientOptions`

## `Renesans\MongoDb\UpdateResult`

**final class** · namespace `Renesans\MongoDb`

**Properties**

- `public readonly Renesans\MongoDb\Bson\ObjectId|string|int|null $upsertedId`
- `public readonly int $matchedCount`
- `public readonly int $modifiedCount`

**Methods**

- `public function __construct(int $matchedCount, int $modifiedCount, Renesans\MongoDb\Bson\ObjectId|string|int|null $upsertedId = null)`
- `public function wasUpserted(): bool`

