<?php

declare(strict_types=1);

namespace Renesans\Orm;

use DateTimeInterface;
use ReflectionClass;
use Renesans\Database\ConnectionInterface;
use Renesans\Orm\Collection\Collection;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\Exception\EntityNotFoundException;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Exception\ProxyException;
use Renesans\Orm\Internal\NamingStrategy;
use Renesans\Orm\Internal\ProxyGenerator;
use Renesans\Orm\Internal\ProxyHelper;
use Renesans\Orm\Internal\ReflectionHelper;
use Renesans\Orm\Internal\SqlHelper;
use Renesans\Orm\Internal\TypeConverter;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use Renesans\Orm\Metadata\MetadataFactory;
use Throwable;
use WeakMap;

/**
 * DataMapper entity manager.
 *
 * Lazy to-one references are implemented with generated proxy subclasses that
 * override public non-final methods of entities with private/protected state.
 * For final entity classes or classes without overridable public methods the
 * manager falls back to an eager find() so getReference() always returns a
 * usable entity or throws EntityNotFoundException.
 */
final class EntityManager
{
    private readonly MetadataFactory $metadataFactory;

    private readonly EventManager $events;

    private readonly UnitOfWork $unitOfWork;

    /** @var array<string, EntityRepository> */
    private array $repositories = [];

    /** @var WeakMap<ClassMetadata, string> */
    private WeakMap $findSqlCache;

    /** @var array<string, ReflectionClass<object>> */
    private array $proxyReflections = [];

    private ?string $normalizedDriver = null;

    public function __construct(
        private readonly ConnectionInterface $connection,
        ?MetadataFactory $metadataFactory = null,
        ?EventManager $events = null,
    ) {
        $this->metadataFactory = $metadataFactory ?? new MetadataFactory();
        $this->events = $events ?? new EventManager();
        $this->unitOfWork = new UnitOfWork($this);
        $this->findSqlCache = new WeakMap();
    }

    public function getConnection(): ConnectionInterface
    {
        return $this->connection;
    }

    public function getMetadataFactory(): MetadataFactory
    {
        return $this->metadataFactory;
    }

    public function getEventManager(): EventManager
    {
        return $this->events;
    }

    public function getUnitOfWork(): UnitOfWork
    {
        return $this->unitOfWork;
    }

    public function getClassMetadata(string $class): ClassMetadata
    {
        $entityClass = ProxyHelper::isProxy($class) ? ProxyHelper::entityClass($class) : $class;

        return $this->metadataFactory->getMetadata($entityClass);
    }

    public function getEntityClass(object|string $entity): string
    {
        return ProxyHelper::entityClass($entity);
    }

    public function find(string $class, mixed $id): ?object
    {
        $metadata = $this->getClassMetadata($class);
        $values = $this->normalizeIdentifier($metadata, $id);
        $identityKey = $this->buildIdentityKey($metadata, $values);

        $existing = $this->unitOfWork->findByIdentityKey($identityKey);

        if ($existing !== null) {
            return $existing;
        }

        $row = $this->fetchRowByIdentifier($metadata, $values);

        if ($row === null) {
            return null;
        }

        return $this->hydrateEntity($metadata, $row, $identityKey);
    }

    /**
     * @return list<object>
     */
    public function findAll(string $class): array
    {
        return $this->findBy($class, []);
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<array-key, string>|null $orderBy
     * @return list<object>
     */
    public function findBy(string $class, array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array
    {
        $metadata = $this->getClassMetadata($class);
        $driver = $this->driverName();

        $sql = 'SELECT * FROM ' . SqlHelper::quoteTable($metadata->tableName, $driver);
        $where = [];
        $params = [];

        foreach ($criteria as $field => $value) {
            if (!is_string($field) || $field === '') {
                throw new MappingException('Criteria field name must be a non-empty string');
            }

            $property = $metadata->getProperty($field);

            if ($property !== null) {
                $column = $property->columnName;
                $type = $property->type;
                $isAssociation = false;
                $association = null;
                $identifierType = null;
            } else {
                $associationMetadata = $metadata->getAssociation($field);

                if ($associationMetadata === null || $associationMetadata->columnName === null) {
                    $byColumn = $metadata->getPropertyNameByColumn($field);

                    if ($byColumn !== null) {
                        $property = $metadata->properties[$byColumn] ?? null;
                    }

                    if ($property !== null) {
                        $column = $property->columnName;
                        $type = $property->type;
                        $isAssociation = false;
                        $association = null;
                        $identifierType = null;
                    } else {
                        throw new MappingException("Unknown field '$field' for entity '{$metadata->className}'");
                    }
                } else {
                    $column = $associationMetadata->columnName;
                    $isAssociation = true;
                    $association = $associationMetadata;
                    $type = 'string';
                    $identifierType = $this->targetIdentifierType($associationMetadata);
                }
            }

            if ($value === null) {
                $where[] = SqlHelper::quoteColumn($column, $driver) . ' IS NULL';
                continue;
            }

            if ($isAssociation && is_object($value)) {
                $identifier = $this->associationIdentifier($association, $value);

                if ($identifier['value'] === null) {
                    $where[] = SqlHelper::quoteColumn($column, $driver) . ' IS NULL';
                    continue;
                }

                $where[] = SqlHelper::quoteColumn($column, $driver) . ' = ?';
                $params[] = $identifier['value'];
                continue;
            }

            if (is_array($value)) {
                if ($value === []) {
                    return [];
                }

                $placeholders = [];

                foreach ($value as $item) {
                    $placeholders[] = '?';
                    $params[] = $isAssociation
                        ? TypeConverter::toDatabase($item, (string) $identifierType)
                        : TypeConverter::toDatabase($item, $type);
                }

                $where[] = SqlHelper::quoteColumn($column, $driver) . ' IN (' . implode(', ', $placeholders) . ')';
                continue;
            }

            $where[] = SqlHelper::quoteColumn($column, $driver) . ' = ?';
            $params[] = $isAssociation
                ? TypeConverter::toDatabase($value, (string) $identifierType)
                : TypeConverter::toDatabase($value, $type);
        }

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        if ($orderBy !== null && $orderBy !== []) {
            $orderParts = [];

            foreach ($orderBy as $field => $direction) {
                if (!is_string($field) || $field === '') {
                    throw new MappingException('Order field name must be a non-empty string');
                }

                $column = $metadata->getColumnName($field);

                if ($column === null) {
                    throw new MappingException("Unknown order field '$field' for entity '{$metadata->className}'");
                }

                $upper = strtoupper((string) $direction);

                if ($upper !== 'ASC' && $upper !== 'DESC') {
                    throw new MappingException("Invalid order direction '{$direction}'");
                }

                $orderParts[] = SqlHelper::quoteColumn($column, $driver) . ' ' . $upper;
            }

            $sql .= ' ORDER BY ' . implode(', ', $orderParts);
        }

        $sql .= $this->buildLimitOffset($limit, $offset, $driver);

        $rows = $this->connection->query($sql, $params)->rows();
        $entities = [];

        foreach ($rows as $row) {
            $entities[] = $this->hydrateEntity($metadata, $row);
        }

        return $entities;
    }

    /**
     * @param array<string, mixed> $criteria
     * @param array<string, string>|null $orderBy
     */
    public function findOneBy(string $class, array $criteria, ?array $orderBy = null): ?object
    {
        $result = $this->findBy($class, $criteria, $orderBy, 1, null);

        return $result[0] ?? null;
    }

    public function getReference(string $class, mixed $id): object
    {
        $metadata = $this->getClassMetadata($class);
        $values = $this->normalizeIdentifier($metadata, $id);

        $existing = $this->unitOfWork->findByIdentity($metadata, $values);

        if ($existing !== null) {
            return $existing;
        }

        $proxyId = count($metadata->idProperties) === 1
            ? $values[$metadata->idProperties[0]]
            : $values;

        try {
            /** @var class-string $proxyClass */
            $proxyClass = ProxyGenerator::getProxyClass($metadata->className, $metadata->idProperties);
        } catch (ProxyException) {
            $loaded = $this->find($metadata->className, $proxyId);

            if ($loaded === null) {
                throw new EntityNotFoundException(
                    "Entity '{$metadata->className}' with identifier " . $this->formatIdentifier($values) . ' was not found',
                );
            }

            return $loaded;
        }

        try {
            $reflection = $this->proxyReflections[$proxyClass] ??= new ReflectionClass($proxyClass);
            $proxy = $reflection->newInstanceWithoutConstructor();
        } catch (Throwable $error) {
            throw new ProxyException("Failed to instantiate proxy for '{$metadata->className}': {$error->getMessage()}", 0, $error);
        }

        $setManager = [$proxy, 'renesansProxySetManager'];
        if (!is_callable($setManager)) {
            throw new ProxyException("Generated proxy for '{$metadata->className}' is invalid");
        }
        $setManager($this, $proxyId);
        $this->unitOfWork->registerProxy($proxy, $metadata, $values);

        return $proxy;
    }

    public function initializeProxy(object $proxy): void
    {
        $metadata = $this->getClassMetadata($this->getEntityClass($proxy));
        $proxyId = method_exists($proxy, 'renesansProxyGetId') ? $proxy->renesansProxyGetId() : null;
        $values = $this->normalizeIdentifier($metadata, $proxyId);
        $identityKey = $this->buildIdentityKey($metadata, $values);
        $row = $this->fetchRowByIdentifier($metadata, $values);

        if ($row === null) {
            throw new EntityNotFoundException(
                sprintf("Entity '%s' was not found", $metadata->className),
            );
        }

        $this->hydrateInto($proxy, $metadata, $row);
        $snapshot = $this->buildSnapshot($metadata, $proxy);
        $this->unitOfWork->registerManagedWithIdentity($proxy, $metadata, $snapshot, $identityKey);
        $this->unitOfWork->cancelScheduledChanges($proxy);
        $this->events->dispatch(EventManager::POST_LOAD, $proxy, $this);
    }

    public function persist(object $entity): void
    {
        $this->unitOfWork->persist($entity);
    }

    public function remove(object $entity): void
    {
        $this->unitOfWork->remove($entity);
    }

    public function detach(object $entity): void
    {
        $this->unitOfWork->detach($entity);
    }

    public function refresh(object $entity): void
    {
        $metadata = $this->getClassMetadata($this->getEntityClass($entity));
        $values = $this->getIdentifierValues($metadata, $entity);

        if ($values === [] || in_array(null, $values, true)) {
            throw new OrmException("Cannot refresh '{$metadata->className}' without an identifier");
        }

        $row = $this->fetchRowByIdentifier($metadata, $values);

        if ($row === null) {
            throw new EntityNotFoundException(
                "Entity '{$metadata->className}' with identifier " . $this->formatIdentifier($values) . ' was not found',
            );
        }

        $this->hydrateInto($entity, $metadata, $row);
        $snapshot = $this->buildSnapshot($metadata, $entity);
        $this->unitOfWork->registerManagedWithIdentity(
            $entity,
            $metadata,
            $snapshot,
            $this->buildIdentityKey($metadata, $values),
        );
        $this->unitOfWork->cancelScheduledChanges($entity);
        $this->events->dispatch(EventManager::POST_LOAD, $entity, $this);
    }

    public function contains(object $entity): bool
    {
        return $this->unitOfWork->contains($entity);
    }

    public function clear(): void
    {
        if ($this->events->hasListeners(EventManager::ON_CLEAR)) {
            foreach ($this->unitOfWork->getKnownEntities() as $entity) {
                $this->events->dispatch(EventManager::ON_CLEAR, $entity, $this);
            }
        }

        $this->unitOfWork->clear();
    }

    public function flush(): void
    {
        $uow = $this->unitOfWork;

        foreach ($uow->getKnownEntities() as $entity) {
            $this->events->dispatch(EventManager::PRE_FLUSH, $entity, $this);
        }

        $uow->syncBackReferences();
        $uow->computeChangeSets();

        if (!$uow->hasChanges()) {
            foreach ($uow->getKnownEntities() as $entity) {
                $this->events->dispatch(EventManager::POST_FLUSH, $entity, $this);
            }

            return;
        }

        $commit = function (): void {
            $this->unitOfWork->commit(true);
        };

        if ($this->connection->inTransaction()) {
            $commit();
        } else {
            $this->connection->transaction(static function () use ($commit): void {
                $commit();
            });
        }

        $affected = $uow->getLastAffectedEntities();
        $uow->onCommitSuccess();

        foreach ($affected as $entity) {
            $this->events->dispatch(EventManager::POST_FLUSH, $entity, $this);
        }
    }

    public function getRepository(string $class): EntityRepository
    {
        $normalized = ltrim($class, '\\');
        $key = strtolower($normalized);

        if (!isset($this->repositories[$key])) {
            $metadata = $this->getClassMetadata($normalized);
            $this->repositories[$key] = new EntityRepository($this, $metadata->className);
        }

        return $this->repositories[$key];
    }

    public function transaction(callable $callback): mixed
    {
        return $this->connection->transaction(function () use ($callback): mixed {
            return $callback($this);
        });
    }

    public function wrapInTransaction(callable $callback): mixed
    {
        return $this->transaction($callback);
    }

    /**
     * @return array<string, mixed>
     */
    public function normalizeIdentifier(ClassMetadata $metadata, mixed $id): array
    {
        $idProperties = $metadata->idProperties;
        $count = count($idProperties);
        $values = [];

        if ($count === 1) {
            $property = $idProperties[0];

            if (is_array($id)) {
                if (array_key_exists($property, $id)) {
                    $raw = $id[$property];
                } elseif (count($id) === 1) {
                    $raw = reset($id);
                } else {
                    throw new OrmException("Invalid identifier for entity '{$metadata->className}'");
                }
            } else {
                $raw = $id;
            }

            $propertyMetadata = $metadata->properties[$property];
            $values[$property] = TypeConverter::hydrateValue($raw, $propertyMetadata->type);

            return $values;
        }

        if (!is_array($id)) {
            throw new OrmException("Composite identifier for entity '{$metadata->className}' must be an array");
        }

        $allNamed = true;

        foreach ($idProperties as $property) {
            if (!array_key_exists($property, $id)) {
                $allNamed = false;
                break;
            }
        }

        $list = array_values($id);

        if (!$allNamed && count($list) !== $count) {
            throw new OrmException("Invalid composite identifier for entity '{$metadata->className}'");
        }

        foreach ($idProperties as $index => $property) {
            $raw = $allNamed ? $id[$property] : $list[$index];
            $values[$property] = TypeConverter::hydrateValue($raw, $metadata->properties[$property]->type);
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function buildIdentityKey(ClassMetadata $metadata, array $values): string
    {
        $parts = [];

        foreach ($metadata->idProperties as $property) {
            $value = $values[$property] ?? null;
            $normalized = TypeConverter::toDatabase($value, $metadata->properties[$property]->type);
            $parts[] = $normalized === null ? '' : (string) $normalized;
        }

        return $metadata->className . '#' . implode("\x1f", $parts);
    }

    /**
     * @return array<string, mixed>
     */
    public function getIdentifierValues(ClassMetadata $metadata, object $entity): array
    {
        $values = [];

        if (ProxyHelper::isProxy($entity)) {
            $proxyId = ProxyHelper::proxyId($entity);
            $count = count($metadata->idProperties);

            if ($count === 1) {
                $property = $metadata->idProperties[0];

                if (is_array($proxyId)) {
                    $raw = array_key_exists($property, $proxyId) ? $proxyId[$property] : reset($proxyId);
                } else {
                    $raw = $proxyId;
                }

                $values[$property] = $raw === null ? null : TypeConverter::hydrateValue($raw, $metadata->properties[$property]->type);

                return $values;
            }

            if (is_array($proxyId)) {
                foreach ($metadata->idProperties as $index => $property) {
                    $raw = array_key_exists($property, $proxyId) ? $proxyId[$property] : ($proxyId[$index] ?? null);
                    $values[$property] = $raw === null ? null : TypeConverter::hydrateValue($raw, $metadata->properties[$property]->type);
                }

                return $values;
            }
        }

        foreach ($metadata->idProperties as $property) {
            $values[$property] = ReflectionHelper::read($entity, $property);
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function hydrateEntity(ClassMetadata $metadata, array $row, ?string $identityKey = null): object
    {
        $identifierValues = $this->rowIdentifierValues($metadata, $row);
        $hasIdentifier = $identifierValues !== [] && !in_array(null, $identifierValues, true);

        if ($hasIdentifier) {
            $identityKey ??= $this->buildIdentityKey($metadata, $identifierValues);
            $existing = $this->unitOfWork->findByIdentityKey($identityKey);

            if ($existing !== null) {
                return $existing;
            }
        } else {
            $identityKey = null;
        }

        $entity = ReflectionHelper::instantiate($metadata->className);
        $snapshot = [];

        foreach ($metadata->properties as $property) {
            $column = $property->columnName;

            if (!array_key_exists($column, $row)) {
                $snapshot[$property->propertyName] = null;
                continue;
            }

            $raw = $row[$column];
            $value = TypeConverter::hydrateValue($raw, $property->type);
            ReflectionHelper::write($entity, $property->propertyName, $value);
            $snapshot[$property->propertyName] = $raw === null ? null : TypeConverter::toDatabase($value, $property->type);
        }

        $snapshot = $this->appendAssociationSnapshots($metadata, $row, $snapshot);
        $this->unitOfWork->registerManagedWithIdentity($entity, $metadata, $snapshot, $identityKey);
        $this->hydrateAssociations($entity, $metadata, $row);
        $this->events->dispatch(EventManager::POST_LOAD, $entity, $this);

        return $entity;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function buildSnapshotFromRow(ClassMetadata $metadata, array $row): array
    {
        $snapshot = [];

        foreach ($metadata->properties as $property) {
            $raw = $row[$property->columnName] ?? null;

            if ($raw === null) {
                $snapshot[$property->propertyName] = null;
                continue;
            }

            $hydrated = TypeConverter::hydrateValue($raw, $property->type);
            $snapshot[$property->propertyName] = TypeConverter::toDatabase($hydrated, $property->type);
        }

        return $this->appendAssociationSnapshots($metadata, $row, $snapshot);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function appendAssociationSnapshots(ClassMetadata $metadata, array $row, array $snapshot): array
    {
        foreach ($metadata->associations as $association) {
            if ($association->columnName === null) {
                continue;
            }

            $raw = $row[$association->columnName] ?? null;

            if ($raw === null) {
                $snapshot[$association->propertyName] = null;
                continue;
            }

            $targetIdType = $this->targetIdentifierType($association);
            $hydrated = TypeConverter::hydrateValue($raw, $targetIdType);
            $param = TypeConverter::toDatabase($hydrated, $targetIdType);
            $snapshot[$association->propertyName] = $param === null ? null : (string) $param;
        }

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    public function buildSnapshot(ClassMetadata $metadata, object $entity): array
    {
        $snapshot = [];

        foreach ($metadata->properties as $property) {
            $value = ReflectionHelper::read($entity, $property->propertyName);
            $snapshot[$property->propertyName] = TypeConverter::toDatabase($value, $property->type);
        }

        foreach ($metadata->associations as $association) {
            if ($association->columnName === null) {
                continue;
            }

            $target = ReflectionHelper::read($entity, $association->propertyName);
            $identifier = $this->associationIdentifier($association, is_object($target) ? $target : null);
            $snapshot[$association->propertyName] = $identifier['normalized'];
        }

        return $snapshot;
    }

    /**
     * @return array{value: mixed, normalized: ?string}
     */
    public function associationIdentifier(AssociationMetadata $association, ?object $target): array
    {
        if ($target === null) {
            return ['value' => null, 'normalized' => null];
        }

        $targetMetadata = $this->getClassMetadata($association->targetEntity);

        if (count($targetMetadata->idProperties) !== 1) {
            throw new OrmException(
                "Association '{$association->propertyName}' with composite target identifier is not supported",
            );
        }

        $idProperty = $targetMetadata->idProperties[0];
        $idMetadata = $targetMetadata->properties[$idProperty];

        if (ProxyHelper::isProxy($target)) {
            $raw = ProxyHelper::proxyId($target);

            if (is_array($raw)) {
                $raw = array_key_exists($idProperty, $raw) ? $raw[$idProperty] : reset($raw);
            }
        } else {
            $raw = ReflectionHelper::read($target, $idProperty);
        }

        if ($raw === null) {
            return ['value' => null, 'normalized' => null];
        }

        $parameter = TypeConverter::toDatabase($raw, $idMetadata->type);

        return [
            'value' => $parameter,
            'normalized' => $parameter === null ? null : (string) $parameter,
        ];
    }

    public function targetIdentifierType(AssociationMetadata $association): string
    {
        $targetMetadata = $this->getClassMetadata($association->targetEntity);

        if (count($targetMetadata->idProperties) !== 1) {
            throw new OrmException(
                "Association '{$association->propertyName}' with composite target identifier is not supported",
            );
        }

        return $targetMetadata->properties[$targetMetadata->idProperties[0]]->type;
    }

    /**
     * @return list<object>
     */
    private function loadOneToMany(ClassMetadata $metadata, object $entity, AssociationMetadata $association): array
    {
        $targetMetadata = $this->getClassMetadata($association->targetEntity);
        $owningAssociation = $association->mappedBy !== null
            ? $targetMetadata->getAssociation($association->mappedBy)
            : null;

        if ($owningAssociation === null || $owningAssociation->columnName === null) {
            throw new OrmException(
                "OneToMany '{$metadata->className}::{$association->propertyName}' has invalid mappedBy",
            );
        }

        $ownerId = $this->singleIdentifierParameter($metadata, $entity);

        if ($ownerId === null) {
            return [];
        }

        $driver = $this->driverName();
        $sql = 'SELECT * FROM ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver)
            . ' WHERE ' . SqlHelper::quoteColumn($owningAssociation->columnName, $driver) . ' = ?';

        if ($association->orderBy !== []) {
            $orderParts = [];

            foreach ($association->orderBy as $field => $direction) {
                $column = $targetMetadata->getColumnName($field);

                if ($column === null) {
                    throw new OrmException(
                        "Unknown orderBy field '{$field}' on association '{$metadata->className}::{$association->propertyName}'",
                    );
                }

                $orderParts[] = SqlHelper::quoteColumn($column, $driver) . ' ' . $direction;
            }

            $sql .= ' ORDER BY ' . implode(', ', $orderParts);
        }

        $rows = $this->connection->query($sql, [$ownerId])->rows();
        $items = [];

        foreach ($rows as $row) {
            $item = $this->hydrateEntity($targetMetadata, $row);

            if (ReflectionHelper::getProperty($item::class, $owningAssociation->propertyName) !== null) {
                ReflectionHelper::write($item, $owningAssociation->propertyName, $entity);
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * @return list<object>
     */
    private function loadManyToMany(ClassMetadata $metadata, object $entity, AssociationMetadata $association): array
    {
        if ($association->joinTable === null || $association->joinColumns === [] || $association->inverseJoinColumns === []) {
            throw new OrmException(
                "ManyToMany '{$metadata->className}::{$association->propertyName}' is missing join table configuration",
            );
        }

        $targetMetadata = $this->getClassMetadata($association->targetEntity);

        if (count($targetMetadata->idProperties) !== 1) {
            throw new OrmException(
                "ManyToMany '{$metadata->className}::{$association->propertyName}' requires a single target identifier",
            );
        }

        $targetIdColumn = $targetMetadata->properties[$targetMetadata->idProperties[0]]->columnName;
        $ownerId = $this->singleIdentifierParameter($metadata, $entity);

        if ($ownerId === null) {
            return [];
        }

        if ($association->owning) {
            $ownerJoinColumn = $association->joinColumns[0];
            $targetJoinColumn = $association->inverseJoinColumns[0];
        } else {
            $ownerJoinColumn = $association->inverseJoinColumns[0];
            $targetJoinColumn = $association->joinColumns[0];
        }

        $driver = $this->driverName();
        $sql = 'SELECT t.* FROM ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver) . ' t'
            . ' INNER JOIN ' . SqlHelper::quoteTable($association->joinTable, $driver) . ' jt'
            . ' ON jt.' . SqlHelper::quoteColumn($targetJoinColumn, $driver) . ' = t.' . SqlHelper::quoteColumn($targetIdColumn, $driver)
            . ' WHERE jt.' . SqlHelper::quoteColumn($ownerJoinColumn, $driver) . ' = ?';

        $rows = $this->connection->query($sql, [$ownerId])->rows();
        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->hydrateEntity($targetMetadata, $row);
        }

        return $items;
    }

    private function singleIdentifierParameter(ClassMetadata $metadata, object $entity): mixed
    {
        $values = $this->getIdentifierValues($metadata, $entity);

        if (count($metadata->idProperties) === 1) {
            $property = $metadata->idProperties[0];
            $value = $values[$property] ?? null;

            if ($value === null) {
                return null;
            }

            return TypeConverter::toDatabase($value, $metadata->properties[$property]->type);
        }

        foreach ($values as $value) {
            if ($value === null) {
                return null;
            }
        }

        return array_values($values);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateAssociations(object $entity, ClassMetadata $metadata, array $row): void
    {
        if ($metadata->associations === []) {
            return;
        }

        foreach ($metadata->associations as $association) {
            $propertyExists = ReflectionHelper::getProperty($entity::class, $association->propertyName) !== null;

            if ($association->columnName !== null) {
                $raw = $row[$association->columnName] ?? null;

                if ($raw === null) {
                    if ($propertyExists) {
                        ReflectionHelper::write($entity, $association->propertyName, null);
                    }

                    continue;
                }

                $targetMetadata = $this->getClassMetadata($association->targetEntity);
                $count = count($targetMetadata->idProperties);

                if ($count !== 1) {
                    throw new OrmException(
                        "Association '{$association->propertyName}' with composite target identifier is not supported",
                    );
                }

                $idProperty = $targetMetadata->idProperties[0];
                $idValue = TypeConverter::hydrateValue($raw, $targetMetadata->properties[$idProperty]->type);
                $target = null;

                if ($association->targetEntity === $metadata->className && $idValue == ($this->getIdentifierValues($metadata, $entity)[$metadata->idProperties[0]] ?? null)) {
                    $target = $entity;
                } elseif ($association->isEager() || $this->isFinalEntity($targetMetadata->className)) {
                    $target = $this->find($targetMetadata->className, $idValue);
                } else {
                    $target = $this->getReference($targetMetadata->className, $idValue);
                }

                if ($propertyExists) {
                    ReflectionHelper::write($entity, $association->propertyName, $target);
                }

                continue;
            }

            if ($association->type === AssociationMetadata::ONE_TO_ONE && !$association->owning) {
                $this->hydrateInverseOneToOne($entity, $metadata, $association, $row);

                continue;
            }

            if ($association->type === AssociationMetadata::ONE_TO_MANY) {
                $collection = new PersistentCollection(
                    $this,
                    $entity,
                    $association,
                    fn(): array => $this->loadOneToMany($metadata, $entity, $association),
                );

                if ($association->isEager()) {
                    $collection->initialize();
                }

                if ($propertyExists) {
                    ReflectionHelper::write($entity, $association->propertyName, $collection);
                }

                continue;
            }

            if ($association->type === AssociationMetadata::MANY_TO_MANY) {
                $collection = new PersistentCollection(
                    $this,
                    $entity,
                    $association,
                    fn(): array => $this->loadManyToMany($metadata, $entity, $association),
                );

                if ($association->isEager()) {
                    $collection->initialize();
                }

                if ($propertyExists) {
                    ReflectionHelper::write($entity, $association->propertyName, $collection);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateInverseOneToOne(object $entity, ClassMetadata $metadata, AssociationMetadata $association, array $row): void
    {
        if ($association->mappedBy === null) {
            return;
        }

        $targetMetadata = $this->getClassMetadata($association->targetEntity);
        $owningAssociation = $targetMetadata->getAssociation($association->mappedBy);

        if ($owningAssociation === null || $owningAssociation->columnName === null) {
            throw new OrmException(
                "OneToOne '{$metadata->className}::{$association->propertyName}' has invalid mappedBy",
            );
        }

        if (count($targetMetadata->idProperties) !== 1) {
            $this->hydrateInverseOneToOneByQuery($entity, $metadata, $association, $targetMetadata, $owningAssociation);

            return;
        }

        $targetIdColumn = $targetMetadata->properties[$targetMetadata->idProperties[0]]->columnName;
        $prefix = self::inverseJoinPrefix($association->propertyName);

        if (array_key_exists($prefix . $targetIdColumn, $row)) {
            $targetRow = [];

            foreach ($targetMetadata->properties as $property) {
                $key = $prefix . $property->columnName;

                if (array_key_exists($key, $row)) {
                    $targetRow[$property->columnName] = $row[$key];
                }
            }

            foreach ($targetMetadata->associations as $targetAssociation) {
                if ($targetAssociation->columnName === null) {
                    continue;
                }

                $key = $prefix . $targetAssociation->columnName;

                if (array_key_exists($key, $row)) {
                    $targetRow[$targetAssociation->columnName] = $row[$key];
                }
            }

            if (($targetRow[$targetIdColumn] ?? null) === null) {
                if (ReflectionHelper::getProperty($entity::class, $association->propertyName) !== null) {
                    ReflectionHelper::write($entity, $association->propertyName, null);
                }

                return;
            }

            $target = $this->hydrateEntity($targetMetadata, $targetRow);
        } else {
            $target = $this->loadInverseOneToOne($entity, $metadata, $association, $targetMetadata, $owningAssociation);

            if ($target === null) {
                if (ReflectionHelper::getProperty($entity::class, $association->propertyName) !== null) {
                    ReflectionHelper::write($entity, $association->propertyName, null);
                }

                return;
            }
        }

        if (ReflectionHelper::getProperty($target::class, $owningAssociation->propertyName) !== null) {
            ReflectionHelper::write($target, $owningAssociation->propertyName, $entity);
        }

        if (ReflectionHelper::getProperty($entity::class, $association->propertyName) !== null) {
            ReflectionHelper::write($entity, $association->propertyName, $target);
        }
    }

    private function hydrateInverseOneToOneByQuery(
        object $entity,
        ClassMetadata $metadata,
        AssociationMetadata $association,
        ClassMetadata $targetMetadata,
        AssociationMetadata $owningAssociation,
    ): void {
        $target = $this->loadInverseOneToOne($entity, $metadata, $association, $targetMetadata, $owningAssociation);

        if ($target === null) {
            if (ReflectionHelper::getProperty($entity::class, $association->propertyName) !== null) {
                ReflectionHelper::write($entity, $association->propertyName, null);
            }

            return;
        }

        if (ReflectionHelper::getProperty($target::class, $owningAssociation->propertyName) !== null) {
            ReflectionHelper::write($target, $owningAssociation->propertyName, $entity);
        }

        if (ReflectionHelper::getProperty($entity::class, $association->propertyName) !== null) {
            ReflectionHelper::write($entity, $association->propertyName, $target);
        }
    }

    private function loadInverseOneToOne(
        object $entity,
        ClassMetadata $metadata,
        AssociationMetadata $association,
        ClassMetadata $targetMetadata,
        AssociationMetadata $owningAssociation,
    ): ?object {
        $ownerId = $this->singleIdentifierParameter($metadata, $entity);

        if ($ownerId === null) {
            return null;
        }

        $driver = $this->driverName();
        $ownerColumn = $owningAssociation->columnName;
        if ($ownerColumn === null) {
            return null;
        }
        $sql = 'SELECT * FROM ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver)
            . ' WHERE ' . SqlHelper::quoteColumn($ownerColumn, $driver) . ' = ? LIMIT 1';

        $row = $this->connection->query($sql, [$ownerId])->first();

        if ($row === null) {
            return null;
        }

        return $this->hydrateEntity($targetMetadata, $row);
    }

    private static function inverseJoinPrefix(string $propertyName): string
    {
        return '__renesans_join_' . (preg_replace('/[^A-Za-z0-9_]/', '_', $propertyName) ?? $propertyName) . '__';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateInto(object $entity, ClassMetadata $metadata, array $row): void
    {
        foreach ($metadata->properties as $property) {
            if (!array_key_exists($property->columnName, $row)) {
                continue;
            }

            $value = TypeConverter::hydrateValue($row[$property->columnName], $property->type);
            ReflectionHelper::write($entity, $property->propertyName, $value);
        }

        $this->hydrateAssociations($entity, $metadata, $row);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>|null
     */
    private function fetchRowByIdentifier(ClassMetadata $metadata, array $values): ?array
    {
        $sql = $this->findSqlCache[$metadata] ?? null;

        if ($sql === null) {
            $driver = $this->driverName();
            $select = 'SELECT r.*';
            $joins = '';
            $joinIndex = 0;

            if (count($metadata->idProperties) === 1) {
                $rootIdColumn = $metadata->properties[$metadata->idProperties[0]]->columnName;

                foreach ($metadata->associations as $association) {
                    if ($association->type !== AssociationMetadata::ONE_TO_ONE || $association->owning || $association->mappedBy === null) {
                        continue;
                    }

                    $targetMetadata = $this->getClassMetadata($association->targetEntity);

                    if (count($targetMetadata->idProperties) !== 1) {
                        continue;
                    }

                    $owningAssociation = $targetMetadata->getAssociation($association->mappedBy);

                    if ($owningAssociation === null || $owningAssociation->columnName === null) {
                        continue;
                    }

                    $alias = 'j' . $joinIndex++;
                    $prefix = self::inverseJoinPrefix($association->propertyName);

                    foreach ($targetMetadata->properties as $property) {
                        $select .= ', ' . $alias . '.' . SqlHelper::quoteColumn($property->columnName, $driver)
                            . ' AS ' . SqlHelper::quoteColumn($prefix . $property->columnName, $driver);
                    }

                    foreach ($targetMetadata->associations as $targetAssociation) {
                        if ($targetAssociation->columnName === null) {
                            continue;
                        }

                        $select .= ', ' . $alias . '.' . SqlHelper::quoteColumn($targetAssociation->columnName, $driver)
                            . ' AS ' . SqlHelper::quoteColumn($prefix . $targetAssociation->columnName, $driver);
                    }

                    $joins .= ' LEFT JOIN ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver) . ' ' . $alias
                        . ' ON ' . $alias . '.' . SqlHelper::quoteColumn($owningAssociation->columnName, $driver)
                        . ' = r.' . SqlHelper::quoteColumn($rootIdColumn, $driver);
                }
            }

            $where = [];

            foreach ($metadata->idProperties as $property) {
                $propertyMetadata = $metadata->properties[$property];
                $where[] = 'r.' . SqlHelper::quoteColumn($propertyMetadata->columnName, $driver) . ' = ?';
            }

            $sql = $select . ' FROM ' . SqlHelper::quoteTable($metadata->tableName, $driver) . ' r' . $joins
                . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1';
            $this->findSqlCache[$metadata] = $sql;
        }

        $params = [];

        foreach ($metadata->idProperties as $property) {
            $propertyMetadata = $metadata->properties[$property];
            $params[] = TypeConverter::toDatabase($values[$property] ?? null, $propertyMetadata->type);
        }

        return $this->connection->query($sql, $params)->first();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function rowIdentifierValues(ClassMetadata $metadata, array $row): array
    {
        $values = [];

        foreach ($metadata->idProperties as $property) {
            $column = $metadata->properties[$property]->columnName;

            if (!array_key_exists($column, $row)) {
                return [];
            }

            $values[$property] = TypeConverter::hydrateValue($row[$column], $metadata->properties[$property]->type);
        }

        return $values;
    }

    private function driverName(): string
    {
        return $this->normalizedDriver ??= SqlHelper::normalizeDriver($this->connection->getDriverName());
    }

    private function isFinalEntity(string $class): bool
    {
        return ReflectionHelper::isFinal($class);
    }

    private function buildLimitOffset(?int $limit, ?int $offset, string $driver): string
    {
        $sql = '';

        if ($limit !== null) {
            if ($limit < 0) {
                throw new OrmException('Limit must not be negative');
            }

            $sql .= ' LIMIT ' . $limit;
        }

        if ($offset !== null) {
            if ($offset < 0) {
                throw new OrmException('Offset must not be negative');
            }

            if ($offset > 0) {
                if ($limit === null) {
                    if ($driver === 'mysql') {
                        $sql .= ' LIMIT 18446744073709551615 OFFSET ' . $offset;
                    } elseif ($driver === 'sqlite') {
                        $sql .= ' LIMIT -1 OFFSET ' . $offset;
                    } else {
                        $sql .= ' OFFSET ' . $offset;
                    }
                } else {
                    $sql .= ' OFFSET ' . $offset;
                }
            }
        }

        return $sql;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function formatIdentifier(array $values): string
    {
        $parts = [];

        foreach ($values as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $value = $value->format('c');
            }

            $parts[] = $key . '=' . (is_scalar($value) || $value === null ? var_export($value, true) : get_debug_type($value));
        }

        return '{' . implode(', ', $parts) . '}';
    }
}
