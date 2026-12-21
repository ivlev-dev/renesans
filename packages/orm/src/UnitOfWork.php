<?php

declare(strict_types=1);

namespace Renesans\Orm;

use DateTimeImmutable;
use Renesans\Orm\Collection\Collection;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Exception\OptimisticLockException;
use Renesans\Orm\Internal\EntityState;
use Renesans\Orm\Internal\ProxyHelper;
use Renesans\Orm\Internal\ReflectionHelper;
use Renesans\Orm\Internal\SqlHelper;
use Renesans\Orm\Internal\TypeConverter;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use Renesans\Orm\Metadata\PropertyMetadata;
use SplMinHeap;
use WeakMap;
use WeakReference;

final class UnitOfWork
{
    private const IDENTITY_MAP_MIN_SWEEP = 64;

    /** @var WeakMap<object, EntityState> */
    private WeakMap $managed;

    /** @var array<string, WeakReference<object>> */
    private array $identityMap = [];

    private int $identityMapSweepThreshold = self::IDENTITY_MAP_MIN_SWEEP;

    /** @var WeakMap<object, true> */
    private WeakMap $proxies;

    /** @var array<int, object> */
    private array $scheduledInserts = [];

    /** @var array<int, object> */
    private array $scheduledDeletes = [];

    /** @var array<int, array<string, mixed>> */
    private array $scheduledUpdates = [];

    /** @var array<int, true> */
    private array $newlyInserted = [];

    /** @var list<object> */
    private array $lastAffected = [];

    /** @var WeakMap<object, array<string, array<string, mixed>>> */
    private WeakMap $m2mSnapshots;

    /** @var WeakMap<ClassMetadata, array<string, string>> */
    private WeakMap $insertSqlCache;

    /** @var WeakMap<ClassMetadata, array<string, string>> */
    private WeakMap $updateSqlCache;

    private ?string $normalizedDriver = null;

    private bool $syncMutated = false;

    public function __construct(
        private readonly EntityManager $entityManager,
    ) {
        $this->managed = new WeakMap();
        $this->proxies = new WeakMap();
        $this->m2mSnapshots = new WeakMap();
        $this->insertSqlCache = new WeakMap();
        $this->updateSqlCache = new WeakMap();
    }

    /**
     * @param array<string, mixed> $values
     */
    public function registerProxy(object $proxy, ClassMetadata $metadata, array $values): void
    {
        $key = $this->entityManager->buildIdentityKey($metadata, $values);

        $this->proxies[$proxy] = true;
        $this->storeIdentityReference($key, $proxy);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function registerManaged(object $entity, ClassMetadata $metadata, array $snapshot): void
    {
        $this->registerManagedWithIdentity($entity, $metadata, $snapshot, $this->identityKeyForEntity($metadata, $entity));
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function registerManagedWithIdentity(object $entity, ClassMetadata $metadata, array $snapshot, ?string $key): void
    {
        $this->managed[$entity] = new EntityState($metadata->className, $snapshot);
        unset($this->proxies[$entity], $this->m2mSnapshots[$entity]);

        if ($key !== null) {
            $this->storeIdentityReference($key, $entity);
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    public function findByIdentity(ClassMetadata $metadata, array $values): ?object
    {
        return $this->findByIdentityKey($this->entityManager->buildIdentityKey($metadata, $values));
    }

    public function findByIdentityKey(string $key): ?object
    {
        if (!isset($this->identityMap[$key])) {
            return null;
        }

        $entity = $this->identityMap[$key]->get();

        if ($entity === null || (!isset($this->managed[$entity]) && !isset($this->proxies[$entity]))) {
            unset($this->identityMap[$key]);

            return null;
        }

        return $entity;
    }

    private function storeIdentityReference(string $key, object $entity): void
    {
        $this->identityMap[$key] = WeakReference::create($entity);
        $this->pruneIdentityMapIfNeeded();
    }

    private function pruneIdentityMapIfNeeded(): void
    {
        if (count($this->identityMap) < $this->identityMapSweepThreshold) {
            return;
        }

        $alive = 0;

        foreach ($this->identityMap as $key => $reference) {
            $entity = $reference->get();

            if ($entity === null || (!isset($this->managed[$entity]) && !isset($this->proxies[$entity]))) {
                unset($this->identityMap[$key]);
                continue;
            }

            $alive++;
        }

        $this->identityMapSweepThreshold = max(self::IDENTITY_MAP_MIN_SWEEP, $alive * 2);
    }

    public function contains(object $entity): bool
    {
        if (isset($this->managed[$entity])) {
            return true;
        }

        $id = spl_object_id($entity);

        return isset($this->scheduledInserts[$id]) && $this->scheduledInserts[$id] === $entity;
    }

    public function isScheduledInsert(object $entity): bool
    {
        $id = spl_object_id($entity);

        return isset($this->scheduledInserts[$id]) && $this->scheduledInserts[$id] === $entity;
    }

    public function persist(object $entity): void
    {
        $id = spl_object_id($entity);

        if (isset($this->managed[$entity])) {
            unset($this->scheduledDeletes[$id]);

            return;
        }

        if (isset($this->scheduledInserts[$id]) && $this->scheduledInserts[$id] === $entity) {
            return;
        }

        unset($this->scheduledDeletes[$id]);
        $this->scheduledInserts[$id] = $entity;

        $metadata = $this->metadataFor($entity);
        $this->cascade($entity, $metadata, 'persist', function (object $target): void {
            $this->persist($target);
        });
    }

    public function remove(object $entity): void
    {
        $id = spl_object_id($entity);

        if (isset($this->scheduledInserts[$id]) && $this->scheduledInserts[$id] === $entity) {
            unset($this->scheduledInserts[$id]);

            return;
        }

        if (isset($this->scheduledDeletes[$id]) && $this->scheduledDeletes[$id] === $entity) {
            return;
        }

        $metadata = $this->metadataFor($entity);

        if ($metadata->softDeleteProperty !== null) {
            $this->softDelete($entity, $metadata);
            $this->cascade($entity, $metadata, 'remove', function (object $target): void {
                $this->remove($target);
            });

            return;
        }

        unset($this->scheduledUpdates[$id]);
        $this->scheduledDeletes[$id] = $entity;

        $this->cascade($entity, $metadata, 'remove', function (object $target): void {
            $this->remove($target);
        });
    }

    public function restore(object $entity): void
    {
        $metadata = $this->metadataFor($entity);

        if ($metadata->softDeleteProperty === null) {
            throw new OrmException("Entity '{$metadata->className}' is not soft-deletable");
        }

        if (!isset($this->managed[$entity])) {
            $snapshot = $this->entityManager->buildSnapshot($metadata, $entity);
            $this->registerManaged($entity, $metadata, $snapshot);
        }

        $current = ReflectionHelper::read($entity, $metadata->softDeleteProperty);

        if ($current === null) {
            return;
        }

        ReflectionHelper::write($entity, $metadata->softDeleteProperty, null);
        $this->computeChangeSet($entity);
    }

    private function softDelete(object $entity, ClassMetadata $metadata): void
    {
        $property = $metadata->softDeleteProperty;

        if ($property === null) {
            return;
        }

        if (!isset($this->managed[$entity])) {
            $snapshot = $this->entityManager->buildSnapshot($metadata, $entity);
            $this->registerManaged($entity, $metadata, $snapshot);
        }

        if (ReflectionHelper::read($entity, $property) !== null) {
            return;
        }

        $propertyMetadata = $metadata->properties[$property];
        $now = new DateTimeImmutable();
        $format = $propertyMetadata->type === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s';
        $value = TypeConverter::hydrateValue($now->format($format), $propertyMetadata->type);
        ReflectionHelper::write($entity, $property, $value);
        $this->computeChangeSet($entity);
    }

    public function detach(object $entity): void
    {
        $visited = [];
        $this->detachRecursive($entity, $visited);
    }

    public function clear(): void
    {
        $this->managed = new WeakMap();
        $this->proxies = new WeakMap();
        $this->identityMap = [];
        $this->identityMapSweepThreshold = self::IDENTITY_MAP_MIN_SWEEP;
        $this->scheduledInserts = [];
        $this->scheduledDeletes = [];
        $this->scheduledUpdates = [];
        $this->newlyInserted = [];
        $this->lastAffected = [];
        $this->m2mSnapshots = new WeakMap();
    }

    public function cancelScheduledChanges(object $entity): void
    {
        $id = spl_object_id($entity);
        unset(
            $this->scheduledInserts[$id],
            $this->scheduledDeletes[$id],
            $this->scheduledUpdates[$id],
        );
    }

    /**
     * @return list<object>
     */
    public function getManagedEntities(): array
    {
        $entities = [];

        foreach ($this->managed as $entity => $_state) {
            $entities[] = $entity;
        }

        return $entities;
    }

    /**
     * @return list<object>
     */
    public function getKnownEntities(): array
    {
        $map = [];

        foreach ($this->managed as $entity => $_state) {
            $map[spl_object_id($entity)] = $entity;
        }

        foreach ($this->scheduledInserts as $id => $entity) {
            $map[$id] = $entity;
        }

        foreach ($this->scheduledDeletes as $id => $entity) {
            $map[$id] = $entity;
        }

        return array_values($map);
    }

    /**
     * @return list<object>
     */
    public function getLastAffectedEntities(): array
    {
        return $this->lastAffected;
    }

    public function onCollectionItemAdded(object $owner, object $item, AssociationMetadata $association): void
    {
        if ($this->contains($item) || $this->isScheduledInsert($item)) {
            return;
        }

        $this->entityManager->persist($item);
    }

    public function onCollectionItemRemoved(object $owner, object $item, AssociationMetadata $association): void
    {
        if ($association->orphanRemoval) {
            $this->entityManager->remove($item);

            return;
        }

        $mappedBy = $association->mappedBy;

        if ($mappedBy !== null && ReflectionHelper::getProperty($item::class, $mappedBy) !== null) {
            ReflectionHelper::write($item, $mappedBy, null);
        }
    }

    public function syncBackReferences(): void
    {
        $this->syncMutated = false;

        foreach ($this->getKnownEntities() as $entity) {
            $metadata = $this->metadataFor($entity);

            foreach ($metadata->associations as $association) {
                if ($association->type !== AssociationMetadata::ONE_TO_MANY || $association->mappedBy === null) {
                    continue;
                }

                $collection = ReflectionHelper::read($entity, $association->propertyName);

                if (!$collection instanceof Collection) {
                    continue;
                }

                if ($collection instanceof PersistentCollection && !$collection->isInitialized()) {
                    continue;
                }

                $mappedBy = $association->mappedBy;

                foreach ($collection->toArray() as $child) {
                    if (!is_object($child)) {
                        continue;
                    }

                    if (ReflectionHelper::getProperty($child::class, $mappedBy) === null) {
                        continue;
                    }

                    $current = ReflectionHelper::read($child, $mappedBy);

                    if ($current !== $entity) {
                        ReflectionHelper::write($child, $mappedBy, $entity);
                        $this->syncMutated = true;
                    }

                    if (!$this->contains($child) && !$this->isScheduledInsert($child)) {
                        $childMetadata = $this->metadataFor($child);
                        $childId = $this->entityManager->getIdentifierValues($childMetadata, $child);

                        if ($childId !== [] && !in_array(null, $childId, true)) {
                            continue;
                        }

                        $this->entityManager->persist($child);
                        $this->syncMutated = true;
                    }
                }
            }

            foreach ($metadata->associations as $association) {
                if ($association->type !== AssociationMetadata::MANY_TO_MANY || !$association->hasCascade('persist')) {
                    continue;
                }

                $collection = ReflectionHelper::read($entity, $association->propertyName);

                if ($collection instanceof PersistentCollection && !$collection->isInitialized()) {
                    continue;
                }

                if ($collection instanceof Collection) {
                    $elements = $collection->toArray();
                } elseif (is_array($collection)) {
                    $elements = $collection;
                } else {
                    continue;
                }

                foreach ($elements as $child) {
                    if (!is_object($child) || $this->contains($child) || $this->isScheduledInsert($child)) {
                        continue;
                    }

                    $childMetadata = $this->metadataFor($child);
                    $childId = $this->entityManager->getIdentifierValues($childMetadata, $child);

                    if ($childId !== [] && in_array(null, $childId, true)) {
                        $this->entityManager->persist($child);
                        $this->syncMutated = true;
                    }
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function computeChangeSet(object $entity): array
    {
        if (!isset($this->managed[$entity])) {
            return [];
        }

        $state = $this->managed[$entity];
        $metadata = $this->entityManager->getClassMetadata($state->class);
        $record = $this->computeChanges($entity, $metadata, $state);
        $id = spl_object_id($entity);

        if ($record === null) {
            unset($this->scheduledUpdates[$id]);

            return [];
        }

        $this->scheduledUpdates[$id] = $record;

        return $record['columnValues'];
    }

    public function computeChangeSets(): void
    {
        $this->computeManagedUpdates();
    }

    public function hasChanges(): bool
    {
        if ($this->scheduledInserts !== [] || $this->scheduledDeletes !== [] || $this->scheduledUpdates !== []) {
            return true;
        }

        foreach ($this->managed as $entity => $state) {
            $metadata = $this->entityManager->getClassMetadata($state->class);

            foreach ($metadata->associations as $association) {
                if ($association->type !== AssociationMetadata::MANY_TO_MANY) {
                    continue;
                }

                $collection = ReflectionHelper::read($entity, $association->propertyName);

                if (!$collection instanceof Collection) {
                    continue;
                }

                if ($collection instanceof PersistentCollection) {
                    if (!$collection->isInitialized()) {
                        continue;
                    }

                    if ($collection->hasPendingChanges()) {
                        return true;
                    }

                    continue;
                }

                $current = $this->currentJoinSnapshot($association, $collection);
                $ownerSnapshots = $this->m2mSnapshots[$entity] ?? [];
                $snapshot = $ownerSnapshots[$association->propertyName] ?? [];

                if (!$this->snapshotsMatch($current, $snapshot)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function commit(bool $reuseComputedChanges = false): void
    {
        $this->lastAffected = [];
        $this->newlyInserted = [];
        $needRecompute = true;

        if (!$reuseComputedChanges) {
            $this->syncBackReferences();
        } elseif ($this->syncMutated) {
            $this->syncBackReferences();
        } else {
            $needRecompute = false;
        }

        $events = $this->entityManager->getEventManager();
        $insertListeners = $events->hasListeners(EventManager::PRE_PERSIST)
            || $events->hasListeners(EventManager::POST_PERSIST);

        $this->insertEntities($this->orderInserts());

        if ($needRecompute || $insertListeners) {
            $this->computeManagedUpdates();
        }

        $updates = array_values($this->scheduledUpdates);

        foreach ($updates as $record) {
            $this->updateEntity($record);
        }

        $this->applyJoinChanges();

        foreach ($this->orderDeletes() as $entity) {
            $metadata = $this->metadataFor($entity);
            $this->deleteEntity($entity, $metadata);
        }
    }

    public function onCommitSuccess(): void
    {
        foreach ($this->managed as $entity => $state) {
            $metadata = $this->entityManager->getClassMetadata($state->class);

            foreach ($metadata->associations as $association) {
                if ($association->type !== AssociationMetadata::MANY_TO_MANY) {
                    continue;
                }

                $collection = ReflectionHelper::read($entity, $association->propertyName);

                if (!$collection instanceof Collection) {
                    continue;
                }

                $ownerSnapshots = $this->m2mSnapshots[$entity] ?? [];

                if ($collection instanceof PersistentCollection && !$collection->isInitialized()) {
                    unset($ownerSnapshots[$association->propertyName]);
                    $this->storeJoinSnapshots($entity, $ownerSnapshots);
                    continue;
                }

                $ownerSnapshots[$association->propertyName] = $this->currentJoinSnapshot($association, $collection);
                $this->storeJoinSnapshots($entity, $ownerSnapshots);

                if ($collection instanceof PersistentCollection) {
                    $collection->clearPendingChanges();
                }
            }
        }

        $this->newlyInserted = [];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function updateEntity(array $record): void
    {
        $entity = $record['entity'];
        $metadata = $this->metadataFor($entity);
        $connection = $this->entityManager->getConnection();
        $events = $this->entityManager->getEventManager();
        $driver = $this->driverName();
        $columnValues = $record['columnValues'];

        $events->dispatch(EventManager::PRE_UPDATE, $entity, $this->entityManager);

        $cacheKey = implode("\x1f", array_map('strval', array_keys($columnValues)));
        $cache = $this->updateSqlCache[$metadata] ?? [];

        if (isset($cache[$cacheKey])) {
            $sql = $cache[$cacheKey];
        } else {
            $setParts = [];

            foreach (array_keys($columnValues) as $column) {
                $setParts[] = SqlHelper::quoteColumn((string) $column, $driver) . ' = ?';
            }

            $whereParts = [];

            foreach ($metadata->idProperties as $property) {
                $propertyMetadata = $metadata->properties[$property];
                $whereParts[] = SqlHelper::quoteColumn($propertyMetadata->columnName, $driver) . ' = ?';
            }

            if ($metadata->versionProperty !== null) {
                $versionMetadata = $metadata->properties[$metadata->versionProperty];
                $whereParts[] = SqlHelper::quoteColumn($versionMetadata->columnName, $driver) . ' = ?';
            }

            $sql = 'UPDATE ' . SqlHelper::quoteTable($metadata->tableName, $driver)
                . ' SET ' . implode(', ', $setParts)
                . ' WHERE ' . implode(' AND ', $whereParts);
            $cache[$cacheKey] = $sql;
            $this->updateSqlCache[$metadata] = $cache;
        }

        $params = array_values($columnValues);
        $idValues = $this->entityManager->getIdentifierValues($metadata, $entity);

        foreach ($metadata->idProperties as $property) {
            $propertyMetadata = $metadata->properties[$property];
            $params[] = TypeConverter::toDatabase($idValues[$property] ?? null, $propertyMetadata->type);
        }

        if ($metadata->versionProperty !== null) {
            $params[] = $record['oldVersion'];
        }

        $result = $connection->execute($sql, $params);

        if ($result->affectedRows() === 0 && $metadata->versionProperty !== null) {
            if (isset($this->managed[$entity])) {
                $this->managed[$entity]->snapshot = $record['newSnapshot'];
            }

            unset($this->scheduledUpdates[spl_object_id($entity)]);

            throw new OptimisticLockException(
                "Optimistic lock failed for entity '{$metadata->className}'"
                . ' with identifier ' . $this->formatValues($idValues),
            );
        }

        if ($metadata->versionProperty !== null) {
            $versionMetadata = $metadata->properties[$metadata->versionProperty];
            $newVersion = $columnValues[$versionMetadata->columnName];
            ReflectionHelper::write(
                $entity,
                $versionMetadata->propertyName,
                TypeConverter::hydrateValue($newVersion, $versionMetadata->type),
            );
        }

        if (isset($this->managed[$entity])) {
            $this->managed[$entity]->snapshot = $record['newSnapshot'];
        }

        unset($this->scheduledUpdates[spl_object_id($entity)]);
        $this->lastAffected[] = $entity;
        $events->dispatch(EventManager::POST_UPDATE, $entity, $this->entityManager);
    }

    /**
     * @param list<object> $entities
     */
    private function insertEntities(array $entities): void
    {
        if ($entities === []) {
            return;
        }

        $events = $this->entityManager->getEventManager();
        $canBatch = !$events->hasListeners(EventManager::PRE_PERSIST)
            && !$events->hasListeners(EventManager::POST_PERSIST);

        if (!$canBatch) {
            foreach ($entities as $entity) {
                $this->insertEntity($entity, $this->metadataFor($entity));
            }

            return;
        }

        /** @var list<array{
         *     entity: object,
         *     metadata: ClassMetadata,
         *     prepared: array{
         *         columns: list<string>,
         *         params: list<mixed>,
         *         snapshot: array<string, mixed>,
         *         generatedProperty: ?PropertyMetadata,
         *         generatedIncluded: bool
         *     }
         * }> $batch
         */
        $batch = [];

        /** @var array<int, true> $batchIds */
        $batchIds = [];

        foreach ($entities as $entity) {
            $metadata = $this->metadataFor($entity);

            if ($batchIds !== [] && $this->referencesBatchEntity($entity, $metadata, $batchIds)) {
                $this->flushInsertBatch($batch, $batchIds);
            }

            $prepared = $this->prepareInsert($entity, $metadata);
            $batchable = $prepared['generatedProperty'] === null || $prepared['generatedIncluded'];
            $signature = $metadata->className . "\x1f" . implode("\x1f", $prepared['columns']);

            if (!$batchable) {
                $this->flushInsertBatch($batch, $batchIds);
                $this->executePreparedInsert($entity, $metadata, $prepared);
                $events->dispatch(EventManager::POST_PERSIST, $entity, $this->entityManager);

                continue;
            }

            if ($batch !== []) {
                $first = $batch[0];
                $batchSignature = $first['metadata']->className
                    . "\x1f"
                    . implode("\x1f", $first['prepared']['columns']);

                if ($signature !== $batchSignature) {
                    $this->flushInsertBatch($batch, $batchIds);
                }
            }

            $batch[] = [
                'entity' => $entity,
                'metadata' => $metadata,
                'prepared' => $prepared,
            ];
            $batchIds[spl_object_id($entity)] = true;
        }

        $this->flushInsertBatch($batch, $batchIds);
    }

    /**
     * @param list<array{
     *     entity: object,
     *     metadata: ClassMetadata,
     *     prepared: array{
     *         columns: list<string>,
     *         params: list<mixed>,
     *         snapshot: array<string, mixed>,
     *         generatedProperty: ?PropertyMetadata,
     *         generatedIncluded: bool
     *     }
     * }> $batch
     * @param array<int, true> $batchIds
     */
    private function flushInsertBatch(array &$batch, array &$batchIds): void
    {
        if ($batch === []) {
            return;
        }

        if (count($batch) === 1) {
            $item = $batch[0];
            $this->executePreparedInsert($item['entity'], $item['metadata'], $item['prepared']);
            $this->entityManager->getEventManager()->dispatch(
                EventManager::POST_PERSIST,
                $item['entity'],
                $this->entityManager,
            );
        } else {
            $this->executeMultiRowInsert($batch[0]['metadata'], $batch);
        }

        $batch = [];
        $batchIds = [];
    }

    /**
     * @param array<int, true> $batchIds
     */
    private function referencesBatchEntity(object $entity, ClassMetadata $metadata, array $batchIds): bool
    {
        foreach ($metadata->associations as $association) {
            if ($association->columnName === null) {
                continue;
            }

            $target = ReflectionHelper::read($entity, $association->propertyName);

            if (is_object($target) && isset($batchIds[spl_object_id($target)])) {
                return true;
            }
        }

        return false;
    }

    private function insertEntity(object $entity, ClassMetadata $metadata): void
    {
        $events = $this->entityManager->getEventManager();
        $events->dispatch(EventManager::PRE_PERSIST, $entity, $this->entityManager);
        $prepared = $this->prepareInsert($entity, $metadata);
        $this->executePreparedInsert($entity, $metadata, $prepared);
        $events->dispatch(EventManager::POST_PERSIST, $entity, $this->entityManager);
    }

    /**
     * @return array{
     *     columns: list<string>,
     *     params: list<mixed>,
     *     snapshot: array<string, mixed>,
     *     generatedProperty: ?PropertyMetadata,
     *     generatedIncluded: bool
     * }
     */
    private function prepareInsert(object $entity, ClassMetadata $metadata): array
    {
        $columns = [];
        $params = [];
        $snapshot = [];
        $generatedProperty = null;
        $generatedIncluded = false;

        foreach ($metadata->properties as $property) {
            $value = ReflectionHelper::read($entity, $property->propertyName);

            if ($property->propertyName === $metadata->versionProperty && $value === null) {
                $value = TypeConverter::hydrateValue(1, $property->type);
                ReflectionHelper::write($entity, $property->propertyName, $value);
            }

            if ($property->generated && $property->primary) {
                $generatedProperty = $property;

                if ($value === null) {
                    continue;
                }

                $generatedIncluded = true;
            }

            $databaseValue = TypeConverter::toDatabase($value, $property->type);
            $columns[] = $property->columnName;
            $params[] = $databaseValue;
            $snapshot[$property->propertyName] = $databaseValue;
        }

        foreach ($metadata->associations as $association) {
            if ($association->columnName === null) {
                continue;
            }

            $target = ReflectionHelper::read($entity, $association->propertyName);
            $targetObject = is_object($target) ? $target : null;
            $identifier = $this->entityManager->associationIdentifier($association, $targetObject);

            if ($targetObject !== null && $identifier['value'] === null) {
                throw new OrmException(
                    "Cannot insert entity '{$metadata->className}': association '{$association->propertyName}' has no identifier",
                );
            }

            $columns[] = $association->columnName;
            $params[] = $identifier['value'];
            $snapshot[$association->propertyName] = $identifier['normalized'];
        }

        return [
            'columns' => $columns,
            'params' => $params,
            'snapshot' => $snapshot,
            'generatedProperty' => $generatedProperty,
            'generatedIncluded' => $generatedIncluded,
        ];
    }

    /**
     * @param array{
     *     columns: list<string>,
     *     params: list<mixed>,
     *     snapshot: array<string, mixed>,
     *     generatedProperty: ?PropertyMetadata,
     *     generatedIncluded: bool
     * } $prepared
     */
    private function executePreparedInsert(object $entity, ClassMetadata $metadata, array $prepared): void
    {
        $connection = $this->entityManager->getConnection();
        $driver = $this->driverName();
        $columns = $prepared['columns'];
        $params = $prepared['params'];
        $snapshot = $prepared['snapshot'];
        $generatedProperty = $prepared['generatedProperty'];
        $generatedIncluded = $prepared['generatedIncluded'];

        $cacheKey = $generatedIncluded ? 'with_generated' : 'without_generated';
        $cache = $this->insertSqlCache[$metadata] ?? [];
        $useReturning = $generatedProperty !== null && !$generatedIncluded && $driver === 'pgsql';

        if (isset($cache[$cacheKey])) {
            $sql = $cache[$cacheKey];
        } else {
            $table = SqlHelper::quoteTable($metadata->tableName, $driver);

            if ($columns === []) {
                $sql = $driver === 'mysql'
                    ? 'INSERT INTO ' . $table . ' () VALUES ()'
                    : 'INSERT INTO ' . $table . ' DEFAULT VALUES';

                if ($useReturning) {
                    $sql .= ' RETURNING ' . SqlHelper::quoteColumn($generatedProperty->columnName, $driver);
                }
            } else {
                $quotedColumns = array_map(
                    static fn(string $column): string => SqlHelper::quoteColumn($column, $driver),
                    $columns,
                );
                $sql = 'INSERT INTO ' . $table
                    . ' (' . implode(', ', $quotedColumns) . ')'
                    . ' VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';

                if ($useReturning) {
                    $sql .= ' RETURNING ' . SqlHelper::quoteColumn($generatedProperty->columnName, $driver);
                }
            }

            $cache[$cacheKey] = $sql;
            $this->insertSqlCache[$metadata] = $cache;
        }

        $result = $connection->execute($sql, $params);

        if ($generatedProperty !== null && !$generatedIncluded) {
            if ($useReturning) {
                $idValue = $result->scalar();

                if ($idValue === null) {
                    $idValue = $result->lastInsertId();
                }

                if ($idValue === null) {
                    $idValue = $connection->lastInsertId();
                }
            } else {
                $idValue = $result->lastInsertId();

                if ($idValue === null) {
                    $idValue = $connection->lastInsertId();
                }
            }

            if ($idValue === null) {
                throw new OrmException("Failed to retrieve generated identifier for '{$metadata->className}'");
            }

            $hydratedId = TypeConverter::hydrateValue($idValue, $generatedProperty->type);
            ReflectionHelper::write($entity, $generatedProperty->propertyName, $hydratedId);
            $snapshot[$generatedProperty->propertyName] = TypeConverter::toDatabase($hydratedId, $generatedProperty->type);
        }

        $this->markInserted($entity, $metadata, $snapshot);
    }

    /**
     * @param list<array{
     *     entity: object,
     *     metadata: ClassMetadata,
     *     prepared: array{
     *         columns: list<string>,
     *         params: list<mixed>,
     *         snapshot: array<string, mixed>,
     *         generatedProperty: ?PropertyMetadata,
     *         generatedIncluded: bool
     *     }
     * }> $items
     */
    private function executeMultiRowInsert(ClassMetadata $metadata, array $items): void
    {
        if ($items === []) {
            return;
        }

        $columns = $items[0]['prepared']['columns'];

        if ($columns === []) {
            foreach ($items as $item) {
                $this->executePreparedInsert($item['entity'], $item['metadata'], $item['prepared']);
                $this->entityManager->getEventManager()->dispatch(
                    EventManager::POST_PERSIST,
                    $item['entity'],
                    $this->entityManager,
                );
            }

            return;
        }

        foreach ($items as $item) {
            if ($item['prepared']['columns'] !== $columns) {
                foreach ($items as $fallbackItem) {
                    $this->executePreparedInsert($fallbackItem['entity'], $fallbackItem['metadata'], $fallbackItem['prepared']);
                    $this->entityManager->getEventManager()->dispatch(
                        EventManager::POST_PERSIST,
                        $fallbackItem['entity'],
                        $this->entityManager,
                    );
                }

                return;
            }
        }

        $driver = $this->driverName();
        $table = SqlHelper::quoteTable($metadata->tableName, $driver);
        $cacheKey = 'batch|' . count($items) . '|' . implode("\x1f", $columns);
        $cache = $this->insertSqlCache[$metadata] ?? [];

        if (isset($cache[$cacheKey])) {
            $sql = $cache[$cacheKey];
        } else {
            $quotedColumns = array_map(
                static fn(string $column): string => SqlHelper::quoteColumn($column, $driver),
                $columns,
            );
            $rowPlaceholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
            $sql = 'INSERT INTO ' . $table
                . ' (' . implode(', ', $quotedColumns) . ')'
                . ' VALUES ' . implode(', ', array_fill(0, count($items), $rowPlaceholders));
            $cache[$cacheKey] = $sql;
            $this->insertSqlCache[$metadata] = $cache;
        }

        $params = [];

        foreach ($items as $item) {
            foreach ($item['prepared']['params'] as $param) {
                $params[] = $param;
            }
        }

        $this->entityManager->getConnection()->execute($sql, $params);

        foreach ($items as $item) {
            $this->markInserted($item['entity'], $item['metadata'], $item['prepared']['snapshot']);
            $this->entityManager->getEventManager()->dispatch(
                EventManager::POST_PERSIST,
                $item['entity'],
                $this->entityManager,
            );
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function markInserted(object $entity, ClassMetadata $metadata, array $snapshot): void
    {
        $identityValues = [];
        $hasIdentity = true;

        foreach ($metadata->idProperties as $idProperty) {
            $value = $snapshot[$idProperty] ?? null;

            if ($value === null) {
                $hasIdentity = false;
                break;
            }

            $identityValues[$idProperty] = $value;
        }

        $identityKey = $hasIdentity && $identityValues !== []
            ? $this->entityManager->buildIdentityKey($metadata, $identityValues)
            : null;
        $this->registerManagedWithIdentity($entity, $metadata, $snapshot, $identityKey);
        $id = spl_object_id($entity);
        unset($this->scheduledInserts[$id]);
        $this->newlyInserted[$id] = true;
        $this->lastAffected[] = $entity;
    }

    private function deleteEntity(object $entity, ClassMetadata $metadata): void
    {
        $connection = $this->entityManager->getConnection();
        $events = $this->entityManager->getEventManager();
        $driver = SqlHelper::normalizeDriver($connection->getDriverName());

        $events->dispatch(EventManager::PRE_REMOVE, $entity, $this->entityManager);

        $idValues = $this->entityManager->getIdentifierValues($metadata, $entity);
        $idParams = [];

        foreach ($metadata->idProperties as $property) {
            $idParams[] = TypeConverter::toDatabase(
                $idValues[$property] ?? null,
                $metadata->properties[$property]->type,
            );
        }

        $this->deleteJoinRowsForEntity($metadata, $idParams);

        $whereParts = [];

        foreach ($metadata->idProperties as $property) {
            $whereParts[] = SqlHelper::quoteColumn($metadata->properties[$property]->columnName, $driver) . ' = ?';
        }

        $sql = 'DELETE FROM ' . SqlHelper::quoteTable($metadata->tableName, $driver)
            . ' WHERE ' . implode(' AND ', $whereParts);

        $connection->execute($sql, $idParams);

        unset($this->managed[$entity], $this->m2mSnapshots[$entity]);
        $key = $this->entityManager->buildIdentityKey($metadata, $idValues);

        if (isset($this->identityMap[$key]) && $this->identityMap[$key]->get() === $entity) {
            unset($this->identityMap[$key]);
        }

        $id = spl_object_id($entity);
        unset($this->scheduledDeletes[$id], $this->scheduledUpdates[$id]);
        $this->lastAffected[] = $entity;
        $events->dispatch(EventManager::POST_REMOVE, $entity, $this->entityManager);
    }

    /**
     * @param list<mixed> $idParams
     */
    private function deleteJoinRowsForEntity(ClassMetadata $metadata, array $idParams): void
    {
        if (count($metadata->idProperties) !== 1) {
            return;
        }

        $connection = $this->entityManager->getConnection();
        $driver = SqlHelper::normalizeDriver($connection->getDriverName());
        $idParam = $idParams[0];
        $executed = [];

        foreach ($metadata->associations as $association) {
            if ($association->type !== AssociationMetadata::MANY_TO_MANY || $association->joinTable === null) {
                continue;
            }

            $joinColumn = $association->joinColumns[0] ?? null;
            $inverseColumn = $association->inverseJoinColumns[0] ?? null;

            if ($joinColumn === null || $inverseColumn === null) {
                continue;
            }

            $key = $association->joinTable . '|' . $joinColumn . '|' . $inverseColumn;

            if (isset($executed[$key])) {
                continue;
            }

            $executed[$key] = true;
            $sql = 'DELETE FROM ' . SqlHelper::quoteTable($association->joinTable, $driver)
                . ' WHERE ' . SqlHelper::quoteColumn($joinColumn, $driver) . ' = ?'
                . ' OR ' . SqlHelper::quoteColumn($inverseColumn, $driver) . ' = ?';
            $connection->execute($sql, [$idParam, $idParam]);
        }

        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $otherMetadata) {
            if (strcasecmp($otherMetadata->className, $metadata->className) === 0) {
                continue;
            }

            foreach ($otherMetadata->associations as $association) {
                if (
                    $association->type !== AssociationMetadata::MANY_TO_MANY
                    || !$association->owning
                    || $association->joinTable === null
                    || strcasecmp($association->targetEntity, $metadata->className) !== 0
                ) {
                    continue;
                }

                $joinColumn = $association->joinColumns[0] ?? null;
                $inverseColumn = $association->inverseJoinColumns[0] ?? null;

                if ($joinColumn === null || $inverseColumn === null) {
                    continue;
                }

                $key = $association->joinTable . '|' . $inverseColumn;

                if (isset($executed[$key])) {
                    continue;
                }

                $executed[$key] = true;
                $sql = 'DELETE FROM ' . SqlHelper::quoteTable($association->joinTable, $driver)
                    . ' WHERE ' . SqlHelper::quoteColumn($inverseColumn, $driver) . ' = ?';
                $connection->execute($sql, [$idParam]);
            }
        }
    }

    private function applyJoinChanges(): void
    {
        $connection = $this->entityManager->getConnection();
        $driver = SqlHelper::normalizeDriver($connection->getDriverName());
        $insertedJoins = [];
        $deletedJoins = [];

        foreach ($this->managed as $owner => $state) {
            $ownerId = spl_object_id($owner);

            if (isset($this->scheduledDeletes[$ownerId])) {
                continue;
            }

            $metadata = $this->entityManager->getClassMetadata($state->class);
            $ownerNew = isset($this->newlyInserted[$ownerId]);

            foreach ($metadata->associations as $association) {
                if ($association->type !== AssociationMetadata::MANY_TO_MANY) {
                    continue;
                }

                if ($association->joinTable === null || $association->joinColumns === [] || $association->inverseJoinColumns === []) {
                    throw new OrmException(
                        "ManyToMany '{$metadata->className}::{$association->propertyName}' is missing join table configuration",
                    );
                }

                $collection = ReflectionHelper::read($owner, $association->propertyName);

                if (!$collection instanceof Collection) {
                    continue;
                }

                if ($collection instanceof PersistentCollection && !$ownerNew) {
                    if (!$collection->isInitialized()) {
                        continue;
                    }

                    if (!$collection->hasPendingChanges()) {
                        continue;
                    }
                }

                $insertObjects = [];
                $removeObjects = [];
                $removeValues = [];

                if ($ownerNew) {
                    $insertObjects = $collection->toArray();
                } elseif ($collection instanceof PersistentCollection) {
                    $insertObjects = $collection->getPendingAdded();
                    $removeObjects = $collection->getPendingRemoved();
                } else {
                    $current = $this->currentJoinSnapshot($association, $collection);
                    $ownerSnapshots = $this->m2mSnapshots[$owner] ?? [];
                    $snapshot = $ownerSnapshots[$association->propertyName] ?? [];

                    foreach ($snapshot as $key => $value) {
                        if (!array_key_exists($key, $current)) {
                            $removeValues[] = $value;
                        }
                    }

                    foreach ($collection->toArray() as $element) {
                        if (!is_object($element)) {
                            continue;
                        }

                        $value = $this->elementJoinValue($association->targetEntity, $element);
                        $key = $this->snapshotKey($value, $element);

                        if (!array_key_exists($key, $snapshot)) {
                            $insertObjects[] = $element;
                        }
                    }
                }

                if ($insertObjects === [] && $removeObjects === [] && $removeValues === []) {
                    if ($collection instanceof PersistentCollection) {
                        $collection->clearPendingChanges();
                    }

                    continue;
                }

                $ownerValue = $this->joinIdentifierValue($metadata, $owner);
                $joinTable = SqlHelper::quoteTable($association->joinTable, $driver);
                $columnA = $association->joinColumns[0];
                $columnB = $association->inverseJoinColumns[0];
                $owning = $association->owning;

                $deleteRow = function (mixed $targetValue) use (
                    &$deletedJoins,
                    $connection,
                    $driver,
                    $joinTable,
                    $columnA,
                    $columnB,
                    $ownerValue,
                    $owning,
                    $association,
                ): void {
                    if ($owning) {
                        $valueA = $ownerValue;
                        $valueB = $targetValue;
                    } else {
                        $valueA = $targetValue;
                        $valueB = $ownerValue;
                    }

                    $key = $association->joinTable . '|' . $columnA . '|' . $columnB . '|' . serialize($valueA) . '|' . serialize($valueB);

                    if (isset($deletedJoins[$key])) {
                        return;
                    }

                    $deletedJoins[$key] = true;
                    $sql = 'DELETE FROM ' . $joinTable
                        . ' WHERE ' . SqlHelper::quoteColumn($columnA, $driver) . ' = ?'
                        . ' AND ' . SqlHelper::quoteColumn($columnB, $driver) . ' = ?';
                    $connection->execute($sql, [$valueA, $valueB]);
                };

                $insertRow = function (mixed $targetValue) use (
                    &$insertedJoins,
                    $connection,
                    $driver,
                    $joinTable,
                    $columnA,
                    $columnB,
                    $ownerValue,
                    $owning,
                    $association,
                ): void {
                    if ($targetValue === null) {
                        throw new OrmException(
                            "Cannot flush ManyToMany association '{$association->propertyName}': target entity is not persisted",
                        );
                    }

                    if ($owning) {
                        $valueA = $ownerValue;
                        $valueB = $targetValue;
                    } else {
                        $valueA = $targetValue;
                        $valueB = $ownerValue;
                    }

                    $key = $association->joinTable . '|' . $columnA . '|' . $columnB . '|' . serialize($valueA) . '|' . serialize($valueB);

                    if (isset($insertedJoins[$key])) {
                        return;
                    }

                    $insertedJoins[$key] = true;
                    $sql = 'INSERT INTO ' . $joinTable
                        . ' (' . SqlHelper::quoteColumn($columnA, $driver) . ', ' . SqlHelper::quoteColumn($columnB, $driver) . ')'
                        . ' VALUES (?, ?)';
                    $connection->execute($sql, [$valueA, $valueB]);
                };

                foreach ($removeObjects as $element) {
                    $deleteRow($this->joinTargetValue($association, $element));
                }

                foreach ($removeValues as $targetValue) {
                    $deleteRow($targetValue);
                }

                foreach ($insertObjects as $element) {
                    if (!is_object($element)) {
                        continue;
                    }

                    $insertRow($this->joinTargetValue($association, $element));
                }

                if ($collection instanceof PersistentCollection) {
                    $collection->clearPendingChanges();
                }
            }
        }
    }

    private function joinIdentifierValue(ClassMetadata $metadata, object $entity): mixed
    {
        if (count($metadata->idProperties) !== 1) {
            throw new OrmException(
                "ManyToMany on entity '{$metadata->className}' requires a single identifier",
            );
        }

        $property = $metadata->idProperties[0];
        $idValues = $this->entityManager->getIdentifierValues($metadata, $entity);
        $value = $idValues[$property] ?? null;

        if ($value === null) {
            throw new OrmException("Entity '{$metadata->className}' has no identifier value");
        }

        return TypeConverter::toDatabase($value, $metadata->properties[$property]->type);
    }

    private function elementJoinValue(string $targetClass, object $target): mixed
    {
        $metadata = $this->entityManager->getClassMetadata($targetClass);

        if (count($metadata->idProperties) !== 1) {
            throw new OrmException(
                "ManyToMany target entity '{$metadata->className}' requires a single identifier",
            );
        }

        $property = $metadata->idProperties[0];

        if (ProxyHelper::isProxy($target)) {
            $raw = ProxyHelper::proxyId($target);

            if (is_array($raw)) {
                $raw = array_key_exists($property, $raw) ? $raw[$property] : reset($raw);
            }
        } else {
            $raw = ReflectionHelper::read($target, $property);
        }

        if ($raw === null) {
            return null;
        }

        return TypeConverter::toDatabase($raw, $metadata->properties[$property]->type);
    }

    private function joinTargetValue(AssociationMetadata $association, object $target): mixed
    {
        $value = $this->elementJoinValue($association->targetEntity, $target);

        if ($value === null) {
            $metadata = $this->entityManager->getClassMetadata($association->targetEntity);

            throw new OrmException(
                "Cannot flush ManyToMany association '{$association->propertyName}': target entity '{$metadata->className}' is not persisted",
            );
        }

        return $value;
    }

    private function snapshotKey(mixed $value, ?object $element = null): string
    {
        if ($value === null) {
            return 'new:' . ($element === null ? '0' : (string) spl_object_id($element));
        }

        return is_scalar($value) ? (string) $value : serialize($value);
    }

    /**
     * @return array<string, mixed>
     */
    private function currentJoinSnapshot(AssociationMetadata $association, Collection $collection): array
    {
        $snapshot = [];

        foreach ($collection->toArray() as $element) {
            if (!is_object($element)) {
                continue;
            }

            $value = $this->elementJoinValue($association->targetEntity, $element);
            $snapshot[$this->snapshotKey($value, $element)] = $value;
        }

        return $snapshot;
    }

    /**
     * @param array<string, array<string, mixed>> $snapshots
     */
    private function storeJoinSnapshots(object $owner, array $snapshots): void
    {
        if ($snapshots === []) {
            unset($this->m2mSnapshots[$owner]);

            return;
        }

        $this->m2mSnapshots[$owner] = $snapshots;
    }

    /**
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    private function snapshotsMatch(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }

        foreach ($left as $key => $_value) {
            if (!array_key_exists($key, $right)) {
                return false;
            }
        }

        return true;
    }

    private function computeManagedUpdates(): void
    {
        $this->scheduledUpdates = [];

        foreach ($this->managed as $entity => $state) {
            $id = spl_object_id($entity);

            if (isset($this->scheduledDeletes[$id])) {
                continue;
            }

            $metadata = $this->entityManager->getClassMetadata($state->class);
            $record = $this->computeChanges($entity, $metadata, $state);

            if ($record !== null) {
                $this->scheduledUpdates[$id] = $record;
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function computeChanges(object $entity, ClassMetadata $metadata, EntityState $state): ?array
    {
        $snapshot = $state->snapshot;
        $changes = [];
        $newSnapshot = $snapshot;

        foreach ($metadata->properties as $property) {
            if ($property->propertyName === $metadata->versionProperty) {
                continue;
            }

            $value = ReflectionHelper::read($entity, $property->propertyName);
            $databaseValue = TypeConverter::toDatabase($value, $property->type);
            $oldValue = $snapshot[$property->propertyName] ?? null;

            if (!$this->valuesEqual($databaseValue, $oldValue)) {
                $changes[$property->columnName] = $databaseValue;
                $newSnapshot[$property->propertyName] = $databaseValue;
            }
        }

        foreach ($metadata->associations as $association) {
            if ($association->columnName === null) {
                continue;
            }

            $target = ReflectionHelper::read($entity, $association->propertyName);
            $targetObject = is_object($target) ? $target : null;
            $identifier = $this->entityManager->associationIdentifier($association, $targetObject);
            $oldValue = $snapshot[$association->propertyName] ?? null;

            if ($identifier['normalized'] !== $oldValue) {
                $changes[$association->columnName] = $identifier['value'];
                $newSnapshot[$association->propertyName] = $identifier['normalized'];
            }
        }

        if ($changes === []) {
            return null;
        }

        $oldVersion = null;

        if ($metadata->versionProperty !== null) {
            $versionMetadata = $metadata->properties[$metadata->versionProperty];
            $oldSnapshotVersion = $snapshot[$versionMetadata->propertyName] ?? null;
            $oldVersion = $oldSnapshotVersion === null ? 0 : (int) $oldSnapshotVersion;
            $newVersion = $oldVersion + 1;
            $changes[$versionMetadata->columnName] = $newVersion;
            $newSnapshot[$versionMetadata->propertyName] = $newVersion;
        }

        return [
            'entity' => $entity,
            'class' => $metadata->className,
            'columnValues' => $changes,
            'newSnapshot' => $newSnapshot,
            'oldVersion' => $oldVersion,
        ];
    }

    private function valuesEqual(mixed $left, mixed $right): bool
    {
        if ($left === null || $right === null) {
            return $left === $right;
        }

        return $left === $right;
    }

    /**
     * @return list<object>
     */
    private function orderInserts(): array
    {
        $entities = [];

        foreach ($this->scheduledInserts as $id => $entity) {
            $entities[$id] = $entity;
        }

        $visited = [];
        $visiting = [];
        $result = [];
        $visit = function (int $id) use (&$visit, &$visited, &$visiting, &$result, $entities): void {
            if (isset($visited[$id]) || isset($visiting[$id])) {
                return;
            }

            $visiting[$id] = true;
            $entity = $entities[$id];
            $metadata = $this->metadataFor($entity);

            foreach ($metadata->associations as $association) {
                if ($association->columnName === null) {
                    continue;
                }

                $target = ReflectionHelper::read($entity, $association->propertyName);

                if (!is_object($target)) {
                    continue;
                }

                $targetId = spl_object_id($target);

                if ($targetId !== $id && isset($entities[$targetId])) {
                    $visit($targetId);
                }
            }

            $result[] = $entity;
            unset($visiting[$id]);
            $visited[$id] = true;
        };

        foreach (array_keys($entities) as $id) {
            $visit($id);
        }

        return $result;
    }

    /**
     * @return list<object>
     */
    private function orderDeletes(): array
    {
        $entities = [];
        $index = [];

        foreach ($this->scheduledDeletes as $id => $entity) {
            $entities[$id] = $entity;
            $index[$id] = count($index);
        }

        $adjacency = [];
        $indegree = [];

        foreach ($entities as $id => $entity) {
            $adjacency[$id] = [];
            $indegree[$id] ??= 0;
            $metadata = $this->metadataFor($entity);

            foreach ($metadata->associations as $association) {
                if ($association->columnName === null) {
                    continue;
                }

                $target = ReflectionHelper::read($entity, $association->propertyName);

                if (!is_object($target)) {
                    continue;
                }

                $targetId = spl_object_id($target);

                if ($targetId === $id || !isset($entities[$targetId])) {
                    continue;
                }

                $adjacency[$id][] = $targetId;
                $indegree[$targetId] = ($indegree[$targetId] ?? 0) + 1;
            }
        }

        /** @var SplMinHeap<array{int, int}> $queue */
        $queue = new SplMinHeap();

        foreach (array_keys($entities) as $id) {
            if (($indegree[$id] ?? 0) === 0) {
                $queue->insert([$index[$id], $id]);
            }
        }

        $result = [];
        $processed = [];

        while (!$queue->isEmpty()) {
            /** @var array{int, int} $entry */
            $entry = $queue->extract();
            $id = $entry[1];
            $processed[$id] = true;
            $result[] = $entities[$id];

            foreach ($adjacency[$id] ?? [] as $targetId) {
                $indegree[$targetId]--;

                if ($indegree[$targetId] === 0) {
                    $queue->insert([$index[$targetId], $targetId]);
                }
            }
        }

        foreach (array_keys($entities) as $id) {
            if (!isset($processed[$id])) {
                $result[] = $entities[$id];
            }
        }

        return $result;
    }

    /**
     * @param array<int, true> $visited
     */
    private function detachRecursive(object $entity, array &$visited): void
    {
        $id = spl_object_id($entity);

        if (isset($visited[$id])) {
            return;
        }

        $visited[$id] = true;
        $metadata = $this->metadataFor($entity);

        foreach ($metadata->associations as $association) {
            if (!$association->hasCascade('detach')) {
                continue;
            }

            $value = ReflectionHelper::read($entity, $association->propertyName);

            if ($association->isToOne()) {
                if (is_object($value)) {
                    $this->detachRecursive($value, $visited);
                }

                continue;
            }

            if ($value instanceof PersistentCollection) {
                if (!$value->isInitialized()) {
                    continue;
                }

                $value = $value->toArray();
            }

            if (is_iterable($value)) {
                foreach ($value as $element) {
                    if (is_object($element)) {
                        $this->detachRecursive($element, $visited);
                    }
                }
            }
        }

        $idValues = $this->entityManager->getIdentifierValues($metadata, $entity);
        $key = $this->entityManager->buildIdentityKey($metadata, $idValues);

        if (isset($this->managed[$entity])) {
            unset($this->managed[$entity]);
        }

        unset($this->m2mSnapshots[$entity]);

        if (isset($this->identityMap[$key]) && $this->identityMap[$key]->get() === $entity) {
            unset($this->identityMap[$key]);
        }

        unset(
            $this->scheduledInserts[$id],
            $this->scheduledDeletes[$id],
            $this->scheduledUpdates[$id],
        );
    }

    /**
     * @param callable(object): void $callback
     */
    private function cascade(object $entity, ClassMetadata $metadata, string $operation, callable $callback): void
    {
        foreach ($metadata->associations as $association) {
            if (!$association->hasCascade($operation) && !($operation === 'remove' && $association->orphanRemoval)) {
                continue;
            }

            $value = ReflectionHelper::read($entity, $association->propertyName);

            if ($association->isToOne()) {
                if (is_object($value)) {
                    $callback($value);
                }

                continue;
            }

            if ($value instanceof PersistentCollection) {
                if (!$value->isInitialized()) {
                    if ($operation !== 'remove') {
                        continue;
                    }

                    $value->initialize();
                }

                $value = $value->toArray();
            }

            if (is_array($value) || $value instanceof \Traversable) {
                foreach ($value as $element) {
                    if (is_object($element)) {
                        $callback($element);
                    }
                }
            }
        }
    }

    private function metadataFor(object $entity): ClassMetadata
    {
        return $this->entityManager->getClassMetadata($this->entityManager->getEntityClass($entity));
    }

    private function driverName(): string
    {
        return $this->normalizedDriver ??= SqlHelper::normalizeDriver(
            $this->entityManager->getConnection()->getDriverName(),
        );
    }

    private function identityKeyForEntity(ClassMetadata $metadata, object $entity): ?string
    {
        $values = $this->entityManager->getIdentifierValues($metadata, $entity);

        if ($values === []) {
            return null;
        }

        foreach ($values as $value) {
            if ($value === null) {
                return null;
            }
        }

        return $this->entityManager->buildIdentityKey($metadata, $values);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function formatValues(array $values): string
    {
        $parts = [];

        foreach ($values as $key => $value) {
            $parts[] = $key . '=' . (is_scalar($value) || $value === null ? var_export($value, true) : get_debug_type($value));
        }

        return '{' . implode(', ', $parts) . '}';
    }
}
