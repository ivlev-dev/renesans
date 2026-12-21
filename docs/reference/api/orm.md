# Пакет `renesans/orm`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Orm`, `Renesans\Orm\Attribute`, `Renesans\Orm\Collection`, `Renesans\Orm\Command`, `Renesans\Orm\Exception`, `Renesans\Orm\Metadata`, `Renesans\Orm\Metadata\Xml`. Публичных типов: 41.

## `Renesans\Orm\Attribute\Column`

**final class** · namespace `Renesans\Orm\Attribute`

**Cases / Constants**

- `public const TYPES = [0 => 'int', 1 => 'bigint', 2 => 'smallint', 3 => 'string', 4 => 'text', 5 => 'bool', 6 => 'float', 7 => 'decimal', 8 => 'datetime', 9 => 'date', 10 => 'json', 11 => 'binary', 12 => 'uuid']`

**Properties**

- `public readonly ?int $length`
- `public readonly ?int $precision`
- `public readonly ?int $scale`
- `public readonly ?string $name`
- `public readonly bool $generated`
- `public readonly bool $nullable`
- `public readonly bool $primary`
- `public readonly bool $unique`
- `public readonly mixed $default`
- `public readonly string $type`

**Methods**

- `public function __construct(string $type, ?string $name = null, bool $primary = false, bool $generated = false, bool $nullable = false, ?int $length = null, ?int $precision = null, ?int $scale = null, mixed $default = null, bool $unique = false)`

## `Renesans\Orm\Attribute\Embedded`

**final class** · namespace `Renesans\Orm\Attribute`

**Properties**

- `public readonly ?string $prefix`

**Methods**

- `public function __construct(?string $prefix = null)`

## `Renesans\Orm\Attribute\Entity`

**final class** · namespace `Renesans\Orm\Attribute`

**Properties**

- `public readonly ?string $repositoryClass`
- `public readonly ?string $table`

**Methods**

- `public function __construct(?string $table = null, ?string $repositoryClass = null)`

## `Renesans\Orm\Attribute\ManyToMany`

**final class** · namespace `Renesans\Orm\Attribute`

**Properties**

- `public readonly ?string $inversedBy`
- `public readonly ?string $joinTable`
- `public readonly ?string $mappedBy`
- `public readonly array $cascade`
- `public readonly array $inverseJoinColumns`
- `public readonly array $joinColumns`
- `public readonly string $fetch`
- `public readonly string $targetEntity`

**Methods**

- `public function __construct(string $targetEntity, ?string $mappedBy = null, ?string $inversedBy = null, ?string $joinTable = null, array $joinColumns = [], array $inverseJoinColumns = [], array $cascade = [], string $fetch = 'lazy')`

## `Renesans\Orm\Attribute\ManyToOne`

**final class** · namespace `Renesans\Orm\Attribute`

**Properties**

- `public readonly ?string $inversedBy`
- `public readonly array $cascade`
- `public readonly bool $nullable`
- `public readonly string $fetch`
- `public readonly string $targetEntity`

**Methods**

- `public function __construct(string $targetEntity, ?string $inversedBy = null, bool $nullable = false, array $cascade = [], string $fetch = 'lazy')`

## `Renesans\Orm\Attribute\OneToMany`

**final class** · namespace `Renesans\Orm\Attribute`

**Properties**

- `public readonly array $cascade`
- `public readonly array $orderBy`
- `public readonly bool $orphanRemoval`
- `public readonly string $fetch`
- `public readonly string $mappedBy`
- `public readonly string $targetEntity`

**Methods**

- `public function __construct(string $targetEntity, string $mappedBy, array $cascade = [], bool $orphanRemoval = false, array $orderBy = [], string $fetch = 'lazy')`

## `Renesans\Orm\Attribute\OneToOne`

**final class** · namespace `Renesans\Orm\Attribute`

**Properties**

- `public readonly ?string $inversedBy`
- `public readonly ?string $mappedBy`
- `public readonly array $cascade`
- `public readonly bool $orphanRemoval`
- `public readonly string $fetch`
- `public readonly string $targetEntity`

**Methods**

- `public function __construct(string $targetEntity, ?string $mappedBy = null, ?string $inversedBy = null, array $cascade = [], bool $orphanRemoval = false, string $fetch = 'lazy')`

## `Renesans\Orm\Attribute\SoftDelete`

**final class** · namespace `Renesans\Orm\Attribute`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Orm\Attribute\Version`

**final class** · namespace `Renesans\Orm\Attribute`

**Methods**

- `public function __construct()`

## `Renesans\Orm\Collection\ArrayCollection`

**final class** · namespace `Renesans\Orm\Collection`

- Реализует: `ArrayAccess`, `Countable`, `IteratorAggregate`, `Renesans\Orm\Collection\Collection`, `Traversable`

**Methods**

- `public function __construct(iterable $elements = [])`
- `public function add(mixed $element): bool`
- `public function clear(): void`
- `public function contains(mixed $element): bool`
- `public function count(): int`
- `public function filter(callable $callback): Renesans\Orm\Collection\Collection`
- `public function first(): mixed`
- `public function getIterator(): ArrayIterator`
- `public function isEmpty(): bool`
- `public function map(callable $callback): array`
- `public function offsetExists(mixed $offset): bool`
- `public function offsetGet(mixed $offset): mixed`
- `public function offsetSet(mixed $offset, mixed $value): void`
- `public function offsetUnset(mixed $offset): void`
- `public function remove(mixed $element): mixed`
- `public function toArray(): array`

## `Renesans\Orm\Collection\Collection`

**interface** · namespace `Renesans\Orm\Collection`

- Расширяет интерфейсы: `ArrayAccess`, `Countable`, `IteratorAggregate`, `Traversable`

**Methods**

- `public function add(mixed $element): bool`
- `public function clear(): void`
- `public function contains(mixed $element): bool`
- `public function count(): int`
- `public function filter(callable $callback): Renesans\Orm\Collection\Collection`
- `public function first(): mixed`
- `public function isEmpty(): bool`
- `public function map(callable $callback): array`
- `public function remove(mixed $element): mixed`
- `public function toArray(): array`

## `Renesans\Orm\Collection\PersistentCollection`

**final class** · namespace `Renesans\Orm\Collection`

- Реализует: `ArrayAccess`, `Countable`, `IteratorAggregate`, `Renesans\Orm\Collection\Collection`, `Traversable`

**Methods**

- `public function __construct(?Renesans\Orm\EntityManager $entityManager = null, ?object $owner = null, ?Renesans\Orm\Metadata\AssociationMetadata $association = null, ?Closure $loader = null)`
- `public function add(mixed $element): bool`
- `public function clear(): void`
- `public function clearPendingChanges(): void`
- `public function contains(mixed $element): bool`
- `public function count(): int`
- `public function filter(callable $callback): Renesans\Orm\Collection\Collection`
- `public function first(): mixed`
- `public function getAssociation(): ?Renesans\Orm\Metadata\AssociationMetadata`
- `public function getEntityManager(): ?Renesans\Orm\EntityManager`
- `public function getIterator(): ArrayIterator`
- `public function getOwner(): ?object`
- `public function getPendingAdded(): array`
- `public function getPendingRemoved(): array`
- `public function hasPendingChanges(): bool`
- `public function initialize(): void`
- `public function initializeWith(array $elements): void`
- `public function isEmpty(): bool`
- `public function isInitialized(): bool`
- `public function map(callable $callback): array`
- `public function offsetExists(mixed $offset): bool`
- `public function offsetGet(mixed $offset): mixed`
- `public function offsetSet(mixed $offset, mixed $value): void`
- `public function offsetUnset(mixed $offset): void`
- `public function remove(mixed $element): mixed`
- `public function toArray(): array`

## `Renesans\Orm\Command\MakeEntityCommand`

**final class** · namespace `Renesans\Orm\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Orm\Command\SchemaCreateCommand`

**final class** · namespace `Renesans\Orm\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Orm\Command\SchemaDropCommand`

**final class** · namespace `Renesans\Orm\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Orm\EntityManager`

**final class** · namespace `Renesans\Orm`

DataMapper entity manager. Lazy to-one references are implemented with generated proxy subclasses that override public non-final methods of entities with private/protected state. For final entity classes or classes without overridable public methods the manager falls back to an eager find() so getReference() always returns a usable entity or throws EntityNotFoundException.

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, ?Renesans\Orm\Metadata\MetadataFactory $metadataFactory = null, ?Renesans\Orm\EventManager $events = null)`
- `public function associationIdentifier(Renesans\Orm\Metadata\AssociationMetadata $association, ?object $target): array`
- `public function buildIdentityKey(Renesans\Orm\Metadata\ClassMetadata $metadata, array $values): string`
- `public function buildSnapshot(Renesans\Orm\Metadata\ClassMetadata $metadata, object $entity): array`
- `public function buildSnapshotFromRow(Renesans\Orm\Metadata\ClassMetadata $metadata, array $row): array`
- `public function clear(): void`
- `public function contains(object $entity): bool`
- `public function count(string $class, array $criteria = [], array $options = []): int`
- `public function detach(object $entity): void`
- `public function find(string $class, mixed $id, array $options = []): ?object`
- `public function findAll(string $class, array $options = []): array`
- `public function findBy(string $class, array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null, array $options = []): array`
- `public function findOneBy(string $class, array $criteria, ?array $orderBy = null, array $options = []): ?object`
- `public function flush(): void`
- `public function getClassMetadata(string $class): Renesans\Orm\Metadata\ClassMetadata`
- `public function getConnection(): Renesans\Database\ConnectionInterface`
- `public function getEntityClass(object|string $entity): string`
- `public function getEventManager(): Renesans\Orm\EventManager`
- `public function getIdentifierValues(Renesans\Orm\Metadata\ClassMetadata $metadata, object $entity): array`
- `public function getMetadataFactory(): Renesans\Orm\Metadata\MetadataFactory`
- `public function getReference(string $class, mixed $id): object`
- `public function getRepository(string $class): Renesans\Orm\EntityRepositoryInterface`
- `public function getUnitOfWork(): Renesans\Orm\UnitOfWork`
- `public function hydrateEntities(Renesans\Orm\Metadata\ClassMetadata $metadata, array $rows): array`
- `public function hydrateEntity(Renesans\Orm\Metadata\ClassMetadata $metadata, array $row, ?string $identityKey = null): object`
- `public function initializeProxy(object $proxy): void`
- `public function normalizeIdentifier(Renesans\Orm\Metadata\ClassMetadata $metadata, mixed $id): array`
- `public function paginate(string $class, array $criteria = [], int $page = 1, int $perPage = Renesans\Orm\Paginator::DEFAULT_PER_PAGE, ?array $orderBy = null, array $options = []): Renesans\Orm\Paginator`
- `public function persist(object $entity): void`
- `public function refresh(object $entity): void`
- `public function remove(object $entity): void`
- `public function restore(object $entity): void`
- `public function targetIdentifierType(Renesans\Orm\Metadata\AssociationMetadata $association): string`
- `public function transaction(callable $callback): mixed`
- `public function wrapInTransaction(callable $callback): mixed`

## `Renesans\Orm\EntityRepository`

**class** · namespace `Renesans\Orm`

- Реализует: `Renesans\Orm\EntityRepositoryInterface`

**Methods**

- `public function __construct(Renesans\Orm\EntityManager $entityManager, string $className)`
- `public function count(array $criteria = [], array $options = []): int`
- `public function find(mixed $id, array $options = []): ?object`
- `public function findAll(array $options = []): array`
- `public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null, array $options = []): array`
- `public function findOneBy(array $criteria, ?array $orderBy = null, array $options = []): ?object`
- `public function getClassName(): string`
- `public function getEntityManager(): Renesans\Orm\EntityManager`
- `public function getMetadata(): Renesans\Orm\Metadata\ClassMetadata`
- `public function paginate(array $criteria = [], int $page = 1, int $perPage = Renesans\Orm\Paginator::DEFAULT_PER_PAGE, ?array $orderBy = null, array $options = []): Renesans\Orm\Paginator`
- `public function remove(object $entity, bool $flush = true): void`
- `public function save(object $entity, bool $flush = true): void`

## `Renesans\Orm\EntityRepositoryInterface`

**interface** · namespace `Renesans\Orm`

**Methods**

- `public function count(array $criteria = [], array $options = []): int`
- `public function find(mixed $id, array $options = []): ?object`
- `public function findAll(array $options = []): array`
- `public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null, array $options = []): array`
- `public function findOneBy(array $criteria, ?array $orderBy = null, array $options = []): ?object`
- `public function getClassName(): string`
- `public function getEntityManager(): Renesans\Orm\EntityManager`
- `public function paginate(array $criteria = [], int $page = 1, int $perPage = Renesans\Orm\Paginator::DEFAULT_PER_PAGE, ?array $orderBy = null, array $options = []): Renesans\Orm\Paginator`
- `public function remove(object $entity, bool $flush = true): void`
- `public function save(object $entity, bool $flush = true): void`

## `Renesans\Orm\EventManager`

**final class** · namespace `Renesans\Orm`

**Cases / Constants**

- `public const ON_CLEAR = 'onClear'`
- `public const POST_FLUSH = 'postFlush'`
- `public const POST_LOAD = 'postLoad'`
- `public const POST_PERSIST = 'postPersist'`
- `public const POST_REMOVE = 'postRemove'`
- `public const POST_UPDATE = 'postUpdate'`
- `public const PRE_FLUSH = 'preFlush'`
- `public const PRE_PERSIST = 'prePersist'`
- `public const PRE_REMOVE = 'preRemove'`
- `public const PRE_UPDATE = 'preUpdate'`

**Methods**

- `public function addEventListener(string $event, callable $listener): void`
- `public function clear(): void`
- `public function dispatch(string $event, object $entity, ?Renesans\Orm\EntityManager $em = null): void`
- `public function getEvents(): array`
- `public function hasListeners(string $event): bool`
- `public function removeEventListener(string $event, callable $listener): void`

## `Renesans\Orm\Exception\EntityNotFoundException`

**final class** · namespace `Renesans\Orm\Exception`

- Наследует: `Renesans\Orm\Exception\OrmException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Orm\Exception\MappingException`

**final class** · namespace `Renesans\Orm\Exception`

- Наследует: `Renesans\Orm\Exception\OrmException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Orm\Exception\OptimisticLockException`

**final class** · namespace `Renesans\Orm\Exception`

- Наследует: `Renesans\Orm\Exception\OrmException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Orm\Exception\OrmException`

**class** · namespace `Renesans\Orm\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Orm\Exception\ProxyException`

**final class** · namespace `Renesans\Orm\Exception`

- Наследует: `Renesans\Orm\Exception\OrmException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Orm\Exception\TransactionRequiredException`

**final class** · namespace `Renesans\Orm\Exception`

- Наследует: `Renesans\Orm\Exception\OrmException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Orm\Metadata\AssociationMetadata`

**final class** · namespace `Renesans\Orm\Metadata`

**Cases / Constants**

- `public const MANY_TO_MANY = 'many_to_many'`
- `public const MANY_TO_ONE = 'many_to_one'`
- `public const ONE_TO_MANY = 'one_to_many'`
- `public const ONE_TO_ONE = 'one_to_one'`

**Properties**

- `public readonly ?string $columnName`
- `public readonly ?string $inversedBy`
- `public readonly ?string $joinTable`
- `public readonly ?string $mappedBy`
- `public readonly array $cascade`
- `public readonly array $inverseJoinColumns`
- `public readonly array $joinColumns`
- `public readonly array $orderBy`
- `public readonly bool $nullable`
- `public readonly bool $orphanRemoval`
- `public readonly bool $owning`
- `public readonly string $fetch`
- `public readonly string $propertyName`
- `public readonly string $targetEntity`
- `public readonly string $type`

**Methods**

- `public function __construct(string $propertyName, string $type, string $targetEntity, ?string $mappedBy = null, ?string $inversedBy = null, array $cascade = [], bool $orphanRemoval = false, string $fetch = 'lazy', ?string $joinTable = null, array $joinColumns = [], array $inverseJoinColumns = [], array $orderBy = [], bool $nullable = false, ?string $columnName = null, bool $owning = false)`
- `public function getInverseJoinColumn(): string`
- `public function getJoinColumn(): string`
- `public function hasCascade(string $operation): bool`
- `public function isEager(): bool`
- `public function isOwning(): bool`
- `public function isToMany(): bool`
- `public function isToOne(): bool`

## `Renesans\Orm\Metadata\ClassMetadata`

**final class** · namespace `Renesans\Orm\Metadata`

**Properties**

- `public readonly ?string $repositoryClass`
- `public readonly ?string $softDeleteProperty`
- `public readonly ?string $versionProperty`
- `public readonly array $associations`
- `public readonly array $idProperties`
- `public readonly array $properties`
- `public readonly string $className`
- `public readonly string $tableName`

**Methods**

- `public function __construct(string $className, string $tableName, array $properties, array $associations, array $idProperties, ?string $versionProperty = null, ?string $repositoryClass = null, ?string $softDeleteProperty = null)`
- `public function getAssociation(string $name): ?Renesans\Orm\Metadata\AssociationMetadata`
- `public function getColumnName(string $propertyName): ?string`
- `public function getIdentifierColumnNames(): array`
- `public function getProperty(string $name): ?Renesans\Orm\Metadata\PropertyMetadata`
- `public function getPropertyNameByColumn(string $columnName): ?string`
- `public function getSingleIdentifierProperty(): ?string`
- `public function getSoftDeleteColumnName(): ?string`
- `public function getSoftDeleteProperty(): ?Renesans\Orm\Metadata\PropertyMetadata`
- `public function getVersionProperty(): ?Renesans\Orm\Metadata\PropertyMetadata`
- `public function hasAssociation(string $name): bool`
- `public function hasProperty(string $name): bool`
- `public function isIdentifier(string $propertyName): bool`
- `public function isSoftDeletable(): bool`

## `Renesans\Orm\Metadata\MetadataFactory`

**final class** · namespace `Renesans\Orm\Metadata`

**Methods**

- `public function __construct(?Renesans\Reflection\ReflectionCache $reflection = null, ?Renesans\Orm\Metadata\Xml\XmlMappingLoader $xmlLoader = null)`
- `public function clearCache(): void`
- `public function getAllMetadata(): array`
- `public function getMetadata(string $class): Renesans\Orm\Metadata\ClassMetadata`
- `public function getXmlLoader(): ?Renesans\Orm\Metadata\Xml\XmlMappingLoader`
- `public function setXmlLoader(?Renesans\Orm\Metadata\Xml\XmlMappingLoader $xmlLoader): void`

## `Renesans\Orm\Metadata\PropertyMetadata`

**final class** · namespace `Renesans\Orm\Metadata`

**Properties**

- `public readonly ?int $length`
- `public readonly ?int $precision`
- `public readonly ?int $scale`
- `public readonly bool $generated`
- `public readonly bool $isVersion`
- `public readonly bool $nullable`
- `public readonly bool $primary`
- `public readonly bool $unique`
- `public readonly mixed $default`
- `public readonly string $columnName`
- `public readonly string $declaringClass`
- `public readonly string $propertyName`
- `public readonly string $type`

**Methods**

- `public function __construct(string $propertyName, string $columnName, string $type, bool $primary = false, bool $generated = false, bool $nullable = false, ?int $length = null, ?int $precision = null, ?int $scale = null, mixed $default = null, bool $isVersion = false, bool $unique = false, string $declaringClass = '')`

## `Renesans\Orm\Metadata\Xml\XmlMappingLoader`

**final class** · namespace `Renesans\Orm\Metadata\Xml`

**Methods**

- `public function __construct(array $paths = [])`
- `public function classes(): array`
- `public function getEntityMapping(string $class): ?array`
- `public function getRaw(string $class): array`
- `public function has(string $class): bool`
- `public function load(): array`

## `Renesans\Orm\OrmServiceProvider`

**final class** · namespace `Renesans\Orm`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Orm\Paginator`

**final class** · namespace `Renesans\Orm`

- Реализует: `Countable`, `IteratorAggregate`, `JsonSerializable`, `Renesans\Orm\PaginatorInterface`, `Traversable`

**Cases / Constants**

- `public const DEFAULT_PER_PAGE = 20`
- `public const MAX_PER_PAGE = 100`

**Methods**

- `public function __construct(array $items, int $total, int $page, int $perPage, ?string $path = null, array $query = [], string $pageParameter = 'page')`
- `public function count(): int`
- `public static function fromOptions(array $items, int $total, int $page, int $perPage, array $options = []): Renesans\Orm\Paginator`
- `public function getItems(): array`
- `public function getIterator(): Traversable`
- `public function getLastPage(): int`
- `public function getNextPage(): ?int`
- `public function getOffset(): int`
- `public function getPage(): int`
- `public function getPageParameter(): string`
- `public function getPageUrl(int $page): ?string`
- `public function getPath(): ?string`
- `public function getPerPage(): int`
- `public function getPreviousPage(): ?int`
- `public function getQuery(): array`
- `public function getTotal(): int`
- `public function getUrls(): array`
- `public function hasNext(): bool`
- `public function hasNextPage(): bool`
- `public function hasPrev(): bool`
- `public function hasPreviousPage(): bool`
- `public function isEmpty(): bool`
- `public function items(): array`
- `public function jsonSerialize(): array`
- `public function toArray(): array`
- `public static function validatePagination(int $page, int $perPage, array $options = []): void`

## `Renesans\Orm\PaginatorInterface`

**interface** · namespace `Renesans\Orm`

- Расширяет интерфейсы: `Countable`, `IteratorAggregate`, `JsonSerializable`, `Traversable`

**Methods**

- `public function getItems(): array`
- `public function getIterator(): Traversable`
- `public function getLastPage(): int`
- `public function getNextPage(): ?int`
- `public function getOffset(): int`
- `public function getPage(): int`
- `public function getPageUrl(int $page): ?string`
- `public function getPerPage(): int`
- `public function getPreviousPage(): ?int`
- `public function getTotal(): int`
- `public function hasNext(): bool`
- `public function hasNextPage(): bool`
- `public function hasPrev(): bool`
- `public function hasPreviousPage(): bool`
- `public function isEmpty(): bool`
- `public function toArray(): array`

## `Renesans\Orm\Query`

**final class** · namespace `Renesans\Orm`

**Methods**

- `public function __construct(Renesans\Orm\EntityManager $entityManager, Renesans\Orm\Metadata\ClassMetadata $metadata, string $sql, array $parameters = [], bool $entitySelect = true, ?Closure $countProvider = null, ?Closure $pageProvider = null)`
- `public function execute(): array`
- `public function getArrayResult(): array`
- `public function getOneOrNullResult(): ?object`
- `public function getParameters(): array`
- `public function getResult(): array`
- `public function getSQL(): string`
- `public function getScalarResult(): array`
- `public function getSingleScalarResult(): mixed`
- `public function paginate(int $page = 1, int $perPage = Renesans\Orm\Paginator::DEFAULT_PER_PAGE, array $options = []): Renesans\Orm\Paginator`

## `Renesans\Orm\QueryBuilder`

**final class** · namespace `Renesans\Orm`

**Methods**

- `public function __construct(Renesans\Orm\EntityManager $entityManager, string $entityClass, string $alias = 'e')`
- `public function addGroupBy(string $expr): Renesans\Orm\QueryBuilder`
- `public function addOrderBy(string $expr, ?string $direction = null): Renesans\Orm\QueryBuilder`
- `public function addSelect(string $expr): Renesans\Orm\QueryBuilder`
- `public function andHaving(string $expr, mixed ...$params): Renesans\Orm\QueryBuilder`
- `public function andWhere(string $expr, mixed ...$params): Renesans\Orm\QueryBuilder`
- `public function andWhereCriteria(array $criteria): Renesans\Orm\QueryBuilder`
- `public function delete(): int` — Executes a bulk DELETE for the current where()/andWhere()/orWhere() conditions and returns the number of affected rows. Bulk DML bypasses the UnitOfWork, events, cascades, soft-delete handling and the identity map; call EntityManager::clear() or detach() if affected entities are managed.
- `public function getArrayResult(): array`
- `public function getOneOrNullResult(): ?object`
- `public function getParameters(): array`
- `public function getQuery(): Renesans\Orm\Query`
- `public function getResult(): array`
- `public function getSQL(): string`
- `public function getScalarResult(): array`
- `public function getSingleScalarResult(): mixed`
- `public function groupBy(string $expr): Renesans\Orm\QueryBuilder`
- `public function having(string $expr, mixed ...$params): Renesans\Orm\QueryBuilder`
- `public function innerJoin(string $association, string $alias, ?string $condition = null): Renesans\Orm\QueryBuilder`
- `public function join(string $association, string $alias, ?string $conditionType = null, ?string $condition = null): Renesans\Orm\QueryBuilder`
- `public function leftJoin(string $association, string $alias, ?string $condition = null): Renesans\Orm\QueryBuilder`
- `public function onlyDeleted(bool $onlyDeleted = true): Renesans\Orm\QueryBuilder`
- `public function orHaving(string $expr, mixed ...$params): Renesans\Orm\QueryBuilder`
- `public function orWhere(string $expr, mixed ...$params): Renesans\Orm\QueryBuilder`
- `public function orWhereCriteria(array $criteria): Renesans\Orm\QueryBuilder`
- `public function orderBy(string $expr, ?string $direction = null): Renesans\Orm\QueryBuilder`
- `public function paginate(int $page = 1, int $perPage = Renesans\Orm\Paginator::DEFAULT_PER_PAGE, array $options = []): Renesans\Orm\Paginator`
- `public function select(?string $expr = null): Renesans\Orm\QueryBuilder`
- `public function set(string $field, mixed $value): Renesans\Orm\QueryBuilder`
- `public function setFirstResult(?int $firstResult): Renesans\Orm\QueryBuilder`
- `public function setMaxResults(?int $maxResults): Renesans\Orm\QueryBuilder`
- `public function setParameter(string $name, mixed $value): Renesans\Orm\QueryBuilder`
- `public function setParameters(array $params): Renesans\Orm\QueryBuilder`
- `public function update(): int` — Executes a bulk UPDATE for the current where()/andWhere()/orWhere() conditions and returns the number of affected rows. Bulk DML bypasses the UnitOfWork, events, optimistic locking and the identity map; call EntityManager::clear() or detach() if affected entities are managed.
- `public function where(string $expr, mixed ...$params): Renesans\Orm\QueryBuilder`
- `public function whereCriteria(array $criteria): Renesans\Orm\QueryBuilder`
- `public function withDeleted(bool $withDeleted = true): Renesans\Orm\QueryBuilder`

## `Renesans\Orm\SchemaTool`

**final class** · namespace `Renesans\Orm`

**Methods**

- `public function __construct(Renesans\Orm\EntityManager $entityManager, array $classes)`
- `public function createSchema(): void`
- `public function dropSchema(): void`
- `public function getColumnDefinitions(string $table): array`
- `public function getCreateSql(): array`
- `public function getCreateTableSql(string $table): ?string`
- `public function getDropSql(): array`
- `public function getEntityTableNames(): array`
- `public function getJoinTableNames(): array`
- `public function isJoinTable(string $table): bool`

## `Renesans\Orm\ServiceEntityRepository`

**abstract class** · namespace `Renesans\Orm`

Base repository for entity-specific repositories that receive entity metadata from the EntityManager during creation.

- Наследует: `Renesans\Orm\EntityRepository`
- Реализует: `Renesans\Orm\EntityRepositoryInterface`

**Methods**

- `public function __construct(Renesans\Orm\EntityManager $entityManager, Renesans\Orm\Metadata\ClassMetadata $metadata)`

## `Renesans\Orm\SoftDeletableEntity`

**abstract class** · namespace `Renesans\Orm`

- Реализует: `Renesans\Orm\SoftDeletableInterface`

**Methods**

- `public function getDeletedAt(): ?DateTimeImmutable`
- `public function isDeleted(): bool`
- `public function setDeletedAt(?DateTimeImmutable $deletedAt): void`

## `Renesans\Orm\SoftDeletableInterface`

**interface** · namespace `Renesans\Orm`

**Methods**

- `public function getDeletedAt(): ?DateTimeImmutable`
- `public function isDeleted(): bool`
- `public function setDeletedAt(?DateTimeImmutable $deletedAt): void`

## `Renesans\Orm\SoftDeletableTrait`

**trait** · namespace `Renesans\Orm`

**Methods**

- `public function getDeletedAt(): ?DateTimeImmutable`
- `public function isDeleted(): bool`
- `public function setDeletedAt(?DateTimeImmutable $deletedAt): void`

## `Renesans\Orm\UnitOfWork`

**final class** · namespace `Renesans\Orm`

**Methods**

- `public function __construct(Renesans\Orm\EntityManager $entityManager)`
- `public function cancelScheduledChanges(object $entity): void`
- `public function clear(): void`
- `public function commit(bool $reuseComputedChanges = false): void`
- `public function computeChangeSet(object $entity): array`
- `public function computeChangeSets(): void`
- `public function contains(object $entity): bool`
- `public function detach(object $entity): void`
- `public function findByIdentity(Renesans\Orm\Metadata\ClassMetadata $metadata, array $values): ?object`
- `public function findByIdentityKey(string $key): ?object`
- `public function getKnownEntities(): array`
- `public function getLastAffectedEntities(): array`
- `public function getManagedEntities(): array`
- `public function hasChanges(): bool`
- `public function isScheduledInsert(object $entity): bool`
- `public function onCollectionItemAdded(object $owner, object $item, Renesans\Orm\Metadata\AssociationMetadata $association): void`
- `public function onCollectionItemRemoved(object $owner, object $item, Renesans\Orm\Metadata\AssociationMetadata $association): void`
- `public function onCommitSuccess(): void`
- `public function persist(object $entity): void`
- `public function registerManaged(object $entity, Renesans\Orm\Metadata\ClassMetadata $metadata, array $snapshot): void`
- `public function registerManagedWithIdentity(object $entity, Renesans\Orm\Metadata\ClassMetadata $metadata, array $snapshot, ?string $key): void`
- `public function registerProxy(object $proxy, Renesans\Orm\Metadata\ClassMetadata $metadata, array $values): void`
- `public function remove(object $entity): void`
- `public function restore(object $entity): void`
- `public function syncBackReferences(): void`

