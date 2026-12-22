<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\Collection\Collection;
use Renesans\Orm\Collection\PersistentCollection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;

/**
 * Computes UnitOfWork change sets and detects pending changes.
 *
 * @internal
 */
final class ChangeSetComputer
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

    /**
     * @return array<string, mixed>
     */
    public function computeChangeSet(object $entity): array
    {
        if (!isset($this->state->managed[$entity])) {
            return [];
        }

        $state = $this->state->managed[$entity];
        $metadata = $this->entityManager->getClassMetadata($state->class);
        $record = $this->computeChanges($entity, $metadata, $state);
        $id = spl_object_id($entity);

        if ($record === null) {
            unset($this->state->scheduledUpdates[$id]);

            return [];
        }

        $this->state->scheduledUpdates[$id] = $record;

        return $record['columnValues'];
    }

    public function computeChangeSets(): void
    {
        $this->computeManagedUpdates();
    }

    public function hasChanges(): bool
    {
        if ($this->state->scheduledInserts !== [] || $this->state->scheduledDeletes !== [] || $this->state->scheduledUpdates !== []) {
            return true;
        }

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

                if ($collection instanceof PersistentCollection) {
                    if (!$collection->isInitialized()) {
                        continue;
                    }

                    if ($collection->hasPendingChanges()) {
                        return true;
                    }

                    continue;
                }

                $current = $this->joinSnapshot->currentJoinSnapshot($association, $collection);
                $ownerSnapshots = $this->state->m2mSnapshots[$entity] ?? [];
                $snapshot = $ownerSnapshots[$association->propertyName] ?? [];

                if (!$this->joinSnapshot->snapshotsMatch($current, $snapshot)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function computeManagedUpdates(): void
    {
        $this->state->scheduledUpdates = [];

        foreach ($this->state->managed as $entity => $state) {
            $id = spl_object_id($entity);

            if (isset($this->state->scheduledDeletes[$id])) {
                continue;
            }

            $metadata = $this->entityManager->getClassMetadata($state->class);
            $record = $this->computeChanges($entity, $metadata, $state);

            if ($record !== null) {
                $this->state->scheduledUpdates[$id] = $record;
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function computeChanges(object $entity, ClassMetadata $metadata, EntityState $state): ?array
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

    public function valuesEqual(mixed $left, mixed $right): bool
    {
        if ($left === null || $right === null) {
            return $left === $right;
        }

        return $left === $right;
    }
}
