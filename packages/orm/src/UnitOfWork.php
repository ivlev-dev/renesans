<?php

declare(strict_types=1);

namespace Renesans\Orm;

use DateTimeImmutable;
use Renesans\Orm\Collection\Collection;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Internal\ChangeSetComputer;
use Renesans\Orm\Internal\EntityPersister;
use Renesans\Orm\Internal\JoinSnapshot;
use Renesans\Orm\Internal\JoinSynchronizer;
use Renesans\Orm\Internal\UnitOfWorkSnapshot;
use Renesans\Orm\Internal\UnitOfWorkState;
use Renesans\Orm\Internal\ReflectionHelper;
use Renesans\Orm\Internal\TypeConverter;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use SplMinHeap;
use Throwable;
use WeakReference;

final class UnitOfWork
{
    private readonly UnitOfWorkState $state;

    private readonly ChangeSetComputer $changeSetComputer;

    private readonly EntityPersister $entityPersister;

    private readonly JoinSynchronizer $joinSynchronizer;

    private readonly EntityManager $entityManager;

    private bool $syncMutated = false;

    public function __construct(
        EntityManager $entityManager,
    ) {
        $this->entityManager = $entityManager;
        $this->state = new UnitOfWorkState();
        $joinSnapshot = new JoinSnapshot($this->state, $this->entityManager);
        $this->joinSynchronizer = new JoinSynchronizer($this->state, $this->entityManager, $joinSnapshot);
        $this->changeSetComputer = new ChangeSetComputer($this->state, $this->entityManager, $joinSnapshot);
        $this->entityPersister = new EntityPersister($this->state, $this->entityManager, $this->joinSynchronizer);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function registerProxy(object $proxy, ClassMetadata $metadata, array $values): void
    {
        $key = $this->entityManager->buildIdentityKey($metadata, $values);

        $this->state->proxies[$proxy] = true;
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
        $this->state->registerManagedWithIdentity($entity, $metadata, $snapshot, $key);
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
        return $this->state->findByIdentityKey($key);
    }

    public function forgetProxy(object $proxy, string $identityKey): void
    {
        $this->state->forgetProxy($proxy, $identityKey);
    }

    private function storeIdentityReference(string $key, object $entity): void
    {
        $this->state->identityMap[$key] = WeakReference::create($entity);
        $this->pruneIdentityMapIfNeeded();
    }

    private function pruneIdentityMapIfNeeded(): void
    {
        if (count($this->state->identityMap) < $this->state->identityMapSweepThreshold) {
            return;
        }

        $alive = 0;

        foreach ($this->state->identityMap as $key => $reference) {
            $entity = $reference->get();

            if ($entity === null || (!isset($this->state->managed[$entity]) && !isset($this->state->proxies[$entity]))) {
                unset($this->state->identityMap[$key]);
                continue;
            }

            $alive++;
        }

        $this->state->identityMapSweepThreshold = max(UnitOfWorkState::IDENTITY_MAP_MIN_SWEEP, $alive * 2);
    }

    public function contains(object $entity): bool
    {
        return $this->state->contains($entity);
    }

    public function isScheduledInsert(object $entity): bool
    {
        return $this->state->isScheduledInsert($entity);
    }

    public function persist(object $entity): void
    {
        $id = spl_object_id($entity);

        if (isset($this->state->managed[$entity])) {
            unset($this->state->scheduledDeletes[$id]);

            return;
        }

        if (isset($this->state->scheduledInserts[$id]) && $this->state->scheduledInserts[$id] === $entity) {
            return;
        }

        unset($this->state->scheduledDeletes[$id]);
        $this->state->scheduledInserts[$id] = $entity;

        $metadata = $this->metadataFor($entity);
        $this->cascade($entity, $metadata, 'persist', function (object $target): void {
            $this->persist($target);
        });
    }

    public function remove(object $entity): void
    {
        $id = spl_object_id($entity);

        if (isset($this->state->scheduledInserts[$id]) && $this->state->scheduledInserts[$id] === $entity) {
            unset($this->state->scheduledInserts[$id]);

            return;
        }

        if (isset($this->state->scheduledDeletes[$id]) && $this->state->scheduledDeletes[$id] === $entity) {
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

        unset($this->state->scheduledUpdates[$id]);
        $this->state->scheduledDeletes[$id] = $entity;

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

        if (!isset($this->state->managed[$entity])) {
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

        if (!isset($this->state->managed[$entity])) {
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
        $this->state->clear();
    }

    public function cancelScheduledChanges(object $entity): void
    {
        $this->state->cancelScheduledChanges($entity);
    }

    /**
     * @return list<object>
     */
    public function getManagedEntities(): array
    {
        return $this->state->getManagedEntities();
    }

    /**
     * @return list<object>
     */
    public function getKnownEntities(): array
    {
        return $this->state->getKnownEntities();
    }

    /**
     * @return list<object>
     */
    public function getLastAffectedEntities(): array
    {
        return $this->state->lastAffected;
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
        return $this->changeSetComputer->computeChangeSet($entity);
    }

    public function computeChangeSets(): void
    {
        $this->changeSetComputer->computeChangeSets();
    }

    public function hasChanges(): bool
    {
        return $this->changeSetComputer->hasChanges();
    }

    public function onCommitSuccess(): void
    {
        $this->joinSynchronizer->onCommitSuccess();
    }

    /**
     * @internal
     */
    public function createStateSnapshot(): UnitOfWorkSnapshot
    {
        $snapshot = $this->state->createSnapshot();
        $snapshot->syncMutated = $this->syncMutated;

        foreach ($this->state->getKnownEntities() as $entity) {
            $metadata = $this->metadataFor($entity);
            $values = [];

            if ($metadata->versionProperty !== null) {
                $versionProperty = $metadata->properties[$metadata->versionProperty] ?? null;

                if (
                    $versionProperty !== null
                    && ReflectionHelper::isInitialized($entity, $versionProperty->propertyName)
                ) {
                    $values[$versionProperty->propertyName] = ReflectionHelper::read(
                        $entity,
                        $versionProperty->propertyName,
                    );
                }
            }

            foreach ($metadata->properties as $property) {
                if (!$property->generated || !$property->primary) {
                    continue;
                }

                if (ReflectionHelper::isInitialized($entity, $property->propertyName)) {
                    $values[$property->propertyName] = ReflectionHelper::read($entity, $property->propertyName);
                }
            }

            if ($values !== []) {
                $snapshot->entityProperties[$entity] = $values;
            }
        }

        return $snapshot;
    }

    /**
     * @internal
     */
    public function restoreStateSnapshot(UnitOfWorkSnapshot $snapshot): void
    {
        $this->state->restoreSnapshot($snapshot);
        $this->syncMutated = $snapshot->syncMutated;

        foreach ($snapshot->entityProperties as $entity => $values) {
            foreach ($values as $property => $value) {
                ReflectionHelper::write($entity, $property, $value);
            }
        }
    }

    public function commit(bool $reuseComputedChanges = false): void
    {
        $snapshot = $this->createStateSnapshot();

        try {
            $this->commitInternal($reuseComputedChanges);
        } catch (Throwable $error) {
            $this->restoreStateSnapshot($snapshot);

            throw $error;
        }
    }

    private function commitInternal(bool $reuseComputedChanges): void
    {
        $this->state->lastAffected = [];
        $this->state->newlyInserted = [];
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

        $inserts = $this->orderInserts();
        $deletes = $this->orderDeletes();
        [$earlyDeletes, $lateDeletes] = $this->partitionDeletesForUniqueConflicts($inserts, $deletes);

        foreach ($earlyDeletes as $entity) {
            $this->entityPersister->deleteEntity($entity, $this->metadataFor($entity));
        }

        $this->entityPersister->insertEntities($inserts);

        if ($needRecompute || $insertListeners) {
            $this->changeSetComputer->computeManagedUpdates();
        }

        $updates = array_values($this->state->scheduledUpdates);

        foreach ($updates as $record) {
            $this->entityPersister->updateEntity($record);
        }

        $this->joinSynchronizer->applyJoinChanges();

        foreach ($lateDeletes as $entity) {
            $this->entityPersister->deleteEntity($entity, $this->metadataFor($entity));
        }
    }

    /**
     * @param list<object> $inserts
     * @param list<object> $deletes
     * @return array{0: list<object>, 1: list<object>}
     */
    private function partitionDeletesForUniqueConflicts(array $inserts, array $deletes): array
    {
        if ($inserts === [] || $deletes === []) {
            return [[], $deletes];
        }

        $deleteKeys = [];

        foreach ($deletes as $index => $entity) {
            $metadata = $this->metadataFor($entity);
            $values = $this->uniqueConflictValues($metadata, $entity);

            foreach ($values as $key) {
                $deleteKeys[$key][] = $index;
            }
        }

        if ($deleteKeys === []) {
            return [[], $deletes];
        }

        $earlyIndexes = [];

        foreach ($inserts as $entity) {
            $metadata = $this->metadataFor($entity);
            $values = $this->uniqueConflictValues($metadata, $entity);

            foreach ($values as $key) {
                foreach ($deleteKeys[$key] ?? [] as $index) {
                    $earlyIndexes[$index] = true;
                }
            }
        }

        if ($earlyIndexes === []) {
            return [[], $deletes];
        }

        $early = [];
        $late = [];

        foreach ($deletes as $index => $entity) {
            if (isset($earlyIndexes[$index])) {
                $early[] = $entity;
            } else {
                $late[] = $entity;
            }
        }

        return [$early, $late];
    }

    /**
     * @return list<string>
     */
    private function uniqueConflictValues(ClassMetadata $metadata, object $entity): array
    {
        $keys = [];
        $columns = [];

        foreach ($metadata->properties as $property) {
            if ($property->unique) {
                $columns[] = $property->columnName;
            }
        }

        foreach ($metadata->idProperties as $propertyName) {
            $property = $metadata->properties[$propertyName] ?? null;

            if ($property !== null && $property->columnName !== '') {
                $columns[] = $property->columnName;
            }
        }

        foreach (array_unique($columns) as $column) {
            $propertyName = $metadata->getPropertyNameByColumn($column);

            if ($propertyName === null) {
                continue;
            }

            $property = $metadata->properties[$propertyName] ?? null;

            if ($property === null) {
                continue;
            }

            $value = ReflectionHelper::read($entity, $propertyName);

            if ($value === null) {
                continue;
            }

            $databaseValue = TypeConverter::toDatabase($value, $property->type);
            $keys[] = $metadata->tableName . '|' . $column . '|' . serialize($databaseValue);
        }

        return $keys;
    }

    /**
     * @return list<object>
     */
    private function orderInserts(): array
    {
        $entities = [];

        foreach ($this->state->scheduledInserts as $id => $entity) {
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

        foreach ($this->state->scheduledDeletes as $id => $entity) {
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

        if (isset($this->state->managed[$entity])) {
            unset($this->state->managed[$entity]);
        }

        unset($this->state->m2mSnapshots[$entity]);

        if (isset($this->state->identityMap[$key]) && $this->state->identityMap[$key]->get() === $entity) {
            unset($this->state->identityMap[$key]);
        }

        unset(
            $this->state->scheduledInserts[$id],
            $this->state->scheduledDeletes[$id],
            $this->state->scheduledUpdates[$id],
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

}
