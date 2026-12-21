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
use Renesans\Orm\Internal\CriteriaCompiler;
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

    /** @var array<string, ReflectionClass<object>> */
    private array $proxyReflections = [];

    /**
     * @var array<string, array{
     *     metadata: ClassMetadata,
     *     association: AssociationMetadata,
     *     owners: array<string, array{owner: WeakReference<object>, collection: WeakReference<PersistentCollection>}>
     * }>
     */
    private array $pendingCollections = [];

    /** @var array<string, true> */
    private array $flushingCollections = [];

    /** @var array<string, true> */
    private array $deferredEagerGroups = [];

    /**
     * @var array<string, array{
     *     metadata: ClassMetadata,
     *     association: AssociationMetadata,
     *     targetMetadata: ClassMetadata,
     *     owningAssociation: AssociationMetadata,
     *     owners: array<string, WeakReference<object>>
     * }>
     */
    private array $pendingInverseOneToOnes = [];

    /** @var array<string, true> */
    private array $deferredInverseGroups = [];

    private bool $flushingDeferredEager = false;

    /**
     * @var array<string, array{
     *     metadata: ClassMetadata,
     *     proxies: array<string, array{proxy: WeakReference<object>, values: array<string, mixed>}>
     * }>
     */
    private array $pendingProxies = [];

    private int $hydrationBatchDepth = 0;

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
        $this->registerPendingProxy($metadata, $proxy, $values);

        return $proxy;
    }

    public function initializeProxy(object $proxy): void
    {
        $metadata = $this->getClassMetadata($this->getEntityClass($proxy));
        $proxyId = method_exists($proxy, 'renesansProxyGetId') ? $proxy->renesansProxyGetId() : null;
        $values = $this->normalizeIdentifier($metadata, $proxyId);
        $identityKey = $this->buildIdentityKey($metadata, $values);
        $this->registerPendingProxy($metadata, $proxy, $values, $identityKey);
        $this->flushProxyGroup($this->proxyGroupKey($metadata));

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
        $this->pendingCollections = [];
        $this->flushingCollections = [];
        $this->deferredEagerGroups = [];
        $this->pendingInverseOneToOnes = [];
        $this->deferredInverseGroups = [];
        $this->flushingDeferredEager = false;
        $this->pendingProxies = [];
        $this->hydrationBatchDepth = 0;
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
     * @param list<array<string, mixed>> $rows
     * @return list<object>
     */
    public function hydrateEntities(ClassMetadata $metadata, array $rows): array
    {
        return $this->withHydrationBatch(function () use ($metadata, $rows): array {
            $entities = [];

            foreach ($rows as $row) {
                $entities[] = $this->hydrateEntity($metadata, $row);
            }

            return $entities;
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    public function hydrateEntity(ClassMetadata $metadata, array $row, ?string $identityKey = null): object
    {
        return $this->withHydrationBatch(fn(): object => $this->hydrateEntityInternal($metadata, $row, $identityKey));
    }

    /**
     * @param callable(): mixed $callback
     */
    private function withHydrationBatch(callable $callback): mixed
    {
        $isTopLevel = $this->hydrationBatchDepth === 0;
        $this->hydrationBatchDepth++;

        try {
            return $callback();
        } finally {
            $this->hydrationBatchDepth--;

            if ($isTopLevel) {
                $this->flushDeferredEagerCollections();
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateEntityInternal(ClassMetadata $metadata, array $row, ?string $identityKey): object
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
        $snapshot = $this->hydrateScalarProperties($entity, $metadata, $row, true, []);
        $snapshot = $this->appendAssociationSnapshots($metadata, $row, $snapshot);
        $this->unitOfWork->registerManagedWithIdentity($entity, $metadata, $snapshot, $identityKey);
        $this->hydrateAssociations($entity, $metadata, $row);
        $this->events->dispatch(EventManager::POST_LOAD, $entity, $this);

        return $entity;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function hydrateScalarProperties(
        object $entity,
        ClassMetadata $metadata,
        array $row,
        bool $buildSnapshot,
        array $snapshot,
    ): array {
        $embeddedRoots = [];

        foreach ($metadata->properties as $property) {
            $dot = strpos($property->propertyName, '.');

            if ($dot !== false) {
                $embeddedRoots[substr($property->propertyName, 0, $dot)] = true;

                continue;
            }

            if (!array_key_exists($property->columnName, $row)) {
                if ($buildSnapshot) {
                    $snapshot[$property->propertyName] = null;
                }

                continue;
            }

            $raw = $row[$property->columnName];
            $value = TypeConverter::hydrateValue($raw, $property->type);
            ReflectionHelper::write($entity, $property->propertyName, $value);

            if ($buildSnapshot) {
                $snapshot[$property->propertyName] = $raw === null
                    ? null
                    : TypeConverter::toDatabase($value, $property->type);
            }
        }

        foreach (array_keys($embeddedRoots) as $root) {
            $this->hydrateEmbeddedValue(
                $entity,
                $metadata,
                $root,
                $metadata->className,
                $root,
                $row,
                $buildSnapshot,
                $snapshot,
            );
        }

        return $snapshot;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $snapshot
     */
    private function hydrateEmbeddedValue(
        object $rootEntity,
        ClassMetadata $metadata,
        string $path,
        string $parentClass,
        string $segment,
        array $row,
        bool $buildSnapshot,
        array &$snapshot,
    ): void {
        $prefix = $path . '.';
        $subtreeProperties = [];

        foreach ($metadata->properties as $property) {
            if (str_starts_with($property->propertyName, $prefix)) {
                $subtreeProperties[] = $property;
            }
        }

        if ($subtreeProperties === []) {
            return;
        }

        $allNull = true;

        foreach ($subtreeProperties as $property) {
            if (array_key_exists($property->columnName, $row) && $row[$property->columnName] !== null) {
                $allNull = false;
                break;
            }
        }

        if ($allNull) {
            if (ReflectionHelper::propertyAllowsNull($parentClass, $segment)) {
                ReflectionHelper::write($rootEntity, $path, null);

                if ($buildSnapshot) {
                    foreach ($subtreeProperties as $property) {
                        $snapshot[$property->propertyName] = null;
                    }
                }

                return;
            }

            $fresh = ReflectionHelper::instantiatePropertyType($parentClass, $segment);

            if ($fresh !== null) {
                ReflectionHelper::write($rootEntity, $path, $fresh);
            }

            if ($buildSnapshot) {
                foreach ($subtreeProperties as $property) {
                    $value = ReflectionHelper::read($rootEntity, $property->propertyName);
                    $snapshot[$property->propertyName] = TypeConverter::toDatabase($value, $property->type);
                }
            }

            return;
        }

        $embeddedClass = ReflectionHelper::propertyTypeClass($parentClass, $segment);
        $fresh = ReflectionHelper::instantiatePropertyType($parentClass, $segment);

        if ($fresh !== null) {
            ReflectionHelper::write($rootEntity, $path, $fresh);
        }

        $depth = substr_count($path, '.');
        $childSegments = [];

        foreach ($subtreeProperties as $property) {
            $segments = explode('.', $property->propertyName);

            if (count($segments) === $depth + 2) {
                if (!array_key_exists($property->columnName, $row)) {
                    if ($buildSnapshot) {
                        $snapshot[$property->propertyName] = null;
                    }

                    continue;
                }

                $raw = $row[$property->columnName];

                if ($raw === null) {
                    $leaf = $segments[count($segments) - 1];
                    $allowsNull = ReflectionHelper::propertyAllowsNull($property->declaringClass, $leaf);

                    if ($allowsNull) {
                        ReflectionHelper::write($rootEntity, $property->propertyName, null);
                    }

                    if ($buildSnapshot) {
                        if ($allowsNull) {
                            $snapshot[$property->propertyName] = null;
                        } else {
                            $value = ReflectionHelper::read($rootEntity, $property->propertyName);
                            $snapshot[$property->propertyName] = TypeConverter::toDatabase($value, $property->type);
                        }
                    }

                    continue;
                }

                $value = TypeConverter::hydrateValue($raw, $property->type);
                ReflectionHelper::write($rootEntity, $property->propertyName, $value);

                if ($buildSnapshot) {
                    $snapshot[$property->propertyName] = TypeConverter::toDatabase($value, $property->type);
                }

                continue;
            }

            if ($embeddedClass !== null && count($segments) > $depth + 2) {
                $childSegments[$segments[$depth + 1]] = true;
            }
        }

        if ($embeddedClass === null) {
            return;
        }

        foreach (array_keys($childSegments) as $childSegment) {
            $this->hydrateEmbeddedValue(
                $rootEntity,
                $metadata,
                $path . '.' . $childSegment,
                $embeddedClass,
                $childSegment,
                $row,
                $buildSnapshot,
                $snapshot,
            );
        }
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
    private function loadCollection(
        ClassMetadata $metadata,
        object $owner,
        AssociationMetadata $association,
        PersistentCollection $collection,
    ): array {
        $groupKey = $this->collectionGroupKey($metadata, $association);
        $this->registerPendingCollection($metadata, $association, $owner, $collection);

        if (isset($this->flushingCollections[$groupKey])) {
            $this->loadCollectionDirect($metadata, $owner, $association, $collection);

            return $collection->toArray();
        }

        $this->flushCollectionGroup($groupKey);

        return $collection->toArray();
    }

    private function collectionGroupKey(ClassMetadata $metadata, AssociationMetadata $association): string
    {
        return $metadata->className . '::' . $association->propertyName;
    }

    private function registerPendingCollection(
        ClassMetadata $metadata,
        AssociationMetadata $association,
        object $owner,
        PersistentCollection $collection,
    ): void {
        $groupKey = $this->collectionGroupKey($metadata, $association);

        if (!isset($this->pendingCollections[$groupKey])) {
            $this->pendingCollections[$groupKey] = [
                'metadata' => $metadata,
                'association' => $association,
                'owners' => [],
            ];
        }

        $ownerKey = $this->collectionOwnerKey($metadata, $owner);
        $this->pendingCollections[$groupKey]['owners'][$ownerKey] = [
            'owner' => WeakReference::create($owner),
            'collection' => WeakReference::create($collection),
        ];

        $ownerCount = count($this->pendingCollections[$groupKey]['owners']);

        if ($ownerCount >= 128 && $ownerCount % 64 === 0) {
            $this->prunePendingCollections($groupKey);
        }
    }

    private function prunePendingCollections(string $groupKey): void
    {
        $batch = $this->pendingCollections[$groupKey] ?? null;

        if ($batch === null) {
            return;
        }

        foreach ($batch['owners'] as $ownerKey => $entry) {
            if ($entry['owner']->get() === null || $entry['collection']->get() === null) {
                unset($this->pendingCollections[$groupKey]['owners'][$ownerKey]);
            }
        }
    }

    private function collectionOwnerKey(ClassMetadata $metadata, object $owner): string
    {
        $values = $this->getIdentifierValues($metadata, $owner);

        if ($values !== [] && !in_array(null, $values, true)) {
            return $this->buildIdentityKey($metadata, $values);
        }

        return 'object:' . spl_object_id($owner);
    }

    /**
     * @return list<object>
     */
    private function loadCollectionDirect(
        ClassMetadata $metadata,
        object $owner,
        AssociationMetadata $association,
        PersistentCollection $collection,
    ): array {
        $ownerParam = $this->singleIdentifierParameter($metadata, $owner);

        if ($ownerParam === null) {
            $collection->initializeWith([]);

            return [];
        }

        $ownerKey = $this->collectionOwnerKey($metadata, $owner);
        $this->executeCollectionBatch(
            $metadata,
            $association,
            [$ownerKey => $ownerParam],
            [$ownerKey => ['owner' => $owner, 'collection' => $collection]],
        );

        return $collection->toArray();
    }

    private function flushCollectionGroup(string $groupKey): void
    {
        $batch = $this->pendingCollections[$groupKey] ?? null;

        if ($batch === null) {
            return;
        }

        unset($this->pendingCollections[$groupKey]);
        $metadata = $batch['metadata'];
        $association = $batch['association'];
        $ownerParams = [];
        $entries = [];

        foreach ($batch['owners'] as $ownerKey => $entry) {
            $owner = $entry['owner']->get();
            $collection = $entry['collection']->get();

            if ($owner === null || $collection === null) {
                continue;
            }

            $ownerParam = $this->singleIdentifierParameter($metadata, $owner);

            if ($ownerParam === null) {
                $collection->initializeWith([]);

                continue;
            }

            $ownerParams[$ownerKey] = $ownerParam;
            $entries[$ownerKey] = ['owner' => $owner, 'collection' => $collection];
        }

        if ($entries === []) {
            return;
        }

        $this->flushingCollections[$groupKey] = true;

        try {
            $this->withHydrationBatch(function () use ($metadata, $association, $ownerParams, $entries): void {
                $this->executeCollectionBatch($metadata, $association, $ownerParams, $entries);
            });
        } finally {
            unset($this->flushingCollections[$groupKey]);
        }
    }

    /**
     * @param array<string, mixed> $ownerParams
     * @param array<string, array{owner: object, collection: PersistentCollection}> $entries
     */
    private function executeCollectionBatch(
        ClassMetadata $metadata,
        AssociationMetadata $association,
        array $ownerParams,
        array $entries,
    ): void {
        if ($association->type === AssociationMetadata::ONE_TO_MANY) {
            $this->hydrateOneToManyBatch($metadata, $association, $ownerParams, $entries);

            return;
        }

        if ($association->type === AssociationMetadata::MANY_TO_MANY) {
            $this->hydrateManyToManyBatch($metadata, $association, $ownerParams, $entries);
        }
    }

    /**
     * @param array<string, mixed> $ownerParams
     * @param array<string, array{owner: object, collection: PersistentCollection}> $entries
     */
    private function hydrateOneToManyBatch(
        ClassMetadata $metadata,
        AssociationMetadata $association,
        array $ownerParams,
        array $entries,
    ): void {
        $targetMetadata = $this->getClassMetadata($association->targetEntity);
        $owningAssociation = $association->mappedBy !== null
            ? $targetMetadata->getAssociation($association->mappedBy)
            : null;

        if ($owningAssociation === null || $owningAssociation->columnName === null) {
            throw new OrmException(
                "OneToMany '{$metadata->className}::{$association->propertyName}' has invalid mappedBy",
            );
        }

        $driver = $this->driverName();
        $uniqueParams = [];
        $ownerKeysByParam = [];

        foreach ($ownerParams as $ownerKey => $ownerParam) {
            $paramKey = $this->associationParameterKey($ownerParam);
            $uniqueParams[$paramKey] = $ownerParam;
            $ownerKeysByParam[$paramKey][] = $ownerKey;
        }

        $rowsByOwner = [];

        foreach (array_keys($entries) as $ownerKey) {
            $rowsByOwner[$ownerKey] = [];
        }

        if ($uniqueParams !== []) {
            $placeholders = implode(', ', array_fill(0, count($uniqueParams), '?'));
            $sql = 'SELECT * FROM ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver)
                . ' WHERE ' . SqlHelper::quoteColumn($owningAssociation->columnName, $driver)
                . ' IN (' . $placeholders . ')';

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

            $rows = $this->connection->query($sql, array_values($uniqueParams))->rows();

            foreach ($rows as $row) {
                $fkRaw = $row[$owningAssociation->columnName] ?? null;
                $fkKey = $this->associationParameterKey($fkRaw);

                foreach ($ownerKeysByParam[$fkKey] ?? [] as $ownerKey) {
                    $rowsByOwner[$ownerKey][] = $row;
                }
            }
        }

        foreach ($entries as $ownerKey => $entry) {
            $items = [];

            foreach ($rowsByOwner[$ownerKey] ?? [] as $row) {
                $item = $this->hydrateEntity($targetMetadata, $row);

                if (ReflectionHelper::getProperty($item::class, $owningAssociation->propertyName) !== null) {
                    ReflectionHelper::write($item, $owningAssociation->propertyName, $entry['owner']);
                }

                $items[] = $item;
            }

            $entry['collection']->initializeWith($items);
        }
    }

    /**
     * @param array<string, mixed> $ownerParams
     * @param array<string, array{owner: object, collection: PersistentCollection}> $entries
     */
    private function hydrateManyToManyBatch(
        ClassMetadata $metadata,
        AssociationMetadata $association,
        array $ownerParams,
        array $entries,
    ): void {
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
        $uniqueParams = [];
        $ownerKeysByParam = [];

        foreach ($ownerParams as $ownerKey => $ownerParam) {
            $paramKey = $this->associationParameterKey($ownerParam);
            $uniqueParams[$paramKey] = $ownerParam;
            $ownerKeysByParam[$paramKey][] = $ownerKey;
        }

        $rowsByOwner = [];

        foreach (array_keys($entries) as $ownerKey) {
            $rowsByOwner[$ownerKey] = [];
        }

        if ($uniqueParams !== []) {
            if ($association->owning) {
                $ownerJoinColumn = $association->joinColumns[0];
                $targetJoinColumn = $association->inverseJoinColumns[0];
            } else {
                $ownerJoinColumn = $association->inverseJoinColumns[0];
                $targetJoinColumn = $association->joinColumns[0];
            }

            $driver = $this->driverName();
            $ownerKeyAlias = '__renesans_owner_key__';
            $placeholders = implode(', ', array_fill(0, count($uniqueParams), '?'));
            $sql = 'SELECT t.*, jt.' . SqlHelper::quoteColumn($ownerJoinColumn, $driver)
                . ' AS ' . SqlHelper::quoteColumn($ownerKeyAlias, $driver)
                . ' FROM ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver) . ' t'
                . ' INNER JOIN ' . SqlHelper::quoteTable($association->joinTable, $driver) . ' jt'
                . ' ON jt.' . SqlHelper::quoteColumn($targetJoinColumn, $driver) . ' = t.' . SqlHelper::quoteColumn($targetIdColumn, $driver)
                . ' WHERE jt.' . SqlHelper::quoteColumn($ownerJoinColumn, $driver) . ' IN (' . $placeholders . ')';
            $rows = $this->connection->query($sql, array_values($uniqueParams))->rows();

            foreach ($rows as $row) {
                $ownerRaw = $row[$ownerKeyAlias] ?? null;
                unset($row[$ownerKeyAlias]);
                $paramKey = $this->associationParameterKey($ownerRaw);

                foreach ($ownerKeysByParam[$paramKey] ?? [] as $ownerKey) {
                    $rowsByOwner[$ownerKey][] = $row;
                }
            }
        }

        foreach ($entries as $ownerKey => $entry) {
            $items = [];

            foreach ($rowsByOwner[$ownerKey] ?? [] as $row) {
                $items[] = $this->hydrateEntity($targetMetadata, $row);
            }

            $entry['collection']->initializeWith($items);
        }
    }

    private function associationParameterKey(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('c');
        }

        return serialize($value);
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
                $collection = $this->createCollection($metadata, $entity, $association);

                if ($association->isEager()) {
                    $this->deferEagerCollection($metadata, $association);
                }

                if ($propertyExists) {
                    ReflectionHelper::write($entity, $association->propertyName, $collection);
                }

                continue;
            }

            if ($association->type === AssociationMetadata::MANY_TO_MANY) {
                $collection = $this->createCollection($metadata, $entity, $association);

                if ($association->isEager()) {
                    $this->deferEagerCollection($metadata, $association);
                }

                if ($propertyExists) {
                    ReflectionHelper::write($entity, $association->propertyName, $collection);
                }
            }
        }
    }

    private function createCollection(
        ClassMetadata $metadata,
        object $entity,
        AssociationMetadata $association,
    ): PersistentCollection {
        $collection = null;
        $collection = new PersistentCollection(
            $this,
            $entity,
            $association,
            function () use (&$collection, $metadata, $entity, $association): array {
                if (!$collection instanceof PersistentCollection) {
                    return [];
                }

                return $this->loadCollection($metadata, $entity, $association, $collection);
            },
        );
        $this->registerPendingCollection($metadata, $association, $entity, $collection);

        return $collection;
    }

    private function deferEagerCollection(ClassMetadata $metadata, AssociationMetadata $association): void
    {
        $this->deferredEagerGroups[$this->collectionGroupKey($metadata, $association)] = true;
    }

    private function flushDeferredEagerCollections(): void
    {
        if ($this->flushingDeferredEager) {
            return;
        }

        $this->flushingDeferredEager = true;

        try {
            while ($this->deferredEagerGroups !== [] || $this->deferredInverseGroups !== []) {
                $groups = array_keys($this->deferredEagerGroups);
                $this->deferredEagerGroups = [];

                foreach ($groups as $groupKey) {
                    if (isset($this->pendingCollections[$groupKey])) {
                        $this->flushCollectionGroup($groupKey);
                    }
                }

                $inverseGroups = array_keys($this->deferredInverseGroups);
                $this->deferredInverseGroups = [];

                foreach ($inverseGroups as $groupKey) {
                    if (isset($this->pendingInverseOneToOnes[$groupKey])) {
                        $this->flushInverseOneToOneGroup($groupKey);
                    }
                }
            }
        } finally {
            $this->flushingDeferredEager = false;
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
            $this->registerPendingInverseOneToOne(
                $entity,
                $metadata,
                $association,
                $targetMetadata,
                $owningAssociation,
            );

            return;
        }

        if (ReflectionHelper::getProperty($target::class, $owningAssociation->propertyName) !== null) {
            ReflectionHelper::write($target, $owningAssociation->propertyName, $entity);
        }

        if (ReflectionHelper::getProperty($entity::class, $association->propertyName) !== null) {
            ReflectionHelper::write($entity, $association->propertyName, $target);
        }
    }

    private function registerPendingInverseOneToOne(
        object $owner,
        ClassMetadata $metadata,
        AssociationMetadata $association,
        ClassMetadata $targetMetadata,
        AssociationMetadata $owningAssociation,
    ): void {
        $groupKey = $this->collectionGroupKey($metadata, $association);

        if (!isset($this->pendingInverseOneToOnes[$groupKey])) {
            $this->pendingInverseOneToOnes[$groupKey] = [
                'metadata' => $metadata,
                'association' => $association,
                'targetMetadata' => $targetMetadata,
                'owningAssociation' => $owningAssociation,
                'owners' => [],
            ];
        }

        $ownerKey = $this->collectionOwnerKey($metadata, $owner);
        $this->pendingInverseOneToOnes[$groupKey]['owners'][$ownerKey] = WeakReference::create($owner);
        $this->deferredInverseGroups[$groupKey] = true;
    }

    private function flushInverseOneToOneGroup(string $groupKey): void
    {
        $batch = $this->pendingInverseOneToOnes[$groupKey] ?? null;

        if ($batch === null) {
            return;
        }

        unset($this->pendingInverseOneToOnes[$groupKey]);
        $metadata = $batch['metadata'];
        $association = $batch['association'];
        $targetMetadata = $batch['targetMetadata'];
        $owningAssociation = $batch['owningAssociation'];
        $entries = [];
        $ownerParams = [];

        foreach ($batch['owners'] as $ownerKey => $ownerReference) {
            $owner = $ownerReference->get();

            if ($owner === null) {
                continue;
            }

            $ownerParam = $this->singleIdentifierParameter($metadata, $owner);

            if ($ownerParam === null) {
                if (ReflectionHelper::getProperty($owner::class, $association->propertyName) !== null) {
                    ReflectionHelper::write($owner, $association->propertyName, null);
                }

                continue;
            }

            $entries[$ownerKey] = $owner;
            $ownerParams[$ownerKey] = $ownerParam;
        }

        if ($entries === []) {
            return;
        }

        $ownerColumn = $owningAssociation->columnName;

        if ($ownerColumn === null) {
            return;
        }

        $this->withHydrationBatch(function () use (
            $association,
            $targetMetadata,
            $owningAssociation,
            $ownerColumn,
            $entries,
            $ownerParams,
        ): void {
            $uniqueParams = [];
            $ownerKeysByParam = [];

            foreach ($ownerParams as $ownerKey => $ownerParam) {
                $paramKey = $this->associationParameterKey($ownerParam);
                $uniqueParams[$paramKey] = $ownerParam;
                $ownerKeysByParam[$paramKey][] = $ownerKey;
            }

            $rowsByOwner = [];
            $driver = $this->driverName();
            $placeholders = implode(', ', array_fill(0, count($uniqueParams), '?'));
            $sql = 'SELECT * FROM ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver)
                . ' WHERE ' . SqlHelper::quoteColumn($ownerColumn, $driver)
                . ' IN (' . $placeholders . ')';
            $rows = $this->connection->query($sql, array_values($uniqueParams))->rows();

            foreach ($rows as $row) {
                $fkRaw = $row[$ownerColumn] ?? null;
                $paramKey = $this->associationParameterKey($fkRaw);

                foreach ($ownerKeysByParam[$paramKey] ?? [] as $ownerKey) {
                    if (!isset($rowsByOwner[$ownerKey])) {
                        $rowsByOwner[$ownerKey] = $row;
                    }
                }
            }

            foreach ($entries as $ownerKey => $owner) {
                $row = $rowsByOwner[$ownerKey] ?? null;

                if ($row === null) {
                    if (ReflectionHelper::getProperty($owner::class, $association->propertyName) !== null) {
                        ReflectionHelper::write($owner, $association->propertyName, null);
                    }

                    continue;
                }

                $target = $this->hydrateEntity($targetMetadata, $row);

                if (ReflectionHelper::getProperty($target::class, $owningAssociation->propertyName) !== null) {
                    ReflectionHelper::write($target, $owningAssociation->propertyName, $owner);
                }

                if (ReflectionHelper::getProperty($owner::class, $association->propertyName) !== null) {
                    ReflectionHelper::write($owner, $association->propertyName, $target);
                }
            }
        });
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
        $this->hydrateScalarProperties($entity, $metadata, $row, false, []);
        $this->hydrateAssociations($entity, $metadata, $row);
    }

    private function findBaseSql(ClassMetadata $metadata): string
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

        $sql = $select . ' FROM ' . SqlHelper::quoteTable($metadata->tableName, $driver) . ' r' . $joins;
        $this->findBaseSqlCache[$metadata] = $sql;

        return $sql;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>|null
     */
    private function fetchRowByIdentifier(ClassMetadata $metadata, array $values, string $softMode = 'include'): ?array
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

    private function proxyGroupKey(ClassMetadata $metadata): string
    {
        return strtolower($metadata->className);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function registerPendingProxy(
        ClassMetadata $metadata,
        object $proxy,
        array $values,
        ?string $identityKey = null,
    ): void {
        $groupKey = $this->proxyGroupKey($metadata);

        if (!isset($this->pendingProxies[$groupKey])) {
            $this->pendingProxies[$groupKey] = [
                'metadata' => $metadata,
                'proxies' => [],
            ];
        }

        $key = $identityKey ?? $this->buildIdentityKey($metadata, $values);
        $this->pendingProxies[$groupKey]['proxies'][$key] = [
            'proxy' => WeakReference::create($proxy),
            'values' => $values,
        ];
    }

    private function flushProxyGroup(string $groupKey): void
    {
        $batch = $this->pendingProxies[$groupKey] ?? null;

        if ($batch === null) {
            return;
        }

        unset($this->pendingProxies[$groupKey]);
        $metadata = $batch['metadata'];
        $entries = $batch['proxies'];
        $this->withHydrationBatch(function () use ($metadata, $entries): void {
            $this->hydrateProxyBatch($metadata, $entries);
        });
    }

    /**
     * @param array<string, array{proxy: WeakReference<object>, values: array<string, mixed>}> $entries
     */
    private function hydrateProxyBatch(ClassMetadata $metadata, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        if (count($metadata->idProperties) !== 1) {
            foreach ($entries as $entry) {
                $proxy = $entry['proxy']->get();

                if ($proxy === null) {
                    continue;
                }

                $row = $this->fetchRowByIdentifier($metadata, $entry['values']);

                if ($row !== null) {
                    $this->hydrateProxyInstance($proxy, $metadata, $row);
                }
            }

            return;
        }

        $idProperty = $metadata->idProperties[0];
        $idMetadata = $metadata->properties[$idProperty];
        $paramsByKey = [];

        foreach ($entries as $entry) {
            $param = TypeConverter::toDatabase($entry['values'][$idProperty] ?? null, $idMetadata->type);
            $paramsByKey[$this->associationParameterKey($param)] = $param;
        }

        $driver = $this->driverName();
        $placeholders = implode(', ', array_fill(0, count($paramsByKey), '?'));
        $sql = $this->findBaseSql($metadata)
            . ' WHERE r.' . SqlHelper::quoteColumn($idMetadata->columnName, $driver)
            . ' IN (' . $placeholders . ')';
        $rows = $this->connection->query($sql, array_values($paramsByKey))->rows();
        $rowsByKey = [];

        foreach ($rows as $row) {
            $rowValues = $this->rowIdentifierValues($metadata, $row);

            if ($rowValues === []) {
                continue;
            }

            $param = TypeConverter::toDatabase($rowValues[$idProperty] ?? null, $idMetadata->type);
            $rowsByKey[$this->associationParameterKey($param)] = $row;
        }

        foreach ($entries as $entry) {
            $proxy = $entry['proxy']->get();

            if ($proxy === null) {
                continue;
            }

            $param = TypeConverter::toDatabase($entry['values'][$idProperty] ?? null, $idMetadata->type);
            $row = $rowsByKey[$this->associationParameterKey($param)] ?? null;

            if ($row === null) {
                continue;
            }

            $this->hydrateProxyInstance($proxy, $metadata, $row);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateProxyInstance(object $proxy, ClassMetadata $metadata, array $row): void
    {
        $this->hydrateInto($proxy, $metadata, $row);
        $snapshot = $this->buildSnapshot($metadata, $proxy);
        $values = $this->getIdentifierValues($metadata, $proxy);
        $identityKey = $this->buildIdentityKey($metadata, $values);
        $this->unitOfWork->registerManagedWithIdentity($proxy, $metadata, $snapshot, $identityKey);
        $this->unitOfWork->cancelScheduledChanges($proxy);
        $markInitialized = [$proxy, 'renesansProxyMarkInitialized'];

        if (is_callable($markInitialized)) {
            $markInitialized();
        }

        $this->events->dispatch(EventManager::POST_LOAD, $proxy, $this);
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
