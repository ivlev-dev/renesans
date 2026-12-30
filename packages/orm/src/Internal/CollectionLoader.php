<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use WeakReference;

/**
 * Batches and hydrates lazy/eager collections for owners loaded in one pass.
 *
 * @internal
 */
final class CollectionLoader
{
    private const QUERY_CHUNK_SIZE = 500;

    /** @var array<string, array{metadata: ClassMetadata, association: AssociationMetadata, owners: array<string, array{owner: WeakReference<object>, collection: WeakReference<PersistentCollection>}>}> */
    private array $pendingCollections = [];

    /** @var array<string, true> */
    private array $flushingCollections = [];

    /** @var array<string, true> */
    private array $deferredEagerGroups = [];

    private readonly EntityManager $entityManager;

    private readonly Hydrator $hydrator;

    public function __construct(EntityManager $entityManager, Hydrator $hydrator)
    {
        $this->entityManager = $entityManager;
        $this->hydrator = $hydrator;
    }

    public function clear(): void
    {
        $this->pendingCollections = [];
        $this->flushingCollections = [];
        $this->deferredEagerGroups = [];
    }

    public function hasDeferredEagerGroups(): bool
    {
        return $this->deferredEagerGroups !== [];
    }

    /**
     * @return list<string>
     */
    public function takeDeferredEagerGroupKeys(): array
    {
        $keys = array_keys($this->deferredEagerGroups);
        $this->deferredEagerGroups = [];

        return $keys;
    }

    public function hasPendingGroup(string $groupKey): bool
    {
        return isset($this->pendingCollections[$groupKey]);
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
        $groupKey = AssociationKey::collectionGroupKey($metadata, $association);
        $this->registerPendingCollection($metadata, $association, $owner, $collection);

        if (isset($this->flushingCollections[$groupKey])) {
            $this->loadCollectionDirect($metadata, $owner, $association, $collection);

            return $collection->toArray();
        }

        $this->flushCollectionGroup($groupKey);

        return $collection->toArray();
    }

    private function registerPendingCollection(
        ClassMetadata $metadata,
        AssociationMetadata $association,
        object $owner,
        PersistentCollection $collection,
    ): void {
        $groupKey = AssociationKey::collectionGroupKey($metadata, $association);

        if (!isset($this->pendingCollections[$groupKey])) {
            $this->pendingCollections[$groupKey] = [
                'metadata' => $metadata,
                'association' => $association,
                'owners' => [],
            ];
        }

        $ownerKey = AssociationKey::collectionOwnerKey($this->entityManager, $metadata, $owner);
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

    /**
     * @return list<object>
     */
    private function loadCollectionDirect(
        ClassMetadata $metadata,
        object $owner,
        AssociationMetadata $association,
        PersistentCollection $collection,
    ): array {
        $ownerParam = AssociationKey::singleIdentifierParameter($this->entityManager, $metadata, $owner);

        if ($ownerParam === null) {
            $collection->initializeWith([]);

            return [];
        }

        $ownerKey = AssociationKey::collectionOwnerKey($this->entityManager, $metadata, $owner);
        $this->executeCollectionBatch(
            $metadata,
            $association,
            [$ownerKey => $ownerParam],
            [$ownerKey => ['owner' => $owner, 'collection' => $collection]],
        );

        return $collection->toArray();
    }

    public function flushCollectionGroup(string $groupKey): void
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

            $ownerParam = AssociationKey::singleIdentifierParameter($this->entityManager, $metadata, $owner);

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
            $this->hydrator->withHydrationBatch(function () use ($metadata, $association, $ownerParams, $entries): void {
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
        $targetMetadata = $this->entityManager->getClassMetadata($association->targetEntity);
        $owningAssociation = $association->mappedBy !== null
            ? $targetMetadata->getAssociation($association->mappedBy)
            : null;

        if ($owningAssociation === null || $owningAssociation->columnName === null) {
            throw new OrmException(
                "OneToMany '{$metadata->className}::{$association->propertyName}' has invalid mappedBy",
            );
        }

        $driver = $this->entityManager->driverName();
        $uniqueParams = [];
        $ownerKeysByParam = [];

        foreach ($ownerParams as $ownerKey => $ownerParam) {
            $paramKey = AssociationKey::associationParameterKey($ownerParam);
            $uniqueParams[$paramKey] = $ownerParam;
            $ownerKeysByParam[$paramKey][] = $ownerKey;
        }

        $rowsByOwner = [];

        foreach (array_keys($entries) as $ownerKey) {
            $rowsByOwner[$ownerKey] = [];
        }

        if ($uniqueParams !== []) {
            $softColumn = $targetMetadata->getSoftDeleteColumnName();
            $orderSql = $this->buildOrderBySql($metadata, $association, $targetMetadata, $driver, '');

            foreach (array_chunk($uniqueParams, self::QUERY_CHUNK_SIZE, true) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                $sql = 'SELECT * FROM ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver)
                    . ' WHERE ' . SqlHelper::quoteColumn($owningAssociation->columnName, $driver)
                    . ' IN (' . $placeholders . ')';

                if ($softColumn !== null) {
                    $sql .= ' AND ' . SqlHelper::quoteColumn($softColumn, $driver) . ' IS NULL';
                }

                $sql .= $orderSql;
                $rows = $this->entityManager->getConnection()->query($sql, array_values($chunk))->rows();

                foreach ($rows as $row) {
                    $fkRaw = $row[$owningAssociation->columnName] ?? null;
                    $fkKey = AssociationKey::associationParameterKey($fkRaw);

                    foreach ($ownerKeysByParam[$fkKey] ?? [] as $ownerKey) {
                        $rowsByOwner[$ownerKey][] = $row;
                    }
                }
            }
        }

        foreach ($entries as $ownerKey => $entry) {
            $items = [];

            foreach ($rowsByOwner[$ownerKey] ?? [] as $row) {
                $item = $this->hydrator->hydrateEntity($targetMetadata, $row);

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

        $targetMetadata = $this->entityManager->getClassMetadata($association->targetEntity);

        if (count($targetMetadata->idProperties) !== 1) {
            throw new OrmException(
                "ManyToMany '{$metadata->className}::{$association->propertyName}' requires a single target identifier",
            );
        }

        $targetIdColumn = $targetMetadata->properties[$targetMetadata->idProperties[0]]->columnName;
        $uniqueParams = [];
        $ownerKeysByParam = [];

        foreach ($ownerParams as $ownerKey => $ownerParam) {
            $paramKey = AssociationKey::associationParameterKey($ownerParam);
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

            $driver = $this->entityManager->driverName();
            $ownerKeyAlias = '__renesans_owner_key__';
            $softColumn = $targetMetadata->getSoftDeleteColumnName();
            $orderSql = $this->buildOrderBySql($metadata, $association, $targetMetadata, $driver, 't.');

            foreach (array_chunk($uniqueParams, self::QUERY_CHUNK_SIZE, true) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                $sql = 'SELECT t.*, jt.' . SqlHelper::quoteColumn($ownerJoinColumn, $driver)
                    . ' AS ' . SqlHelper::quoteColumn($ownerKeyAlias, $driver)
                    . ' FROM ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver) . ' t'
                    . ' INNER JOIN ' . SqlHelper::quoteTable($association->joinTable, $driver) . ' jt'
                    . ' ON jt.' . SqlHelper::quoteColumn($targetJoinColumn, $driver) . ' = t.' . SqlHelper::quoteColumn($targetIdColumn, $driver)
                    . ' WHERE jt.' . SqlHelper::quoteColumn($ownerJoinColumn, $driver) . ' IN (' . $placeholders . ')';

                if ($softColumn !== null) {
                    $sql .= ' AND t.' . SqlHelper::quoteColumn($softColumn, $driver) . ' IS NULL';
                }

                $sql .= $orderSql;
                $rows = $this->entityManager->getConnection()->query($sql, array_values($chunk))->rows();

                foreach ($rows as $row) {
                    $ownerRaw = $row[$ownerKeyAlias] ?? null;
                    unset($row[$ownerKeyAlias]);
                    $paramKey = AssociationKey::associationParameterKey($ownerRaw);

                    foreach ($ownerKeysByParam[$paramKey] ?? [] as $ownerKey) {
                        $rowsByOwner[$ownerKey][] = $row;
                    }
                }
            }
        }

        foreach ($entries as $ownerKey => $entry) {
            $items = [];

            foreach ($rowsByOwner[$ownerKey] ?? [] as $row) {
                $items[] = $this->hydrator->hydrateEntity($targetMetadata, $row);
            }

            $entry['collection']->initializeWith($items);
        }
    }

    private function buildOrderBySql(
        ClassMetadata $metadata,
        AssociationMetadata $association,
        ClassMetadata $targetMetadata,
        string $driver,
        string $tablePrefix,
    ): string {
        if ($association->orderBy === []) {
            return '';
        }

        $orderParts = [];

        foreach ($association->orderBy as $field => $direction) {
            $column = $targetMetadata->getColumnName($field);

            if ($column === null) {
                throw new OrmException(
                    "Unknown orderBy field '{$field}' on association '{$metadata->className}::{$association->propertyName}'",
                );
            }

            $orderParts[] = $tablePrefix . SqlHelper::quoteColumn($column, $driver) . ' ' . $direction;
        }

        return ' ORDER BY ' . implode(', ', $orderParts);
    }

    public function createCollection(
        ClassMetadata $metadata,
        object $entity,
        AssociationMetadata $association,
    ): PersistentCollection {
        $collection = null;
        $collection = new PersistentCollection(
            $this->entityManager,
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

    public function deferEagerCollection(ClassMetadata $metadata, AssociationMetadata $association): void
    {
        $this->deferredEagerGroups[AssociationKey::collectionGroupKey($metadata, $association)] = true;
    }
}
