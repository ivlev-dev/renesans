<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\EventManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Exception\OptimisticLockException;
use Renesans\Orm\Metadata\ClassMetadata;
use Renesans\Orm\Metadata\PropertyMetadata;
use WeakMap;

/**
 * Executes SQL updates, inserts (including multi-row batching) and deletes for UnitOfWork.
 *
 * @internal
 */
final class EntityPersister
{
    private readonly UnitOfWorkState $state;

    private readonly EntityManager $entityManager;

    private readonly JoinSynchronizer $joinSynchronizer;

    /** @var WeakMap<ClassMetadata, array<string, string>> */
    private WeakMap $insertSqlCache;

    /** @var WeakMap<ClassMetadata, array<string, string>> */
    private WeakMap $updateSqlCache;

    public function __construct(
        UnitOfWorkState $state,
        EntityManager $entityManager,
        JoinSynchronizer $joinSynchronizer,
    ) {
        $this->state = $state;
        $this->entityManager = $entityManager;
        $this->joinSynchronizer = $joinSynchronizer;
        $this->insertSqlCache = new WeakMap();
        $this->updateSqlCache = new WeakMap();
    }

    private function metadataFor(object $entity): ClassMetadata
    {
        return $this->entityManager->getClassMetadata($this->entityManager->getEntityClass($entity));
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

    /**
     * @param array<string, mixed> $record
     */
    public function updateEntity(array $record): void
    {
        $entity = $record['entity'];
        $metadata = $this->metadataFor($entity);
        $connection = $this->entityManager->getConnection();
        $events = $this->entityManager->getEventManager();
        $driver = $this->entityManager->driverName();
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
            if (!$this->versionRowExists($metadata, $idValues, $record['oldVersion'])) {
                throw new OptimisticLockException(
                    "Optimistic lock failed for entity '{$metadata->className}'"
                    . ' with identifier ' . $this->formatValues($idValues),
                );
            }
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

        if (isset($this->state->managed[$entity])) {
            $this->state->managed[$entity]->snapshot = $record['newSnapshot'];
        }

        unset($this->state->scheduledUpdates[spl_object_id($entity)]);
        $this->state->lastAffected[] = $entity;
        $events->dispatch(EventManager::POST_UPDATE, $entity, $this->entityManager);
    }

    /**
     * @param array<string, mixed> $idValues
     */
    private function versionRowExists(ClassMetadata $metadata, array $idValues, mixed $oldVersion): bool
    {
        $driver = $this->entityManager->driverName();
        $where = [];

        foreach ($metadata->idProperties as $property) {
            $where[] = SqlHelper::quoteColumn($metadata->properties[$property]->columnName, $driver) . ' = ?';
        }

        $params = [];

        foreach ($metadata->idProperties as $property) {
            $params[] = TypeConverter::toDatabase(
                $idValues[$property] ?? null,
                $metadata->properties[$property]->type,
            );
        }

        if ($metadata->versionProperty !== null) {
            $versionMetadata = $metadata->properties[$metadata->versionProperty];
            $where[] = SqlHelper::quoteColumn($versionMetadata->columnName, $driver) . ' = ?';
            $params[] = $oldVersion;
        }

        $sql = 'SELECT COUNT(*) FROM ' . SqlHelper::quoteTable($metadata->tableName, $driver)
            . ' WHERE ' . implode(' AND ', $where);

        return (int) $this->entityManager->getConnection()->query($sql, $params)->scalar() > 0;
    }

    /**
     * @param list<object> $entities
     */
    public function insertEntities(array $entities): void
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
        $driver = $this->entityManager->driverName();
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
                    static fn (string $column): string => SqlHelper::quoteColumn($column, $driver),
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

        $driver = $this->entityManager->driverName();
        $table = SqlHelper::quoteTable($metadata->tableName, $driver);
        $cacheKey = 'batch|' . count($items) . '|' . implode("\x1f", $columns);
        $cache = $this->insertSqlCache[$metadata] ?? [];

        if (isset($cache[$cacheKey])) {
            $sql = $cache[$cacheKey];
        } else {
            $quotedColumns = array_map(
                static fn (string $column): string => SqlHelper::quoteColumn($column, $driver),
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
        $this->state->registerManagedWithIdentity($entity, $metadata, $snapshot, $identityKey);
        $id = spl_object_id($entity);
        unset($this->state->scheduledInserts[$id]);
        $this->state->newlyInserted[$id] = true;
        $this->state->lastAffected[] = $entity;
    }

    public function deleteEntity(object $entity, ClassMetadata $metadata): void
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

        $this->joinSynchronizer->deleteJoinRowsForEntity($metadata, $idParams);

        $whereParts = [];

        foreach ($metadata->idProperties as $property) {
            $whereParts[] = SqlHelper::quoteColumn($metadata->properties[$property]->columnName, $driver) . ' = ?';
        }

        $sql = 'DELETE FROM ' . SqlHelper::quoteTable($metadata->tableName, $driver)
            . ' WHERE ' . implode(' AND ', $whereParts);

        $connection->execute($sql, $idParams);

        unset($this->state->managed[$entity], $this->state->m2mSnapshots[$entity]);
        $key = $this->entityManager->buildIdentityKey($metadata, $idValues);

        if (isset($this->state->identityMap[$key]) && $this->state->identityMap[$key]->get() === $entity) {
            unset($this->state->identityMap[$key]);
        }

        $id = spl_object_id($entity);
        unset($this->state->scheduledDeletes[$id], $this->state->scheduledUpdates[$id]);
        $this->state->lastAffected[] = $entity;
        $events->dispatch(EventManager::POST_REMOVE, $entity, $this->entityManager);
    }
}
