<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use WeakReference;

/**
 * Hydrates inverse one-to-one associations in deferred batches.
 *
 * @internal
 */
final class InverseOneToOneLoader
{
    private const QUERY_CHUNK_SIZE = 500;

    /** @var array<string, array{metadata: ClassMetadata, association: AssociationMetadata, targetMetadata: ClassMetadata, owningAssociation: AssociationMetadata, owners: array<string, WeakReference<object>>}> */
    private array $pendingInverseOneToOnes = [];

    /** @var array<string, true> */
    private array $deferredInverseGroups = [];

    private readonly EntityManager $entityManager;

    private readonly Hydrator $hydrator;

    public function __construct(EntityManager $entityManager, Hydrator $hydrator)
    {
        $this->entityManager = $entityManager;
        $this->hydrator = $hydrator;
    }

    public function clear(): void
    {
        $this->pendingInverseOneToOnes = [];
        $this->deferredInverseGroups = [];
    }

    public function hasDeferredGroups(): bool
    {
        return $this->deferredInverseGroups !== [];
    }

    /**
     * @return list<string>
     */
    public function takeDeferredGroupKeys(): array
    {
        $keys = array_keys($this->deferredInverseGroups);
        $this->deferredInverseGroups = [];

        return $keys;
    }

    public function hasPendingGroup(string $groupKey): bool
    {
        return isset($this->pendingInverseOneToOnes[$groupKey]);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function hydrateInverseOneToOne(object $entity, ClassMetadata $metadata, AssociationMetadata $association, array $row): void
    {
        if ($association->mappedBy === null) {
            return;
        }

        $targetMetadata = $this->entityManager->getClassMetadata($association->targetEntity);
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
        $prefix = AssociationKey::inverseJoinPrefix($association->propertyName);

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

            $softColumn = $targetMetadata->getSoftDeleteColumnName();

            if (($targetRow[$targetIdColumn] ?? null) === null
                || ($softColumn !== null && ($targetRow[$softColumn] ?? null) !== null)
            ) {
                if (ReflectionHelper::getProperty($entity::class, $association->propertyName) !== null) {
                    ReflectionHelper::write($entity, $association->propertyName, null);
                }

                return;
            }

            $target = $this->hydrator->hydrateEntity($targetMetadata, $targetRow);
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
        $groupKey = AssociationKey::collectionGroupKey($metadata, $association);

        if (!isset($this->pendingInverseOneToOnes[$groupKey])) {
            $this->pendingInverseOneToOnes[$groupKey] = [
                'metadata' => $metadata,
                'association' => $association,
                'targetMetadata' => $targetMetadata,
                'owningAssociation' => $owningAssociation,
                'owners' => [],
            ];
        }

        $ownerKey = AssociationKey::collectionOwnerKey($this->entityManager, $metadata, $owner);
        $this->pendingInverseOneToOnes[$groupKey]['owners'][$ownerKey] = WeakReference::create($owner);
        $this->deferredInverseGroups[$groupKey] = true;
    }

    public function flushInverseOneToOneGroup(string $groupKey): void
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

            $ownerParam = AssociationKey::singleIdentifierParameter($this->entityManager, $metadata, $owner);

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

        $this->hydrator->withHydrationBatch(function () use (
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
                $paramKey = AssociationKey::associationParameterKey($ownerParam);
                $uniqueParams[$paramKey] = $ownerParam;
                $ownerKeysByParam[$paramKey][] = $ownerKey;
            }

            $rowsByOwner = [];
            $driver = $this->entityManager->driverName();
            $softColumn = $targetMetadata->getSoftDeleteColumnName();

            foreach (array_chunk($uniqueParams, self::QUERY_CHUNK_SIZE, true) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                $sql = 'SELECT * FROM ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver)
                    . ' WHERE ' . SqlHelper::quoteColumn($ownerColumn, $driver)
                    . ' IN (' . $placeholders . ')';

                if ($softColumn !== null) {
                    $sql .= ' AND ' . SqlHelper::quoteColumn($softColumn, $driver) . ' IS NULL';
                }

                $rows = $this->entityManager->getConnection()->query($sql, array_values($chunk))->rows();

                foreach ($rows as $row) {
                    $fkRaw = $row[$ownerColumn] ?? null;
                    $paramKey = AssociationKey::associationParameterKey($fkRaw);

                    foreach ($ownerKeysByParam[$paramKey] ?? [] as $ownerKey) {
                        if (!isset($rowsByOwner[$ownerKey])) {
                            $rowsByOwner[$ownerKey] = $row;
                        }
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

                $target = $this->hydrator->hydrateEntity($targetMetadata, $row);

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
        $ownerId = AssociationKey::singleIdentifierParameter($this->entityManager, $metadata, $entity);

        if ($ownerId === null) {
            return null;
        }

        $driver = $this->entityManager->driverName();
        $ownerColumn = $owningAssociation->columnName;
        if ($ownerColumn === null) {
            return null;
        }
        $sql = 'SELECT * FROM ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver)
            . ' WHERE ' . SqlHelper::quoteColumn($ownerColumn, $driver) . ' = ?';
        $softColumn = $targetMetadata->getSoftDeleteColumnName();

        if ($softColumn !== null) {
            $sql .= ' AND ' . SqlHelper::quoteColumn($softColumn, $driver) . ' IS NULL';
        }

        $sql .= ' LIMIT 1';
        $row = $this->entityManager->getConnection()->query($sql, [$ownerId])->first();

        if ($row === null) {
            return null;
        }

        return $this->hydrator->hydrateEntity($targetMetadata, $row);
    }
}
