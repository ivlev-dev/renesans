<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use DateTimeInterface;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;

/**
 * Shared identifier and association batch key helpers.
 *
 * @internal
 */
final class AssociationKey
{
    public static function collectionGroupKey(ClassMetadata $metadata, AssociationMetadata $association): string
    {
        return $metadata->className . '::' . $association->propertyName;
    }

    public static function collectionOwnerKey(EntityManager $entityManager, ClassMetadata $metadata, object $owner): string
    {
        $values = $entityManager->getIdentifierValues($metadata, $owner);

        if ($values !== [] && !in_array(null, $values, true)) {
            return $entityManager->buildIdentityKey($metadata, $values);
        }

        return 'object:' . spl_object_id($owner);
    }

    public static function singleIdentifierParameter(EntityManager $entityManager, ClassMetadata $metadata, object $entity): mixed
    {
        $values = $entityManager->getIdentifierValues($metadata, $entity);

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

    public static function associationParameterKey(mixed $value): string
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

    public static function inverseJoinPrefix(string $propertyName): string
    {
        return '__renesans_join_' . (preg_replace('/[^A-Za-z0-9_]/', '_', $propertyName) ?? $propertyName) . '__';
    }
}
