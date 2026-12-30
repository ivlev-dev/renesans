<?php

declare(strict_types=1);

namespace Renesans\Orm;

use DateTimeInterface;
use ReflectionClass;
use ReflectionNamedType;
use Renesans\Database\ConnectionInterface;
use Renesans\Orm\Collection\Collection;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\Exception\EntityNotFoundException;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Exception\ProxyException;
use Renesans\Orm\Internal\AssociationKey;
use Renesans\Orm\Internal\CollectionLoader;
use Renesans\Orm\Internal\CriteriaCompiler;
use Renesans\Orm\Internal\EagerToOneLoader;
use Renesans\Orm\Internal\Hydrator;
use Renesans\Orm\Internal\InverseOneToOneLoader;
use Renesans\Orm\Internal\NamingStrategy;
use Renesans\Orm\Internal\ProxyGenerator;
use Renesans\Orm\Internal\ProxyLoader;
use Renesans\Orm\Internal\ProxyHelper;
use Renesans\Orm\Internal\ReflectionHelper;
use Renesans\Orm\Internal\SqlHelper;
use Renesans\Orm\Internal\TypeConverter;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use Renesans\Orm\Metadata\MetadataFactory;
use Throwable;
use WeakMap;
use WeakReference;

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

    /** @var array<string, EntityRepositoryInterface> */
    private array $repositories = [];

    /** @var WeakMap<ClassMetadata, string> */
    private WeakMap $findBaseSqlCache;

    private readonly Hydrator $hydrator;

    private readonly CollectionLoader $collectionLoader;

    private readonly EagerToOneLoader $eagerToOneLoader;

    private readonly InverseOneToOneLoader $inverseOneToOneLoader;

    private readonly ProxyLoader $proxyLoader;

    /** @var array<string, ReflectionClass<object>> */
    private array $proxyReflections = [];

    private bool $flushingDeferredEager = false;

    private ?string $normalizedDriver = null;

    public function __construct(
        private readonly ConnectionInterface $connection,
        ?MetadataFactory $metadataFactory = null,
        ?EventManager $events = null,
    ) {
        $this->metadataFactory = $metadataFactory ?? new MetadataFactory();
        $this->events = $events ?? new EventManager();
        $this->unitOfWork = new UnitOfWork($this);
        $this->findBaseSqlCache = new WeakMap();
        $this->hydrator = new Hydrator($this);
        $this->inverseOneToOneLoader = new InverseOneToOneLoader($this, $this->hydrator);
        $this->collectionLoader = new CollectionLoader($this, $this->hydrator);
        $this->eagerToOneLoader = new EagerToOneLoader($this, $this->hydrator);
        $this->proxyLoader = new ProxyLoader($this, $this->hydrator);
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

    /**
     * @param array<string, mixed> $options withDeleted, onlyDeleted
     */
    public function find(string $class, mixed $id, array $options = []): ?object
    {
        $metadata = $this->getClassMetadata($class);
        $values = $this->normalizeIdentifier($metadata, $id);
        $identityKey = $this->buildIdentityKey($metadata, $values);
        $softMode = $this->softDeleteMode($metadata, $options);

        $existing = $this->unitOfWork->findByIdentityKey($identityKey);

        if ($existing !== null) {
            if (ProxyHelper::isProxy($existing) && !ProxyHelper::isInitialized($existing)) {
                $row = $this->fetchRowByIdentifier($metadata, $values, 'include');

                if ($row === null) {
                    $this->unitOfWork->forgetProxy($existing, $identityKey);

                    return null;
                }

                if ($metadata->softDeleteProperty === null || $softMode === 'include') {
                    return $existing;
                }

                $softColumn = $metadata->getSoftDeleteColumnName();
                $deleted = $softColumn !== null && $row[$softColumn] !== null;

                return (($softMode === 'exclude' && !$deleted) || ($softMode === 'only' && $deleted))
                    ? $existing
                    : null;
            }

            if ($metadata->softDeleteProperty === null || $softMode === 'include') {
                return $existing;
            }

            $deleted = $this->isEntitySoftDeleted($metadata, $existing);

            if (($softMode === 'exclude' && !$deleted) || ($softMode === 'only' && $deleted)) {
                return $existing;
            }

            return null;
        }

        $row = $this->fetchRowByIdentifier($metadata, $values, $softMode);

        if ($row === null) {
            return null;
        }

        return $this->hydrateEntity($metadata, $row, $identityKey);
    }

    /**
     * @param array<string, mixed> $options withDeleted, onlyDeleted
     * @return list<object>
     */
    public function findAll(string $class, array $options = []): array
    {
        return $this->findBy($class, [], null, null, null, $options);
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<array-key, string>|null $orderBy
     * @param array<string, mixed> $options withDeleted, onlyDeleted
     * @return list<object>
     */
    public function findBy(
        string $class,
        array $criteria,
        ?array $orderBy = null,
        ?int $limit = null,
        ?int $offset = null,
        array $options = [],
    ): array {
        $metadata = $this->getClassMetadata($class);
        $driver = $this->driverName();
        $softMode = $this->softDeleteMode($metadata, $options);

        $sql = 'SELECT * FROM ' . SqlHelper::quoteTable($metadata->tableName, $driver);
        $where = [];
        $params = [];
        $compiled = (new CriteriaCompiler($this, $metadata))->compile($criteria);

        if ($compiled['sql'] !== '') {
            $where[] = $compiled['sql'];

            foreach ($compiled['params'] as $param) {
                $params[] = $param;
            }
        }

        $softCondition = $this->buildSoftDeleteCondition($metadata, $softMode);

        if ($softCondition !== null) {
            $where[] = $softCondition;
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

        return $this->hydrateEntities($metadata, $rows);
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<array-key, string>|null $orderBy
     * @param array<string, mixed> $options withDeleted, onlyDeleted
     */
    public function findOneBy(string $class, array $criteria, ?array $orderBy = null, array $options = []): ?object
    {
        $result = $this->findBy($class, $criteria, $orderBy, 1, null, $options);

        return $result[0] ?? null;
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<string, mixed> $options withDeleted, onlyDeleted
     */
    public function count(string $class, array $criteria = [], array $options = []): int
    {
        $metadata = $this->getClassMetadata($class);
        $driver = $this->driverName();
        $softMode = $this->softDeleteMode($metadata, $options);
        $where = [];
        $params = [];
        $compiled = (new CriteriaCompiler($this, $metadata))->compile($criteria);

        if ($compiled['sql'] !== '') {
            $where[] = $compiled['sql'];

            foreach ($compiled['params'] as $param) {
                $params[] = $param;
            }
        }

        $softCondition = $this->buildSoftDeleteCondition($metadata, $softMode);

        if ($softCondition !== null) {
            $where[] = $softCondition;
        }

        $sql = 'SELECT COUNT(*) FROM ' . SqlHelper::quoteTable($metadata->tableName, $driver);

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        return (int) $this->connection->query($sql, $params)->scalar();
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<array-key, string>|null $orderBy
     * @param array<string, mixed> $options withDeleted, onlyDeleted, maxPerPage, path, query, pageParameter
     */
    public function paginate(
        string $class,
        array $criteria = [],
        int $page = 1,
        int $perPage = Paginator::DEFAULT_PER_PAGE,
        ?array $orderBy = null,
        array $options = [],
    ): Paginator {
        Paginator::validatePagination($page, $perPage, $options);
        $total = $this->count($class, $criteria, $options);
        $items = $total === 0
            ? []
            : $this->findBy($class, $criteria, $orderBy, $perPage, ($page - 1) * $perPage, $options);

        return Paginator::fromOptions($items, $total, $page, $perPage, $options);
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
        $this->proxyLoader->registerPendingProxy($metadata, $proxy, $values);

        return $proxy;
    }

    public function initializeProxy(object $proxy): void
    {
        $metadata = $this->getClassMetadata($this->getEntityClass($proxy));
        $proxyId = method_exists($proxy, 'renesansProxyGetId') ? $proxy->renesansProxyGetId() : null;
        $values = $this->normalizeIdentifier($metadata, $proxyId);
        $identityKey = $this->buildIdentityKey($metadata, $values);
        $this->proxyLoader->registerPendingProxy($metadata, $proxy, $values, $identityKey);
        $this->proxyLoader->flushForMetadata($metadata);

        if (!$this->unitOfWork->contains($proxy)) {
            throw new EntityNotFoundException(
                sprintf("Entity '%s' was not found", $metadata->className),
            );
        }
    }

    public function persist(object $entity): void
    {
        $this->unitOfWork->persist($entity);
    }

    public function remove(object $entity): void
    {
        $this->unitOfWork->remove($entity);
    }

    public function restore(object $entity): void
    {
        $metadata = $this->getClassMetadata($this->getEntityClass($entity));

        if ($metadata->softDeleteProperty === null) {
            throw new OrmException("Entity '{$metadata->className}' is not soft-deletable");
        }

        if (!$this->contains($entity)) {
            $values = $this->getIdentifierValues($metadata, $entity);

            if ($values === [] || in_array(null, $values, true)) {
                throw new OrmException("Cannot restore '{$metadata->className}' without an identifier");
            }

            $row = $this->fetchRowByIdentifier($metadata, $values);

            if ($row === null) {
                throw new EntityNotFoundException(
                    "Entity '{$metadata->className}' with identifier " . $this->formatIdentifier($values) . ' was not found',
                );
            }

            $this->refresh($entity);
        }

        $this->unitOfWork->restore($entity);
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

        $this->hydrator->hydrateInto($entity, $metadata, $row);
        $snapshot = $this->buildSnapshot($metadata, $entity);
        $this->unitOfWork->registerManagedWithIdentity(
            $entity,
            $metadata,
            $snapshot,
            $this->buildIdentityKey($metadata, $values),
        );
        $this->unitOfWork->cancelScheduledChanges($entity);
        $this->hydrator->queuePostLoad($entity);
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
        $this->collectionLoader->clear();
        $this->eagerToOneLoader->clear();
        $this->inverseOneToOneLoader->clear();
        $this->proxyLoader->clear();
        $this->flushingDeferredEager = false;
        $this->hydrator->reset();
    }

    public function flush(): void
    {
        $uow = $this->unitOfWork;

        foreach ($uow->getKnownEntities() as $entity) {
            $this->events->dispatch(EventManager::PRE_FLUSH, $entity, $this);
        }

        $snapshot = $uow->createStateSnapshot();
        $committed = false;

        try {
            $uow->syncBackReferences();
            $uow->computeChangeSets();

            if (!$uow->hasChanges()) {
                $affected = $uow->getKnownEntities();
            } else {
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
                $committed = true;
            }
        } catch (Throwable $error) {
            $uow->restoreStateSnapshot($snapshot);

            throw $error;
        }

        if ($committed) {
            $uow->onCommitSuccess();
        }

        foreach ($affected as $entity) {
            $this->events->dispatch(EventManager::POST_FLUSH, $entity, $this);
        }
    }

    public function getRepository(string $class): EntityRepositoryInterface
    {
        $normalized = ltrim($class, '\\');
        $key = strtolower($normalized);

        if (!isset($this->repositories[$key])) {
            $metadata = $this->getClassMetadata($normalized);
            $repositoryClass = $metadata->repositoryClass ?? EntityRepository::class;
            $this->repositories[$key] = $this->createRepository($repositoryClass, $metadata);
        }

        return $this->repositories[$key];
    }

    private function createRepository(string $repositoryClass, ClassMetadata $metadata): EntityRepositoryInterface
    {
        if (!class_exists($repositoryClass)) {
            throw new OrmException("Repository class '{$repositoryClass}' does not exist");
        }

        if (!is_subclass_of($repositoryClass, EntityRepositoryInterface::class)) {
            throw new OrmException(
                "Repository class '{$repositoryClass}' must implement " . EntityRepositoryInterface::class,
            );
        }

        try {
            $reflection = new ReflectionClass($repositoryClass);

            if (!$reflection->isInstantiable()) {
                throw new OrmException("Repository class '{$repositoryClass}' is not instantiable");
            }

            $constructor = $reflection->getConstructor();

            if ($constructor === null) {
                $instance = $reflection->newInstance();
            } else {
                $arguments = [];

                foreach ($constructor->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    $typeName = $type instanceof ReflectionNamedType && !$type->isBuiltin()
                        ? ltrim($type->getName(), '\\')
                        : null;

                    if ($typeName !== null && ($typeName === self::class || is_a($this, $typeName))) {
                        $arguments[] = $this;
                        continue;
                    }

                    if ($typeName === ClassMetadata::class) {
                        $arguments[] = $metadata;
                        continue;
                    }

                    if (in_array($parameter->getName(), ['className', 'entityClass', 'class'], true)) {
                        $arguments[] = $metadata->className;
                        continue;
                    }

                    if ($parameter->isDefaultValueAvailable()) {
                        $arguments[] = $parameter->getDefaultValue();
                        continue;
                    }

                    if ($parameter->allowsNull()) {
                        $arguments[] = null;
                        continue;
                    }

                    throw new OrmException(
                        "Cannot resolve constructor parameter \${$parameter->getName()} of repository '{$repositoryClass}'",
                    );
                }

                $instance = $reflection->newInstanceArgs($arguments);
            }
        } catch (OrmException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new OrmException(
                "Failed to instantiate repository '{$repositoryClass}': {$error->getMessage()}",
                0,
                $error,
            );
        }

        return $instance;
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
            $values[$property] = TypeConverter::hydrateValue($raw, $propertyMetadata->type, $propertyMetadata->enumClass);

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
            $propertyMetadata = $metadata->properties[$property];
            $values[$property] = TypeConverter::hydrateValue($raw, $propertyMetadata->type, $propertyMetadata->enumClass);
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

                $propertyMetadata = $metadata->properties[$property];
                $values[$property] = $raw === null
                    ? null
                    : TypeConverter::hydrateValue($raw, $propertyMetadata->type, $propertyMetadata->enumClass);

                return $values;
            }

            if (is_array($proxyId)) {
                foreach ($metadata->idProperties as $index => $property) {
                    $raw = array_key_exists($property, $proxyId) ? $proxyId[$property] : ($proxyId[$index] ?? null);
                    $propertyMetadata = $metadata->properties[$property];
                    $values[$property] = $raw === null
                        ? null
                        : TypeConverter::hydrateValue($raw, $propertyMetadata->type, $propertyMetadata->enumClass);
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
     * @internal
     */
    public function hydrateAssociations(object $entity, ClassMetadata $metadata, array $row): void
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
                $idPropertyMetadata = $targetMetadata->properties[$idProperty];
                $idValue = TypeConverter::hydrateValue(
                    $raw,
                    $idPropertyMetadata->type,
                    $idPropertyMetadata->enumClass,
                );
                $target = null;

                if ($association->targetEntity === $metadata->className && $idValue == ($this->getIdentifierValues($metadata, $entity)[$metadata->idProperties[0]] ?? null)) {
                    $target = $entity;
                } elseif ($association->isEager() || $this->isFinalEntity($targetMetadata->className)) {
                    $this->eagerToOneLoader->defer($targetMetadata, $entity, $association->propertyName, $idValue);

                    continue;
                } else {
                    $target = $this->getReference($targetMetadata->className, $idValue);
                }

                if ($propertyExists) {
                    ReflectionHelper::write($entity, $association->propertyName, $target);
                }

                continue;
            }

            if ($association->type === AssociationMetadata::ONE_TO_ONE && !$association->owning) {
                $this->inverseOneToOneLoader->hydrateInverseOneToOne($entity, $metadata, $association, $row);

                continue;
            }

            if ($association->type === AssociationMetadata::ONE_TO_MANY) {
                $collection = $this->collectionLoader->createCollection($metadata, $entity, $association);

                if ($association->isEager()) {
                    $this->collectionLoader->deferEagerCollection($metadata, $association);
                }

                if ($propertyExists) {
                    ReflectionHelper::write($entity, $association->propertyName, $collection);
                }

                continue;
            }

            if ($association->type === AssociationMetadata::MANY_TO_MANY) {
                $collection = $this->collectionLoader->createCollection($metadata, $entity, $association);

                if ($association->isEager()) {
                    $this->collectionLoader->deferEagerCollection($metadata, $association);
                }

                if ($propertyExists) {
                    ReflectionHelper::write($entity, $association->propertyName, $collection);
                }
            }
        }
    }

    /**
     * @internal
     */
    public function flushDeferredEagerCollections(): void
    {
        if ($this->flushingDeferredEager) {
            return;
        }

        $this->flushingDeferredEager = true;

        try {
            while (
                $this->collectionLoader->hasDeferredEagerGroups()
                || $this->eagerToOneLoader->hasDeferredGroups()
                || $this->inverseOneToOneLoader->hasDeferredGroups()
            ) {
                foreach ($this->eagerToOneLoader->takeDeferredGroupKeys() as $groupKey) {
                    if ($this->eagerToOneLoader->hasPendingGroup($groupKey)) {
                        $this->eagerToOneLoader->flushGroup($groupKey);
                    }
                }

                foreach ($this->collectionLoader->takeDeferredEagerGroupKeys() as $groupKey) {
                    if ($this->collectionLoader->hasPendingGroup($groupKey)) {
                        $this->collectionLoader->flushCollectionGroup($groupKey);
                    }
                }

                foreach ($this->inverseOneToOneLoader->takeDeferredGroupKeys() as $groupKey) {
                    if ($this->inverseOneToOneLoader->hasPendingGroup($groupKey)) {
                        $this->inverseOneToOneLoader->flushInverseOneToOneGroup($groupKey);
                    }
                }
            }
        } finally {
            $this->flushingDeferredEager = false;
        }
    }

    /**
     * @internal
     */
    public function findBaseSql(ClassMetadata $metadata): string
    {
        $sql = $this->findBaseSqlCache[$metadata] ?? null;

        if ($sql !== null) {
            return $sql;
        }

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
                $prefix = AssociationKey::inverseJoinPrefix($association->propertyName);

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

        $sql = $select . ' FROM ' . SqlHelper::quoteTable($metadata->tableName, $driver) . ' r' . $joins;
        $this->findBaseSqlCache[$metadata] = $sql;

        return $sql;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>|null
     * @internal
     */
    public function fetchRowByIdentifier(ClassMetadata $metadata, array $values, string $softMode = 'include'): ?array
    {
        $driver = $this->driverName();
        $where = [];

        foreach ($metadata->idProperties as $property) {
            $propertyMetadata = $metadata->properties[$property];
            $where[] = 'r.' . SqlHelper::quoteColumn($propertyMetadata->columnName, $driver) . ' = ?';
        }

        if ($metadata->softDeleteProperty !== null && $softMode !== 'include') {
            $softColumn = $metadata->getSoftDeleteColumnName();

            if ($softColumn !== null) {
                $where[] = 'r.' . SqlHelper::quoteColumn($softColumn, $driver)
                    . ($softMode === 'only' ? ' IS NOT NULL' : ' IS NULL');
            }
        }

        $sql = $this->findBaseSql($metadata)
            . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1';
        $params = [];

        foreach ($metadata->idProperties as $property) {
            $propertyMetadata = $metadata->properties[$property];
            $params[] = TypeConverter::toDatabase($values[$property] ?? null, $propertyMetadata->type);
        }

        return $this->connection->query($sql, $params)->first();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function softDeleteMode(ClassMetadata $metadata, array $options): string
    {
        $withDeleted = (bool) ($options['withDeleted'] ?? false);
        $onlyDeleted = (bool) ($options['onlyDeleted'] ?? false);

        if ($withDeleted && $onlyDeleted) {
            throw new OrmException('Options withDeleted and onlyDeleted are mutually exclusive');
        }

        if ($metadata->softDeleteProperty === null) {
            return 'include';
        }

        if ($onlyDeleted) {
            return 'only';
        }

        if ($withDeleted) {
            return 'include';
        }

        return 'exclude';
    }

    private function buildSoftDeleteCondition(ClassMetadata $metadata, string $softMode): ?string
    {
        if ($metadata->softDeleteProperty === null || $softMode === 'include') {
            return null;
        }

        $column = $metadata->getSoftDeleteColumnName();

        if ($column === null) {
            return null;
        }

        return SqlHelper::quoteColumn($column, $this->driverName())
            . ($softMode === 'only' ? ' IS NOT NULL' : ' IS NULL');
    }

    private function isEntitySoftDeleted(ClassMetadata $metadata, object $entity): bool
    {
        if ($metadata->softDeleteProperty === null) {
            return false;
        }

        return ReflectionHelper::read($entity, $metadata->softDeleteProperty) !== null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<object>
     */
    public function hydrateEntities(ClassMetadata $metadata, array $rows): array
    {
        return $this->hydrator->hydrateEntities($metadata, $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function hydrateEntity(ClassMetadata $metadata, array $row, ?string $identityKey = null): object
    {
        return $this->hydrator->hydrateEntity($metadata, $row, $identityKey);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function buildSnapshotFromRow(ClassMetadata $metadata, array $row): array
    {
        return $this->hydrator->buildSnapshotFromRow($metadata, $row);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildSnapshot(ClassMetadata $metadata, object $entity): array
    {
        return $this->hydrator->buildSnapshot($metadata, $entity);
    }

    /**
     * @return array{value: mixed, normalized: ?string}
     */
    public function associationIdentifier(AssociationMetadata $association, ?object $target): array
    {
        return $this->hydrator->associationIdentifier($association, $target);
    }

    public function targetIdentifierType(AssociationMetadata $association): string
    {
        return $this->hydrator->targetIdentifierType($association);
    }

    /**
     * @internal
     */
    public function driverName(): string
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
