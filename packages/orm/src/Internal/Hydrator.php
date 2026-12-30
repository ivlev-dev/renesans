<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\EntityManager;
use Renesans\Orm\EventManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use Renesans\Orm\Metadata\PropertyMetadata;
use ReflectionClass;
use Throwable;
use WeakMap;

/**
 * Hydrates entities from database rows, builds snapshots and loads to-one associations.
 *
 * @internal
 */
final class Hydrator
{
    private int $hydrationBatchDepth = 0;

    /** @var list<object> */
    private array $deferredPostLoad = [];

    private readonly EntityManager $entityManager;

    /** @var \WeakMap<ClassMetadata, array{columns: list<array{property: string, column: string, type: string, enumClass: ?string}>, embeddedRoots: list<string>}> */
    private \WeakMap $scalarPlans;

    public function __construct(EntityManager $entityManager)
    {
        $this->entityManager = $entityManager;
        $this->scalarPlans = new \WeakMap();
    }

    public function reset(): void
    {
        $this->hydrationBatchDepth = 0;
        $this->deferredPostLoad = [];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<object>
     */
    public function hydrateEntities(ClassMetadata $metadata, array $rows): array
    {
        return $this->withHydrationBatch(function () use ($metadata, $rows): array {
            $entities = [];
            $seen = [];

            foreach ($rows as $row) {
                $entity = $this->hydrateEntity($metadata, $row);
                $id = spl_object_id($entity);

                if (isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;
                $entities[] = $entity;
            }

            return $entities;
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    public function hydrateEntity(ClassMetadata $metadata, array $row, ?string $identityKey = null): object
    {
        return $this->withHydrationBatch(fn (): object => $this->hydrateEntityInternal($metadata, $row, $identityKey));
    }

    /**
     * @param callable(): mixed $callback
     */
    public function withHydrationBatch(callable $callback): mixed
    {
        $isTopLevel = $this->hydrationBatchDepth === 0;
        $this->hydrationBatchDepth++;

        if (!$isTopLevel) {
            try {
                return $callback();
            } finally {
                $this->hydrationBatchDepth--;
            }
        }

        try {
            $result = $callback();
        } catch (Throwable $error) {
            try {
                $this->entityManager->flushDeferredEagerCollections();
            } catch (Throwable $flushError) {
                error_log(sprintf('ORM deferred eager collection flush failed: %s', $flushError->getMessage()));
            }

            $this->hydrationBatchDepth--;
            $this->deferredPostLoad = [];

            throw $error;
        }

        try {
            $this->entityManager->flushDeferredEagerCollections();
        } catch (Throwable $error) {
            $this->hydrationBatchDepth--;
            $this->deferredPostLoad = [];

            throw $error;
        }

        $this->hydrationBatchDepth--;
        $this->dispatchDeferredPostLoad();

        return $result;
    }

    public function queuePostLoad(object $entity): void
    {
        if ($this->hydrationBatchDepth === 0) {
            $this->entityManager->getEventManager()->dispatch(EventManager::POST_LOAD, $entity, $this->entityManager);

            return;
        }

        $this->deferredPostLoad[] = $entity;
    }

    private function dispatchDeferredPostLoad(): void
    {
        $entities = $this->deferredPostLoad;
        $this->deferredPostLoad = [];

        foreach ($entities as $entity) {
            $this->entityManager->getEventManager()->dispatch(EventManager::POST_LOAD, $entity, $this->entityManager);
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
            $identityKey ??= $this->entityManager->buildIdentityKey($metadata, $identifierValues);
            $existing = $this->entityManager->getUnitOfWork()->findByIdentityKey($identityKey);

            if ($existing !== null) {
                return $existing;
            }
        } else {
            $identityKey = null;
        }

        $entity = ReflectionHelper::instantiate($metadata->className);
        $snapshot = $this->hydrateScalarProperties($entity, $metadata, $row, true, []);
        $snapshot = $this->appendAssociationSnapshots($metadata, $row, $snapshot);
        $this->entityManager->getUnitOfWork()->registerManagedWithIdentity($entity, $metadata, $snapshot, $identityKey);
        $this->entityManager->hydrateAssociations($entity, $metadata, $row);
        $this->queuePostLoad($entity);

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
        $plan = $this->scalarPlans[$metadata] ?? $this->buildScalarPlan($metadata);

        foreach ($plan['columns'] as $property) {
            if (!array_key_exists($property['column'], $row)) {
                if ($buildSnapshot) {
                    $snapshot[$property['property']] = null;
                }

                continue;
            }

            $raw = $row[$property['column']];
            $value = TypeConverter::hydrateValue($raw, $property['type'], $property['enumClass']);
            ReflectionHelper::write($entity, $property['property'], $value);

            if ($buildSnapshot) {
                $snapshot[$property['property']] = $raw === null
                    ? null
                    : TypeConverter::toDatabase($value, $property['type']);
            }
        }

        foreach ($plan['embeddedRoots'] as $root) {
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
     * @return array{columns: list<array{property: string, column: string, type: string, enumClass: ?string}>, embeddedRoots: list<string>}
     */
    private function buildScalarPlan(ClassMetadata $metadata): array
    {
        $columns = [];
        $embeddedRoots = [];

        foreach ($metadata->properties as $property) {
            $dot = strpos($property->propertyName, '.');

            if ($dot !== false) {
                $embeddedRoots[substr($property->propertyName, 0, $dot)] = true;
                continue;
            }

            $columns[] = [
                'property' => $property->propertyName,
                'column' => $property->columnName,
                'type' => $property->type,
                'enumClass' => $property->enumClass,
            ];
        }

        $plan = [
            'columns' => $columns,
            'embeddedRoots' => array_keys($embeddedRoots),
        ];
        $this->scalarPlans[$metadata] = $plan;

        return $plan;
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

                $value = TypeConverter::hydrateValue($raw, $property->type, $property->enumClass);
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

            $hydrated = TypeConverter::hydrateValue($raw, $property->type, $property->enumClass);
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

        $targetMetadata = $this->entityManager->getClassMetadata($association->targetEntity);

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
        $targetMetadata = $this->entityManager->getClassMetadata($association->targetEntity);

        if (count($targetMetadata->idProperties) !== 1) {
            throw new OrmException(
                "Association '{$association->propertyName}' with composite target identifier is not supported",
            );
        }

        return $targetMetadata->properties[$targetMetadata->idProperties[0]]->type;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function rowIdentifierValues(ClassMetadata $metadata, array $row): array
    {
        $values = [];

        foreach ($metadata->idProperties as $property) {
            $column = $metadata->properties[$property]->columnName;

            if (!array_key_exists($column, $row)) {
                return [];
            }

            $propertyMetadata = $metadata->properties[$property];
            $values[$property] = TypeConverter::hydrateValue(
                $row[$column],
                $propertyMetadata->type,
                $propertyMetadata->enumClass,
            );
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function hydrateInto(object $entity, ClassMetadata $metadata, array $row): void
    {
        $this->withHydrationBatch(function () use ($entity, $metadata, $row): void {
            $this->hydrateScalarProperties($entity, $metadata, $row, false, []);
            $this->entityManager->hydrateAssociations($entity, $metadata, $row);
        });
    }
}
