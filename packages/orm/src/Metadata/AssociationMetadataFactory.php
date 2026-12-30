<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata;

use ReflectionAttribute;
use ReflectionProperty;
use Renesans\Orm\Attribute\ManyToMany;
use Renesans\Orm\Attribute\ManyToOne;
use Renesans\Orm\Attribute\OneToMany;
use Renesans\Orm\Attribute\OneToOne;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Internal\AssociationUtils;

/**
 * Builds and validates association metadata from attributes and XML mappings.
 *
 * @internal
 */
final class AssociationMetadataFactory
{
    private readonly MetadataReflection $reflection;

    public function __construct(MetadataReflection $reflection)
    {
        $this->reflection = $reflection;
    }

    /**
     * @param ReflectionAttribute<object> $attributeMetadata
     */
    public function buildAssociation(
        string $ownerClass,
        string $propertyName,
        ReflectionAttribute $attributeMetadata,
        string $ownerTable,
    ): AssociationMetadata {
        $attribute = $this->reflection->instantiateAttribute($attributeMetadata, "{$ownerClass}::{$propertyName}");

        if ($attribute instanceof ManyToOne) {
            return new AssociationMetadata(
                propertyName: $propertyName,
                type: AssociationMetadata::MANY_TO_ONE,
                targetEntity: ltrim($attribute->targetEntity, '\\'),
                nullable: $attribute->nullable,
                inversedBy: $attribute->inversedBy,
                cascade: $attribute->cascade,
                fetch: $attribute->fetch,
                columnName: MetadataReflection::associationColumn($propertyName),
                owning: true,
            );
        }

        if ($attribute instanceof OneToOne) {
            $owning = $attribute->mappedBy === null || $attribute->mappedBy === '';

            return new AssociationMetadata(
                propertyName: $propertyName,
                type: AssociationMetadata::ONE_TO_ONE,
                targetEntity: ltrim($attribute->targetEntity, '\\'),
                nullable: $owning ? true : false,
                mappedBy: $attribute->mappedBy !== '' ? $attribute->mappedBy : null,
                inversedBy: $attribute->inversedBy !== '' ? $attribute->inversedBy : null,
                cascade: $attribute->cascade,
                orphanRemoval: $attribute->orphanRemoval,
                fetch: $attribute->fetch,
                columnName: $owning ? MetadataReflection::associationColumn($propertyName) : null,
                owning: $owning,
            );
        }

        if ($attribute instanceof OneToMany) {
            $orderBy = [];

            foreach ($attribute->orderBy as $field => $direction) {
                if (!is_string($field) || trim($field) === '') {
                    throw new MappingException(
                        "Association '{$ownerClass}::{$propertyName}' has an invalid orderBy field",
                    );
                }

                $upper = strtoupper((string) $direction);

                if ($upper !== 'ASC' && $upper !== 'DESC') {
                    throw new MappingException(
                        "Association '{$ownerClass}::{$propertyName}' has an invalid orderBy direction",
                    );
                }

                $orderBy[$field] = $upper;
            }

            return new AssociationMetadata(
                propertyName: $propertyName,
                type: AssociationMetadata::ONE_TO_MANY,
                targetEntity: ltrim($attribute->targetEntity, '\\'),
                nullable: true,
                mappedBy: $attribute->mappedBy,
                cascade: $attribute->cascade,
                orphanRemoval: $attribute->orphanRemoval,
                fetch: $attribute->fetch,
                orderBy: $orderBy,
                owning: false,
            );
        }

        if ($attribute instanceof ManyToMany) {
            $owning = $attribute->mappedBy === null || $attribute->mappedBy === '';
            $targetClass = ltrim($attribute->targetEntity, '\\');
            $targetTable = $this->reflection->tableForClass($targetClass);
            $orderBy = $this->normalizeOrderBy($ownerClass, $propertyName, $attribute->orderBy);

            if ($owning) {
                $joinTable = $attribute->joinTable ?? ($ownerTable . '_' . $targetTable);
                $joinColumns = MetadataReflection::normalizeJoinColumns($attribute->joinColumns, $ownerTable . '_id');
                $inverseJoinColumns = MetadataReflection::normalizeJoinColumns($attribute->inverseJoinColumns, $targetTable . '_id');

                return new AssociationMetadata(
                    propertyName: $propertyName,
                    type: AssociationMetadata::MANY_TO_MANY,
                    targetEntity: $targetClass,
                    nullable: true,
                    inversedBy: $attribute->inversedBy,
                    cascade: $attribute->cascade,
                    fetch: $attribute->fetch,
                    joinTable: $joinTable,
                    joinColumns: $joinColumns,
                    inverseJoinColumns: $inverseJoinColumns,
                    orderBy: $orderBy,
                    owning: true,
                );
            }

            $mappedBy = $attribute->mappedBy;
            $resolved = $this->resolveOwningManyToMany(
                $ownerClass,
                $propertyName,
                $targetClass,
                $mappedBy,
                $ownerTable,
            );

            return new AssociationMetadata(
                propertyName: $propertyName,
                type: AssociationMetadata::MANY_TO_MANY,
                targetEntity: $targetClass,
                nullable: true,
                mappedBy: $mappedBy,
                cascade: $attribute->cascade,
                fetch: $attribute->fetch,
                joinTable: $resolved['joinTable'],
                joinColumns: $resolved['joinColumns'],
                inverseJoinColumns: $resolved['inverseJoinColumns'],
                orderBy: $orderBy,
                owning: false,
            );
        }

        throw new MappingException("Unsupported association attribute on '{$ownerClass}::{$propertyName}'");
    }

    /**
     * @param array<array-key, mixed> $orderBy
     * @return array<string, string>
     */
    private function normalizeOrderBy(string $ownerClass, string $propertyName, array $orderBy): array
    {
        $normalized = [];

        foreach ($orderBy as $field => $direction) {
            if (!is_string($field) || trim($field) === '') {
                throw new MappingException(
                    "Association '{$ownerClass}::{$propertyName}' has an invalid orderBy field",
                );
            }

            $upper = strtoupper((string) $direction);

            if ($upper !== 'ASC' && $upper !== 'DESC') {
                throw new MappingException(
                    "Association '{$ownerClass}::{$propertyName}' has an invalid orderBy direction",
                );
            }

            $normalized[$field] = $upper;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $item
     */
    public function buildAssociationFromXml(
        string $ownerClass,
        string $propertyName,
        array $item,
        string $ownerTable,
    ): AssociationMetadata {
        $type = (string) $item['type'];
        $targetEntity = ltrim((string) $item['targetEntity'], '\\');
        $mappedBy = is_string($item['mappedBy']) && $item['mappedBy'] !== '' ? $item['mappedBy'] : null;
        $inversedBy = is_string($item['inversedBy']) && $item['inversedBy'] !== '' ? $item['inversedBy'] : null;
        $cascade = array_values(is_array($item['cascade']) ? $item['cascade'] : []);
        AssociationUtils::validateCascade($cascade);
        $fetch = (string) $item['fetch'];
        AssociationUtils::validateFetch($fetch);
        $orphanRemoval = (bool) $item['orphanRemoval'];
        $nullable = $item['nullable'];
        $column = is_string($item['column']) && trim($item['column']) !== '' ? trim($item['column']) : null;
        $joinTable = is_string($item['joinTable']) && trim($item['joinTable']) !== '' ? trim($item['joinTable']) : null;
        $joinColumns = array_values(is_array($item['joinColumns']) ? $item['joinColumns'] : []);
        $inverseJoinColumns = array_values(is_array($item['inverseJoinColumns']) ? $item['inverseJoinColumns'] : []);
        $orderBy = is_array($item['orderBy']) ? $item['orderBy'] : [];

        if (trim($targetEntity) === '') {
            throw new MappingException("Association '{$ownerClass}::{$propertyName}' has an empty target entity");
        }

        if ($type === AssociationMetadata::MANY_TO_ONE) {
            return new AssociationMetadata(
                propertyName: $propertyName,
                type: AssociationMetadata::MANY_TO_ONE,
                targetEntity: $targetEntity,
                nullable: is_bool($nullable) ? $nullable : false,
                inversedBy: $inversedBy,
                cascade: $cascade,
                fetch: $fetch,
                columnName: $column ?? MetadataReflection::associationColumn($propertyName),
                owning: true,
            );
        }

        if ($type === AssociationMetadata::ONE_TO_ONE) {
            $owning = $mappedBy === null;

            return new AssociationMetadata(
                propertyName: $propertyName,
                type: AssociationMetadata::ONE_TO_ONE,
                targetEntity: $targetEntity,
                nullable: is_bool($nullable) ? $nullable : ($owning ? true : false),
                mappedBy: $mappedBy,
                inversedBy: $inversedBy,
                cascade: $cascade,
                orphanRemoval: $orphanRemoval,
                fetch: $fetch,
                columnName: $owning ? ($column ?? MetadataReflection::associationColumn($propertyName)) : null,
                owning: $owning,
            );
        }

        if ($type === AssociationMetadata::ONE_TO_MANY) {
            if ($mappedBy === null || trim($mappedBy) === '') {
                throw new MappingException(
                    "OneToMany '{$ownerClass}::{$propertyName}' must define a mappedBy association",
                );
            }

            $normalizedOrderBy = [];

            foreach ($orderBy as $field => $direction) {
                if (!is_string($field) || trim($field) === '') {
                    throw new MappingException(
                        "Association '{$ownerClass}::{$propertyName}' has an invalid orderBy field",
                    );
                }

                $upper = strtoupper((string) $direction);

                if ($upper !== 'ASC' && $upper !== 'DESC') {
                    throw new MappingException(
                        "Association '{$ownerClass}::{$propertyName}' has an invalid orderBy direction",
                    );
                }

                $normalizedOrderBy[$field] = $upper;
            }

            return new AssociationMetadata(
                propertyName: $propertyName,
                type: AssociationMetadata::ONE_TO_MANY,
                targetEntity: $targetEntity,
                nullable: is_bool($nullable) ? $nullable : true,
                mappedBy: $mappedBy,
                cascade: $cascade,
                orphanRemoval: $orphanRemoval,
                fetch: $fetch,
                orderBy: $normalizedOrderBy,
                owning: false,
            );
        }

        if ($type === AssociationMetadata::MANY_TO_MANY) {
            $owning = $mappedBy === null;
            $orderBy = $this->normalizeOrderBy($ownerClass, $propertyName, $orderBy);

            if ($owning) {
                $targetTable = $this->reflection->tableForClass($targetEntity);

                return new AssociationMetadata(
                    propertyName: $propertyName,
                    type: AssociationMetadata::MANY_TO_MANY,
                    targetEntity: $targetEntity,
                    nullable: is_bool($nullable) ? $nullable : true,
                    inversedBy: $inversedBy,
                    cascade: $cascade,
                    orphanRemoval: $orphanRemoval,
                    fetch: $fetch,
                    joinTable: $joinTable ?? ($ownerTable . '_' . $targetTable),
                    joinColumns: $joinColumns !== [] ? $joinColumns : [$ownerTable . '_id'],
                    inverseJoinColumns: $inverseJoinColumns !== [] ? $inverseJoinColumns : [$targetTable . '_id'],
                    orderBy: $orderBy,
                    owning: true,
                );
            }

            $resolved = $this->resolveOwningManyToMany(
                $ownerClass,
                $propertyName,
                $targetEntity,
                $mappedBy,
                $ownerTable,
            );

            return new AssociationMetadata(
                propertyName: $propertyName,
                type: AssociationMetadata::MANY_TO_MANY,
                targetEntity: $targetEntity,
                nullable: is_bool($nullable) ? $nullable : true,
                mappedBy: $mappedBy,
                cascade: $cascade,
                orphanRemoval: $orphanRemoval,
                fetch: $fetch,
                joinTable: $resolved['joinTable'],
                joinColumns: $resolved['joinColumns'],
                inverseJoinColumns: $resolved['inverseJoinColumns'],
                orderBy: $orderBy,
                owning: false,
            );
        }

        throw new MappingException("Unsupported association type '{$type}' on '{$ownerClass}::{$propertyName}'");
    }

    /**
     * @return array{joinTable: string, joinColumns: list<string>, inverseJoinColumns: list<string>}
     */
    private function resolveOwningManyToMany(
        string $ownerClass,
        string $propertyName,
        string $targetClass,
        string $mappedBy,
        string $ownerTable,
    ): array {
        $targetNormalized = ltrim($targetClass, '\\');
        $targetReflection = $this->reflection->reflectClass($targetNormalized);
        $targetName = $targetReflection->getName();
        $owningProperty = $this->reflection->findTargetProperty($targetName, $mappedBy);

        if ($owningProperty === null) {
            throw new MappingException(
                "ManyToMany '{$ownerClass}::{$propertyName}' mappedBy references missing property '{$targetNormalized}::{$mappedBy}'",
            );
        }

        $owningTable = $this->reflection->tableForClass($targetName);
        $inverseTable = $ownerTable;

        if ($this->reflection->getXmlLoader() !== null && $this->reflection->getXmlLoader()->has($targetName)) {
            $raw = $this->reflection->getXmlLoader()->getRaw($targetName);
            $owning = null;

            foreach ($raw['associations'] ?? [] as $association) {
                if (
                    ($association['field'] ?? null) === $mappedBy
                    && ($association['type'] ?? null) === AssociationMetadata::MANY_TO_MANY
                ) {
                    $owning = $association;
                    break;
                }
            }

            if ($owning === null) {
                throw new MappingException(
                    "ManyToMany '{$ownerClass}::{$propertyName}' mappedBy '{$targetNormalized}::{$mappedBy}' is not a ManyToMany association",
                );
            }

            $joinTable = is_string($owning['joinTable'] ?? null) && trim($owning['joinTable']) !== ''
                ? trim($owning['joinTable'])
                : ($owningTable . '_' . $inverseTable);
            $joinColumns = is_array($owning['joinColumns'] ?? null) && $owning['joinColumns'] !== []
                ? array_values($owning['joinColumns'])
                : [$owningTable . '_id'];
            $inverseJoinColumns = is_array($owning['inverseJoinColumns'] ?? null) && $owning['inverseJoinColumns'] !== []
                ? array_values($owning['inverseJoinColumns'])
                : [$inverseTable . '_id'];

            return [
                'joinTable' => $joinTable,
                'joinColumns' => $joinColumns,
                'inverseJoinColumns' => $inverseJoinColumns,
            ];
        }

        $owningAttribute = $this->reflection->findAttribute($owningProperty->getAttributes(), ManyToMany::class);

        if ($owningAttribute === null) {
            throw new MappingException(
                "ManyToMany '{$ownerClass}::{$propertyName}' mappedBy '{$targetNormalized}::{$mappedBy}' is not a ManyToMany association",
            );
        }

        $owningInstance = $this->reflection->instantiateAttribute($owningAttribute, "{$targetNormalized}::{$mappedBy}");

        if (!$owningInstance instanceof ManyToMany) {
            throw new MappingException(
                "ManyToMany '{$ownerClass}::{$propertyName}' mappedBy '{$targetNormalized}::{$mappedBy}' is not a ManyToMany association",
            );
        }

        return [
            'joinTable' => $owningInstance->joinTable ?? ($owningTable . '_' . $inverseTable),
            'joinColumns' => MetadataReflection::normalizeJoinColumns($owningInstance->joinColumns, $owningTable . '_id'),
            'inverseJoinColumns' => MetadataReflection::normalizeJoinColumns($owningInstance->inverseJoinColumns, $inverseTable . '_id'),
        ];
    }

    public function validateAssociation(string $ownerClass, AssociationMetadata $association, string $ownerTable): void
    {
        $targetReflection = $this->reflection->reflectClass($association->targetEntity);
        $targetClass = $targetReflection->getName();

        if (!$this->reflection->isMappedEntity($targetReflection)) {
            throw new MappingException(
                "Association '{$ownerClass}::{$association->propertyName}' targets '{$association->targetEntity}' which is not mapped as an entity",
            );
        }

        if ($association->mappedBy !== null) {
            $property = $this->reflection->findTargetProperty($targetClass, $association->mappedBy);

            if ($property === null) {
                throw new MappingException(
                    "Association '{$ownerClass}::{$association->propertyName}' mappedBy references missing property '{$targetClass}::{$association->mappedBy}'",
                );
            }

            $expected = match ($association->type) {
                AssociationMetadata::ONE_TO_MANY => AssociationMetadata::MANY_TO_ONE,
                AssociationMetadata::ONE_TO_ONE => AssociationMetadata::ONE_TO_ONE,
                AssociationMetadata::MANY_TO_MANY => AssociationMetadata::MANY_TO_MANY,
                default => null,
            };
            $descriptor = $expected !== null ? $this->reflection->resolveAssociationDescriptor($targetClass, $association->mappedBy) : null;

            if ($descriptor === null || $descriptor['type'] !== $expected) {
                throw new MappingException(
                    "Association '{$ownerClass}::{$association->propertyName}' mappedBy '{$targetClass}::{$association->mappedBy}' does not reference a compatible association",
                );
            }

            $targetEntity = ltrim($descriptor['targetEntity'], '\\');

            if (strcasecmp($targetEntity, $ownerClass) !== 0) {
                throw new MappingException(
                    "Association '{$ownerClass}::{$association->propertyName}' mappedBy '{$targetClass}::{$association->mappedBy}' targets '{$targetEntity}' instead of '{$ownerClass}'",
                );
            }
        }

        if ($association->inversedBy !== null) {
            $property = $this->reflection->findTargetProperty($targetClass, $association->inversedBy);

            if ($property === null) {
                throw new MappingException(
                    "Association '{$ownerClass}::{$association->propertyName}' inversedBy references missing property '{$targetClass}::{$association->inversedBy}'",
                );
            }

            $expected = match ($association->type) {
                AssociationMetadata::ONE_TO_ONE => AssociationMetadata::ONE_TO_ONE,
                AssociationMetadata::MANY_TO_ONE => AssociationMetadata::ONE_TO_MANY,
                AssociationMetadata::MANY_TO_MANY => AssociationMetadata::MANY_TO_MANY,
                default => null,
            };
            $descriptor = $expected !== null ? $this->reflection->resolveAssociationDescriptor($targetClass, $association->inversedBy) : null;

            if ($descriptor === null || $descriptor['type'] !== $expected) {
                throw new MappingException(
                    "Association '{$ownerClass}::{$association->propertyName}' inversedBy '{$targetClass}::{$association->inversedBy}' does not reference a compatible association",
                );
            }

            $targetEntity = ltrim($descriptor['targetEntity'], '\\');

            if (strcasecmp($targetEntity, $ownerClass) !== 0) {
                throw new MappingException(
                    "Association '{$ownerClass}::{$association->propertyName}' inversedBy '{$targetClass}::{$association->inversedBy}' targets '{$targetEntity}' instead of '{$ownerClass}'",
                );
            }
        }
    }
}
