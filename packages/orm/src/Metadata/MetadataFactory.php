<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata;

use ReflectionAttribute;
use ReflectionClass;
use ReflectionProperty;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Embedded;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\Attribute\ManyToMany;
use Renesans\Orm\Attribute\ManyToOne;
use Renesans\Orm\Attribute\OneToMany;
use Renesans\Orm\Attribute\OneToOne;
use Renesans\Orm\Attribute\Version;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Internal\AssociationUtils;
use Renesans\Orm\Metadata\Xml\XmlMappingLoader;
use Renesans\Reflection\ReflectionCache;
use Throwable;

final class MetadataFactory
{
    private const PROXY_NAMESPACE = 'Renesans\\Orm\\Proxy\\';

    private ?XmlMappingLoader $xmlLoader;

    /** @var array<string, ClassMetadata> */
    private array $metadata = [];

    /** @var array<string, array<string, ReflectionProperty>> */
    private array $declaredProperties = [];

    /** @var array<string, ClassMetadata> */
    private static array $sharedMetadata = [];

    public function __construct(?ReflectionCache $reflection = null, ?XmlMappingLoader $xmlLoader = null)
    {
        unset($reflection);
        $this->xmlLoader = $xmlLoader;
    }

    public function getXmlLoader(): ?XmlMappingLoader
    {
        return $this->xmlLoader;
    }

    public function setXmlLoader(?XmlMappingLoader $xmlLoader): void
    {
        $this->xmlLoader = $xmlLoader;
        $this->clearCache();
    }

    public function getMetadata(string $class): ClassMetadata
    {
        $normalized = ltrim($class, '\\');

        if ($normalized === '') {
            throw new MappingException('Entity class name must not be empty');
        }

        $key = strtolower($normalized);

        if (isset($this->metadata[$key])) {
            return $this->metadata[$key];
        }

        if ($this->xmlLoader === null && isset(self::$sharedMetadata[$key])) {
            return $this->metadata[$key] = self::$sharedMetadata[$key];
        }

        $reflection = $this->reflectClass($normalized);

        if ($this->xmlLoader !== null && $this->xmlLoader->has($normalized)) {
            $metadata = $this->buildMetadataFromXml($reflection, $this->xmlLoader->getRaw($normalized));
            $this->metadata[$key] = $metadata;

            return $metadata;
        }

        if (!$this->hasEntityAttribute($reflection)) {
            if (str_starts_with($reflection->getName(), self::PROXY_NAMESPACE)) {
                $parent = $reflection->getParentClass();

                if ($parent !== false) {
                    return $this->getMetadata($parent->getName());
                }
            }

            throw new MappingException("Class '{$normalized}' is not mapped as an entity: missing #[Entity] attribute");
        }

        $entityAttribute = $this->instantiateAttribute(
            $this->findAttribute($reflection->getAttributes(), Entity::class),
            $normalized,
        );

        if (!$entityAttribute instanceof Entity) {
            throw new MappingException("Class '{$normalized}' has an invalid #[Entity] attribute");
        }

        $tableName = $entityAttribute->table ?? self::tableFromClass($reflection->getName());

        if (trim($tableName) === '') {
            throw new MappingException("Entity '{$reflection->getName()}' has an empty table name");
        }

        $properties = [];
        $associations = [];
        $idProperties = [];
        $versionProperty = null;
        $generatedProperties = [];

        foreach ($this->collectProperties($reflection->getName()) as $propertyName => $propertyReflection) {
            if ($propertyReflection->isStatic()) {
                continue;
            }

            $propertyAttributes = $propertyReflection->getAttributes();
            $columnAttribute = $this->findAttribute($propertyAttributes, Column::class);
            $versionAttribute = $this->findAttribute($propertyAttributes, Version::class);
            $embeddedAttribute = $this->findAttribute($propertyAttributes, Embedded::class);
            $associationAttributes = $this->findAssociationAttributes($propertyAttributes);

            if ($associationAttributes !== []) {
                if (count($associationAttributes) > 1) {
                    throw new MappingException(
                        "Property '{$reflection->getName()}::{$propertyName}' cannot have multiple association attributes",
                    );
                }

                if ($columnAttribute !== null) {
                    throw new MappingException(
                        "Property '{$reflection->getName()}::{$propertyName}' cannot be both a column and an association",
                    );
                }

                if ($versionAttribute !== null) {
                    throw new MappingException(
                        "Version property '{$reflection->getName()}::{$propertyName}' cannot be an association",
                    );
                }

                $associations[$propertyName] = $this->buildAssociation(
                    $reflection->getName(),
                    $propertyName,
                    $associationAttributes[0],
                    $tableName,
                );

                continue;
            }

            if ($columnAttribute === null) {
                if ($embeddedAttribute !== null) {
                    continue;
                }

                if ($versionAttribute !== null) {
                    throw new MappingException(
                        "Version property '{$reflection->getName()}::{$propertyName}' must also have a #[Column] attribute",
                    );
                }

                continue;
            }

            $column = $this->instantiateAttribute($columnAttribute, "{$reflection->getName()}::{$propertyName}");

            if (!$column instanceof Column) {
                throw new MappingException(
                    "Property '{$reflection->getName()}::{$propertyName}' has an invalid #[Column] attribute",
                );
            }

            if ($versionAttribute !== null) {
                if (!in_array($column->type, ['int', 'bigint', 'smallint'], true)) {
                    throw new MappingException(
                        "Version property '{$reflection->getName()}::{$propertyName}' must have an integer column type",
                    );
                }

                if ($versionProperty !== null) {
                    throw new MappingException(
                        "Entity '{$reflection->getName()}' declares multiple version properties",
                    );
                }

                $versionProperty = $propertyName;
            }

            $columnName = $column->name ?? self::toSnake($propertyName);

            if (trim($columnName) === '') {
                throw new MappingException(
                    "Property '{$reflection->getName()}::{$propertyName}' has an empty column name",
                );
            }

            $properties[$propertyName] = new PropertyMetadata(
                propertyName: $propertyName,
                columnName: $columnName,
                type: $column->type,
                primary: $column->primary,
                generated: $column->generated,
                nullable: $column->nullable,
                length: $column->length,
                precision: $column->precision,
                scale: $column->scale,
                default: $column->default,
                isVersion: $versionAttribute !== null,
                unique: $column->unique,
                declaringClass: $propertyReflection->getDeclaringClass()->getName(),
            );

            if ($column->primary) {
                $idProperties[] = $propertyName;
            }

            if ($column->generated) {
                $generatedProperties[] = $propertyName;
            }
        }

        $metadata = $this->finalizeMetadata(
            $reflection->getName(),
            $tableName,
            $properties,
            $associations,
            $idProperties,
            $versionProperty,
            $generatedProperties,
        );

        $this->metadata[$key] = $metadata;

        if ($this->xmlLoader === null) {
            self::$sharedMetadata[$key] = $metadata;
        }

        return $metadata;
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @param array<string, mixed> $raw
     */
    private function buildMetadataFromXml(ReflectionClass $reflection, array $raw): ClassMetadata
    {
        $className = $reflection->getName();
        $declaredProperties = $this->collectProperties($className);
        $tableName = is_string($raw['table'] ?? null) ? trim($raw['table']) : '';

        if ($tableName === '') {
            throw new MappingException("Entity '{$className}' has an empty table name");
        }

        $properties = [];
        $associations = [];
        $idProperties = [];
        $versionProperty = null;
        $generatedProperties = [];

        foreach ($raw['properties'] ?? [] as $item) {
            $propertyName = (string) $item['name'];

            if (!isset($declaredProperties[$propertyName])) {
                throw new MappingException(
                    "Property '{$className}::{$propertyName}' mapped in XML does not exist",
                );
            }

            $propertyReflection = $declaredProperties[$propertyName];

            if ($propertyReflection->isStatic()) {
                throw new MappingException(
                    "Property '{$className}::{$propertyName}' mapped in XML must not be static",
                );
            }

            $isVersion = (bool) $item['isVersion'];

            if ($isVersion) {
                if (!in_array($item['type'], ['int', 'bigint', 'smallint'], true)) {
                    throw new MappingException(
                        "Version property '{$className}::{$propertyName}' must have an integer column type",
                    );
                }

                if ($versionProperty !== null) {
                    throw new MappingException(
                        "Entity '{$className}' declares multiple version properties",
                    );
                }

                $versionProperty = $propertyName;
            }

            $columnName = $item['column'] ?? self::toSnake($propertyName);

            if (!is_string($columnName) || trim($columnName) === '') {
                throw new MappingException(
                    "Property '{$className}::{$propertyName}' has an empty column name",
                );
            }

            $columnName = trim($columnName);
            $column = new Column(
                type: (string) $item['type'],
                name: $columnName,
                primary: (bool) $item['primary'],
                generated: (bool) $item['generated'],
                nullable: (bool) $item['nullable'],
                length: $item['length'] !== null ? (int) $item['length'] : null,
                precision: $item['precision'] !== null ? (int) $item['precision'] : null,
                scale: $item['scale'] !== null ? (int) $item['scale'] : null,
                default: $item['default'],
                unique: (bool) $item['unique'],
            );

            $properties[$propertyName] = new PropertyMetadata(
                propertyName: $propertyName,
                columnName: $columnName,
                type: $column->type,
                primary: $column->primary,
                generated: $column->generated,
                nullable: $column->nullable,
                length: $column->length,
                precision: $column->precision,
                scale: $column->scale,
                default: $column->default,
                isVersion: $isVersion,
                unique: $column->unique,
                declaringClass: $propertyReflection->getDeclaringClass()->getName(),
            );

            if ($column->primary) {
                $idProperties[] = $propertyName;
            }

            if ($column->generated) {
                $generatedProperties[] = $propertyName;
            }
        }

        foreach ($raw['associations'] ?? [] as $item) {
            $propertyName = (string) $item['field'];

            if (!isset($declaredProperties[$propertyName])) {
                throw new MappingException(
                    "Property '{$className}::{$propertyName}' mapped in XML does not exist",
                );
            }

            if ($declaredProperties[$propertyName]->isStatic()) {
                throw new MappingException(
                    "Property '{$className}::{$propertyName}' mapped in XML must not be static",
                );
            }

            $associations[$propertyName] = $this->buildAssociationFromXml($className, $propertyName, $item, $tableName);
        }

        return $this->finalizeMetadata(
            $className,
            $tableName,
            $properties,
            $associations,
            $idProperties,
            $versionProperty,
            $generatedProperties,
        );
    }

    /**
     * @param array<string, mixed> $item
     */
    private function buildAssociationFromXml(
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
                columnName: $column ?? self::associationColumn($propertyName),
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
                columnName: $owning ? ($column ?? self::associationColumn($propertyName)) : null,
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

            if ($owning) {
                $targetTable = $this->tableForClass($targetEntity);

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
     * @param array<string, PropertyMetadata> $properties
     * @param array<string, AssociationMetadata> $associations
     * @param list<string> $idProperties
     * @param list<string> $generatedProperties
     */
    private function finalizeMetadata(
        string $className,
        string $tableName,
        array $properties,
        array $associations,
        array $idProperties,
        ?string $versionProperty,
        array $generatedProperties,
    ): ClassMetadata {
        if ($idProperties === []) {
            throw new MappingException("Entity '{$className}' must define at least one #[Column(primary: true)] identifier");
        }

        if ($generatedProperties !== []) {
            if (count($idProperties) > 1) {
                throw new MappingException("Entity '{$className}' cannot use a generated identifier with a composite primary key");
            }

            if (count($generatedProperties) > 1) {
                throw new MappingException("Entity '{$className}' declares multiple generated identifiers");
            }
        }

        $usedColumns = [];

        foreach ($properties as $property) {
            $lower = strtolower($property->columnName);

            if (isset($usedColumns[$lower])) {
                throw new MappingException(
                    "Entity '{$className}' has duplicate column name '{$property->columnName}'",
                );
            }

            $usedColumns[$lower] = $property->propertyName;
        }

        foreach ($associations as $association) {
            if ($association->columnName !== null) {
                $lower = strtolower($association->columnName);

                if (isset($usedColumns[$lower])) {
                    throw new MappingException(
                        "Entity '{$className}' has duplicate column name '{$association->columnName}'",
                    );
                }

                $usedColumns[$lower] = $association->propertyName;
            }
        }

        foreach ($associations as $association) {
            $this->validateAssociation($className, $association, $tableName);
        }

        return new ClassMetadata(
            className: $className,
            tableName: $tableName,
            properties: $properties,
            associations: $associations,
            idProperties: $idProperties,
            versionProperty: $versionProperty,
        );
    }

    /**
     * @return array<string, ReflectionProperty>
     */
    private function collectProperties(string $class): array
    {
        $cacheKey = strtolower($class);

        if (isset($this->declaredProperties[$cacheKey])) {
            return $this->declaredProperties[$cacheKey];
        }

        $result = [];
        $current = $class;

        while ($current !== null) {
            $reflection = $this->reflectClass($current);

            foreach ($reflection->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() !== $current) {
                    continue;
                }

                $name = $property->getName();

                if (!isset($result[$name])) {
                    $result[$name] = $property;
                }
            }

            $parent = $reflection->getParentClass();
            $current = $parent === false ? null : $parent->getName();
        }

        return $this->declaredProperties[$cacheKey] = $result;
    }

    public function clearCache(): void
    {
        $this->metadata = [];
        $this->declaredProperties = [];
    }

    /**
     * @return list<ClassMetadata>
     */
    public function getAllMetadata(): array
    {
        return array_values($this->metadata);
    }

    /**
     * @param ReflectionAttribute<object> $attributeMetadata
     */
    private function buildAssociation(
        string $ownerClass,
        string $propertyName,
        ReflectionAttribute $attributeMetadata,
        string $ownerTable,
    ): AssociationMetadata {
        $attribute = $this->instantiateAttribute($attributeMetadata, "{$ownerClass}::{$propertyName}");

        if ($attribute instanceof ManyToOne) {
            return new AssociationMetadata(
                propertyName: $propertyName,
                type: AssociationMetadata::MANY_TO_ONE,
                targetEntity: ltrim($attribute->targetEntity, '\\'),
                nullable: $attribute->nullable,
                inversedBy: $attribute->inversedBy,
                cascade: $attribute->cascade,
                fetch: $attribute->fetch,
                columnName: self::associationColumn($propertyName),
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
                columnName: $owning ? self::associationColumn($propertyName) : null,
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
            $targetTable = $this->tableForClass($targetClass);

            if ($owning) {
                $joinTable = $attribute->joinTable ?? ($ownerTable . '_' . $targetTable);
                $joinColumns = self::normalizeJoinColumns($attribute->joinColumns, $ownerTable . '_id');
                $inverseJoinColumns = self::normalizeJoinColumns($attribute->inverseJoinColumns, $targetTable . '_id');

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
                owning: false,
            );
        }

        throw new MappingException("Unsupported association attribute on '{$ownerClass}::{$propertyName}'");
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
        $targetReflection = $this->reflectClass($targetNormalized);
        $targetName = $targetReflection->getName();
        $owningProperty = $this->findTargetProperty($targetName, $mappedBy);

        if ($owningProperty === null) {
            throw new MappingException(
                "ManyToMany '{$ownerClass}::{$propertyName}' mappedBy references missing property '{$targetNormalized}::{$mappedBy}'",
            );
        }

        $owningTable = $this->tableForClass($targetName);
        $inverseTable = $ownerTable;

        if ($this->xmlLoader !== null && $this->xmlLoader->has($targetName)) {
            $raw = $this->xmlLoader->getRaw($targetName);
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

        $owningAttribute = $this->findAttribute($owningProperty->getAttributes(), ManyToMany::class);

        if ($owningAttribute === null) {
            throw new MappingException(
                "ManyToMany '{$ownerClass}::{$propertyName}' mappedBy '{$targetNormalized}::{$mappedBy}' is not a ManyToMany association",
            );
        }

        $owningInstance = $this->instantiateAttribute($owningAttribute, "{$targetNormalized}::{$mappedBy}");

        if (!$owningInstance instanceof ManyToMany) {
            throw new MappingException(
                "ManyToMany '{$ownerClass}::{$propertyName}' mappedBy '{$targetNormalized}::{$mappedBy}' is not a ManyToMany association",
            );
        }

        return [
            'joinTable' => $owningInstance->joinTable ?? ($owningTable . '_' . $inverseTable),
            'joinColumns' => self::normalizeJoinColumns($owningInstance->joinColumns, $owningTable . '_id'),
            'inverseJoinColumns' => self::normalizeJoinColumns($owningInstance->inverseJoinColumns, $inverseTable . '_id'),
        ];
    }

    private function validateAssociation(string $ownerClass, AssociationMetadata $association, string $ownerTable): void
    {
        $targetReflection = $this->reflectClass($association->targetEntity);
        $targetClass = $targetReflection->getName();

        if (!$this->isMappedEntity($targetReflection)) {
            throw new MappingException(
                "Association '{$ownerClass}::{$association->propertyName}' targets '{$association->targetEntity}' which is not mapped as an entity",
            );
        }

        if ($association->mappedBy !== null) {
            $property = $this->findTargetProperty($targetClass, $association->mappedBy);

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
            $descriptor = $expected !== null ? $this->resolveAssociationDescriptor($targetClass, $association->mappedBy) : null;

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
            $property = $this->findTargetProperty($targetClass, $association->inversedBy);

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
            $descriptor = $expected !== null ? $this->resolveAssociationDescriptor($targetClass, $association->inversedBy) : null;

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

    /**
     * @return array{type: string, targetEntity: string}|null
     */
    private function resolveAssociationDescriptor(string $class, string $propertyName): ?array
    {
        $normalized = ltrim($class, '\\');

        if ($this->xmlLoader !== null && $this->xmlLoader->has($normalized)) {
            $raw = $this->xmlLoader->getRaw($normalized);

            foreach ($raw['associations'] ?? [] as $association) {
                if (($association['field'] ?? null) === $propertyName) {
                    return [
                        'type' => (string) $association['type'],
                        'targetEntity' => (string) $association['targetEntity'],
                    ];
                }
            }

            return null;
        }

        $property = $this->findTargetProperty($normalized, $propertyName);

        if ($property === null) {
            return null;
        }

        $attributes = $this->findAssociationAttributes($property->getAttributes());

        if (count($attributes) !== 1) {
            return null;
        }

        $instance = $this->instantiateAttribute($attributes[0], "{$normalized}::{$propertyName}");
        $type = match (true) {
            $instance instanceof OneToOne => AssociationMetadata::ONE_TO_ONE,
            $instance instanceof ManyToOne => AssociationMetadata::MANY_TO_ONE,
            $instance instanceof OneToMany => AssociationMetadata::ONE_TO_MANY,
            $instance instanceof ManyToMany => AssociationMetadata::MANY_TO_MANY,
            default => null,
        };

        if ($type === null || !property_exists($instance, 'targetEntity')) {
            return null;
        }

        return [
            'type' => $type,
            'targetEntity' => ltrim((string) $instance->targetEntity, '\\'),
        ];
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    private function isMappedEntity(ReflectionClass $reflection): bool
    {
        if ($this->hasEntityAttribute($reflection)) {
            return true;
        }

        return $this->xmlLoader !== null && $this->xmlLoader->has($reflection->getName());
    }

    private function findTargetProperty(string $targetClass, string $propertyName): ?ReflectionProperty
    {
        $properties = $this->collectProperties($targetClass);

        return $properties[$propertyName] ?? null;
    }

    /**
     * @return ReflectionClass<object>
     */
    private function reflectClass(string $class): ReflectionClass
    {
        if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
            throw new MappingException("Class '{$class}' not found");
        }

        return new ReflectionClass($class);
    }

    private function tableForClass(string $class): string
    {
        $normalized = ltrim($class, '\\');

        if ($this->xmlLoader !== null && $this->xmlLoader->has($normalized)) {
            $raw = $this->xmlLoader->getRaw($normalized);
            $table = $raw['table'] ?? null;

            if (is_string($table) && trim($table) !== '') {
                return trim($table);
            }

            $reflection = $this->reflectClass($normalized);

            return self::tableFromClass($reflection->getName());
        }

        $reflection = $this->reflectClass($class);
        $attribute = $this->findAttribute($reflection->getAttributes(), Entity::class);

        if ($attribute !== null) {
            $instance = $this->instantiateAttribute($attribute, $reflection->getName());

            if ($instance instanceof Entity && $instance->table !== null) {
                return $instance->table;
            }
        }

        return self::tableFromClass($reflection->getName());
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    private function hasEntityAttribute(ReflectionClass $reflection): bool
    {
        return $this->findAttribute($reflection->getAttributes(), Entity::class) !== null;
    }

    /**
     * @param list<ReflectionAttribute<object>> $attributes
     * @return ReflectionAttribute<object>|null
     */
    private function findAttribute(array $attributes, string $name): ?ReflectionAttribute
    {
        $normalized = ltrim($name, '\\');

        foreach ($attributes as $attribute) {
            if (strcasecmp(ltrim($attribute->getName(), '\\'), $normalized) === 0) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * @param list<ReflectionAttribute<object>> $attributes
     * @return list<ReflectionAttribute<object>>
     */
    private function findAssociationAttributes(array $attributes): array
    {
        $result = [];

        foreach ($attributes as $attribute) {
            $name = ltrim($attribute->getName(), '\\');

            if (
                strcasecmp($name, OneToOne::class) === 0
                || strcasecmp($name, ManyToOne::class) === 0
                || strcasecmp($name, OneToMany::class) === 0
                || strcasecmp($name, ManyToMany::class) === 0
            ) {
                $result[] = $attribute;
            }
        }

        return $result;
    }

    /**
     * @param ReflectionAttribute<object>|null $attribute
     */
    private function instantiateAttribute(?ReflectionAttribute $attribute, string $context): object
    {
        if ($attribute === null) {
            throw new MappingException("Required attribute missing on {$context}");
        }

        try {
            return $attribute->newInstance();
        } catch (MappingException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new MappingException("Failed to instantiate attribute on {$context}: {$error->getMessage()}", 0, $error);
        }
    }

    /**
     * @param array<int|string, mixed> $columns
     * @return list<string>
     */
    private static function normalizeJoinColumns(array $columns, string $default): array
    {
        if ($columns === []) {
            return [$default];
        }

        if (isset($columns['name']) && is_string($columns['name']) && $columns['name'] !== '') {
            return [$columns['name']];
        }

        $result = [];

        foreach ($columns as $key => $value) {
            if (is_string($value) && trim($value) !== '') {
                $result[] = $value;
            } elseif (is_string($key) && trim($key) !== '' && !is_bool($value)) {
                $result[] = $key;
            }
        }

        if ($result === []) {
            throw new MappingException('ManyToMany join columns must contain at least one column name');
        }

        return $result;
    }

    private static function tableFromClass(string $class): string
    {
        $position = strrpos($class, '\\');
        $short = $position === false ? $class : substr($class, $position + 1);

        return self::toSnake($short);
    }

    private static function toSnake(string $name): string
    {
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $name);

        return strtolower($snake ?? $name);
    }

    private static function associationColumn(string $property): string
    {
        return self::toSnake($property) . '_id';
    }
}
