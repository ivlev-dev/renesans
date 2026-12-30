# Пакет `renesans/mongodb-odm`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\MongoDb\Odm`, `Renesans\MongoDb\Odm\Attribute`, `Renesans\MongoDb\Odm\Exception`. Публичных типов: 10.

## `Renesans\MongoDb\Odm\Attribute\Document`

**final class** · namespace `Renesans\MongoDb\Odm\Attribute`

**Properties**

- `public readonly ?string $collection`

**Methods**

- `public function __construct(?string $collection = null)`

## `Renesans\MongoDb\Odm\Attribute\Field`

**final class** · namespace `Renesans\MongoDb\Odm\Attribute`

**Properties**

- `public readonly ?string $name`

**Methods**

- `public function __construct(?string $name = null)`

## `Renesans\MongoDb\Odm\Attribute\Id`

**final class** · namespace `Renesans\MongoDb\Odm\Attribute`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\MongoDb\Odm\Attribute\Reference`

**final class** · namespace `Renesans\MongoDb\Odm\Attribute`

**Properties**

- `public readonly ?string $name`
- `public readonly bool $many`
- `public readonly string $targetDocument`

**Methods**

- `public function __construct(string $targetDocument, ?string $name = null, bool $many = false)`

## `Renesans\MongoDb\Odm\ClassMetadata`

**final class** · namespace `Renesans\MongoDb\Odm`

**Properties**

- `public readonly array $fieldMap`
- `public readonly array $properties`
- `public readonly array $propertyDeclaringClass`
- `public readonly array $referenceMap`
- `public readonly bool $idIsString`
- `public readonly string $collection`
- `public readonly string $entityClass`
- `public readonly string $idProperty`
- `public readonly string $idType`

**Methods**

- `public function __construct(string $entityClass, string $collection, string $idProperty, array $fieldMap = [], array $referenceMap = [], array $properties = [], bool $idIsString = false, array $propertyDeclaringClass = [], string $idType = 'object_id')`
- `public function getCollection(): string`
- `public function getEntityClass(): string`
- `public function getFieldMap(): array`
- `public function getFieldName(string $property): string`
- `public function getIdIsString(): bool`
- `public function getIdProperty(): string`
- `public function getIdType(): string`
- `public function getProperties(): array`
- `public function getPropertyDeclaringClass(string $property): string`
- `public function getReference(string $property): ?Renesans\MongoDb\Odm\ReferenceMetadata`
- `public function getReferenceMap(): array`
- `public function hasProperty(string $property): bool`
- `public function isStringId(): bool`

## `Renesans\MongoDb\Odm\DocumentManager`

**final class** · namespace `Renesans\MongoDb\Odm`

**Methods**

- `public function __construct(Renesans\MongoDb\MongoClient $client, string $databaseName, ?Renesans\MongoDb\Odm\MetadataFactory $factory = null)`
- `public function clear(): void`
- `public function contains(object $document): bool`
- `public function count(string $class, array $criteria = []): int`
- `public function find(string $class, mixed $id): ?object`
- `public function findAll(string $class): array`
- `public function findBy(string $class, array $criteria = [], ?int $limit = null, ?int $offset = null, array $sort = []): array`
- `public function findOneBy(string $class, array $criteria): ?object`
- `public function flush(): void`
- `public function getClient(): Renesans\MongoDb\MongoClient`
- `public function getDatabaseName(): string`
- `public function getMetadata(string $class): Renesans\MongoDb\Odm\ClassMetadata`
- `public function getRepository(string $class): Renesans\MongoDb\Odm\DocumentRepository`
- `public function persist(object $document): void`
- `public function remove(object $document): void`

## `Renesans\MongoDb\Odm\DocumentRepository`

**final class** · namespace `Renesans\MongoDb\Odm`

**Methods**

- `public function __construct(Renesans\MongoDb\Odm\DocumentManager $manager, string $class)`
- `public function count(array $criteria = []): int`
- `public function find(mixed $id): ?object`
- `public function findAll(): array`
- `public function findBy(array $criteria = [], ?int $limit = null, ?int $offset = null, array $sort = []): array`
- `public function findOneBy(array $criteria): ?object`
- `public function getClass(): string`
- `public function getDocumentManager(): Renesans\MongoDb\Odm\DocumentManager`

## `Renesans\MongoDb\Odm\Exception\OdmException`

**final class** · namespace `Renesans\MongoDb\Odm\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\MongoDb\Odm\MetadataFactory`

**final class** · namespace `Renesans\MongoDb\Odm`

**Methods**

- `public function clearCache(): void`
- `public function getMetadata(string $class): Renesans\MongoDb\Odm\ClassMetadata`

## `Renesans\MongoDb\Odm\ReferenceMetadata`

**final class** · namespace `Renesans\MongoDb\Odm`

**Properties**

- `public readonly bool $many`
- `public readonly string $name`
- `public readonly string $targetClass`

**Methods**

- `public function __construct(string $targetClass, string $name, bool $many = false)`
- `public function getName(): string`
- `public function getTargetClass(): string`
- `public function isMany(): bool`

