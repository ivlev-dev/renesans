<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\Collection\Collection;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use Renesans\Orm\Metadata\PropertyMetadata;

/**
 * Applies ManyToMany join-table inserts/deletes and snapshots them after commit.
 *
 * @internal
 */
final class JoinSynchronizer
{
    private readonly UnitOfWorkState $state;

    private readonly EntityManager $entityManager;

    private readonly JoinSnapshot $joinSnapshot;

    public function __construct(
        UnitOfWorkState $state,
        EntityManager $entityManager,
        JoinSnapshot $joinSnapshot,
    ) {
        $this->state = $state;
        $this->entityManager = $entityManager;
        $this->joinSnapshot = $joinSnapshot;
    }

    public function applyJoinChanges(): void
    {
        $connection = $this->entityManager->getConnection();
        $driver = SqlHelper::normalizeDriver($connection->getDriverName());
        $insertedJoins = [];
        $deletedJoins = [];
        $pendingDeletes = [];
        $pendingInserts = [];

        foreach ($this->state->managed as $owner => $state) {
            $ownerId = spl_object_id($owner);

            if (isset($this->state->scheduledDeletes[$ownerId])) {
                continue;
            }

            $metadata = $this->entityManager->getClassMetadata($state->class);
            $ownerNew = isset($this->state->newlyInserted[$ownerId]);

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
                    $current = $this->joinSnapshot->currentJoinSnapshot($association, $collection);
                    $ownerSnapshots = $this->state->m2mSnapshots[$owner] ?? [];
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

                        $value = $this->joinSnapshot->elementJoinValue($association->targetEntity, $element);
                        $key = $this->joinSnapshot->snapshotKey($value, $element);

                        if (!array_key_exists($key, $snapshot)) {
                            $insertObjects[] = $element;
                        }
                    }
                }

                if ($insertObjects === [] && $removeObjects === [] && $removeValues === []) {
                    continue;
                }

                $ownerValue = $this->joinSnapshot->joinIdentifierValue($metadata, $owner);
                $joinTable = SqlHelper::quoteTable($association->joinTable, $driver);
                $columnA = $association->joinColumns[0];
                $columnB = $association->inverseJoinColumns[0];
                $owning = $association->owning;

                $deleteRow = function (mixed $targetValue) use (
                    &$deletedJoins,
                    &$pendingDeletes,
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
                    $groupKey = $association->joinTable . '|' . $columnA . '|' . $columnB;
                    $pendingDeletes[$groupKey]['joinTable'] = $joinTable;
                    $pendingDeletes[$groupKey]['columnA'] = $columnA;
                    $pendingDeletes[$groupKey]['columnB'] = $columnB;
                    $pendingDeletes[$groupKey]['pairs'][] = [$valueA, $valueB];
                };

                $insertRow = function (mixed $targetValue) use (
                    &$insertedJoins,
                    &$pendingInserts,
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
                    $groupKey = $association->joinTable . '|' . $columnA . '|' . $columnB;
                    $pendingInserts[$groupKey]['joinTable'] = $joinTable;
                    $pendingInserts[$groupKey]['columnA'] = $columnA;
                    $pendingInserts[$groupKey]['columnB'] = $columnB;
                    $pendingInserts[$groupKey]['pairs'][] = [$valueA, $valueB];
                };

                foreach ($removeObjects as $element) {
                    $deleteRow($this->joinSnapshot->joinTargetValue($association, $element));
                }

                foreach ($removeValues as $targetValue) {
                    $deleteRow($targetValue);
                }

                foreach ($insertObjects as $element) {
                    if (!is_object($element)) {
                        continue;
                    }

                    $insertRow($this->joinSnapshot->joinTargetValue($association, $element));
                }
            }
        }
        foreach ($pendingDeletes as $group) {
            foreach (array_chunk($group['pairs'], 200) as $chunk) {
                $conditions = [];
                $params = [];

                foreach ($chunk as [$valueA, $valueB]) {
                    $conditions[] = '(' . SqlHelper::quoteColumn($group['columnA'], $driver) . ' = ? AND '
                        . SqlHelper::quoteColumn($group['columnB'], $driver) . ' = ?)';
                    $params[] = $valueA;
                    $params[] = $valueB;
                }

                $sql = 'DELETE FROM ' . $group['joinTable'] . ' WHERE ' . implode(' OR ', $conditions);
                $connection->execute($sql, $params);
            }
        }

        foreach ($pendingInserts as $group) {
            foreach (array_chunk($group['pairs'], 500) as $chunk) {
                $placeholders = [];
                $params = [];

                foreach ($chunk as [$valueA, $valueB]) {
                    $placeholders[] = '(?, ?)';
                    $params[] = $valueA;
                    $params[] = $valueB;
                }

                $sql = 'INSERT INTO ' . $group['joinTable']
                    . ' (' . SqlHelper::quoteColumn($group['columnA'], $driver) . ', '
                    . SqlHelper::quoteColumn($group['columnB'], $driver) . ')'
                    . ' VALUES ' . implode(', ', $placeholders);
                $connection->execute($sql, $params);
            }
        }
    }

    /**
     * @param list<mixed> $idParams
     */
    public function deleteJoinRowsForEntity(ClassMetadata $metadata, array $idParams): void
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

    public function onCommitSuccess(): void
    {
        foreach ($this->state->managed as $entity => $state) {
            $metadata = $this->entityManager->getClassMetadata($state->class);

            foreach ($metadata->associations as $association) {
                if ($association->type !== AssociationMetadata::MANY_TO_MANY) {
                    continue;
                }

                $collection = ReflectionHelper::read($entity, $association->propertyName);

                if (!$collection instanceof Collection) {
                    continue;
                }

                $ownerSnapshots = $this->state->m2mSnapshots[$entity] ?? [];

                if ($collection instanceof PersistentCollection && !$collection->isInitialized()) {
                    unset($ownerSnapshots[$association->propertyName]);
                    $this->joinSnapshot->storeJoinSnapshots($entity, $ownerSnapshots);
                    continue;
                }

                $ownerSnapshots[$association->propertyName] = $this->joinSnapshot->currentJoinSnapshot($association, $collection);
                $this->joinSnapshot->storeJoinSnapshots($entity, $ownerSnapshots);

                if ($collection instanceof PersistentCollection) {
                    $collection->clearPendingChanges();
                }
            }
        }

        $this->state->newlyInserted = [];
    }
}
