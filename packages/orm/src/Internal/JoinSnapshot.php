<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\Collection\Collection;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;

/**
 * Computes and compares ManyToMany join-table snapshots.
 *
 * @internal
 */
final class JoinSnapshot
{
    private readonly UnitOfWorkState $state;

    private readonly EntityManager $entityManager;

    public function __construct(UnitOfWorkState $state, EntityManager $entityManager)
    {
        $this->state = $state;
        $this->entityManager = $entityManager;
    }

    public function joinIdentifierValue(ClassMetadata $metadata, object $entity): mixed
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

    public function elementJoinValue(string $targetClass, object $target): mixed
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

    public function joinTargetValue(AssociationMetadata $association, object $target): mixed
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

    public function snapshotKey(mixed $value, ?object $element = null): string
    {
        if ($value === null) {
            return 'new:' . ($element === null ? '0' : (string) spl_object_id($element));
        }

        return is_scalar($value) ? (string) $value : serialize($value);
    }

    /**
     * @return array<string, mixed>
     */
    public function currentJoinSnapshot(AssociationMetadata $association, Collection $collection): array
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
    public function storeJoinSnapshots(object $owner, array $snapshots): void
    {
        if ($snapshots === []) {
            unset($this->state->m2mSnapshots[$owner]);

            return;
        }

        $this->state->m2mSnapshots[$owner] = $snapshots;
    }

    /**
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    public function snapshotsMatch(array $left, array $right): bool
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
}
