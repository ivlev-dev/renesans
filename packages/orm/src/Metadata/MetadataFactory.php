<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata;

use BackedEnum;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Attribute\Embedded;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\Attribute\SoftDelete;
use Renesans\Orm\Attribute\Version;
use Renesans\Orm\EntityRepositoryInterface;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Internal\AssociationUtils;
use Renesans\Orm\Metadata\Xml\XmlMappingLoader;
use Renesans\Reflection\ReflectionCache;

final class MetadataFactory
{
    private const PROXY_NAMESPACE = 'Renesans\\Orm\\Proxy\\';

    private readonly MetadataReflection $reflection;

    private readonly AssociationMetadataFactory $associationFactory;

    /** @var array<string, ClassMetadata> */
    private array $metadata = [];

    private const int SHARED_CACHE_LIMIT = 1024;

    /** @var array<string, ClassMetadata> */
    private static array $sharedMetadata = [];

    public function __construct(?ReflectionCache $reflection = null, ?XmlMappingLoader $xmlLoader = null)
    {
        unset($reflection);
        $this->reflection = new MetadataReflection($xmlLoader);
        $this->associationFactory = new AssociationMetadataFactory($this->reflection);
    }

    public function getXmlLoader(): ?XmlMappingLoader
    {
        return $this->reflection->getXmlLoader();
    }

    public function setXmlLoader(?XmlMappingLoader $xmlLoader): void
    {
        $this->reflection->setXmlLoader($xmlLoader);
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

        if ($this->reflection->getXmlLoader() === null && isset(self::$sharedMetadata[$key])) {
            return $this->metadata[$key] = self::$sharedMetadata[$key];
        }

        $reflection = $this->reflection->reflectClass($normalized);

        if ($this->reflection->getXmlLoader() !== null && $this->reflection->getXmlLoader()->has($normalized)) {
            $metadata = $this->buildMetadataFromXml($reflection, $this->reflection->getXmlLoader()->getRaw($normalized));
            $this->metadata[$key] = $metadata;

            return $metadata;
        }

        if (!$this->reflection->hasEntityAttribute($reflection)) {
            if (str_starts_with($reflection->getName(), self::PROXY_NAMESPACE)) {
                $parent = $reflection->getParentClass();

                if ($parent !== false) {
                    return $this->getMetadata($parent->getName());
                }
            }

            throw new MappingException("Class '{$normalized}' is not mapped as an entity: missing #[Entity] attribute");
        }

        [$tableName, $repositoryClass] = $this->resolveEntityConfiguration($reflection, $normalized);
        $metadata = $this->buildAttributeMetadata($reflection, $tableName, $repositoryClass);
        $this->metadata[$key] = $metadata;

        if ($this->reflection->getXmlLoader() === null) {
            if (count(self::$sharedMetadata) >= self::SHARED_CACHE_LIMIT) {
                unset(self::$sharedMetadata[array_key_first(self::$sharedMetadata)]);
            }
            self::$sharedMetadata[$key] = $metadata;
        }

        return $metadata;
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @return array{string, ?string}
     */
    private function resolveEntityConfiguration(ReflectionClass $reflection, string $normalized): array
    {
        $entityAttribute = $this->reflection->instantiateAttribute(
            $this->reflection->findAttribute($reflection->getAttributes(), Entity::class),
            $normalized,
        );

        if (!$entityAttribute instanceof Entity) {
            throw new MappingException("Class '{$normalized}' has an invalid #[Entity] attribute");
        }

        $tableName = $entityAttribute->table ?? MetadataReflection::tableFromClass($reflection->getName());

        if (trim($tableName) === '') {
            throw new MappingException("Entity '{$reflection->getName()}' has an empty table name");
        }

        $repositoryClass = $entityAttribute->repositoryClass !== null
            ? ltrim(trim($entityAttribute->repositoryClass), '\\')
            : null;

        if ($repositoryClass !== null) {
            if (!class_exists($repositoryClass)) {
                throw new MappingException(
                    "Entity '{$reflection->getName()}' references unknown repository class '{$repositoryClass}'",
                );
            }

            if (!is_subclass_of($repositoryClass, EntityRepositoryInterface::class)) {
                throw new MappingException(
                    "Repository class '{$repositoryClass}' for entity '{$reflection->getName()}' must implement "
                    . EntityRepositoryInterface::class,
                );
            }
        }

        return [$tableName, $repositoryClass];
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    private function buildAttributeMetadata(
        ReflectionClass $reflection,
        string $tableName,
        ?string $repositoryClass,
    ): ClassMetadata {
        $properties = [];
        $associations = [];
        $idProperties = [];
        $versionProperty = null;
        $generatedProperties = [];
        $softDeleteProperty = null;

        foreach ($this->reflection->collectProperties($reflection->getName()) as $propertyName => $propertyReflection) {
            if ($propertyReflection->isStatic()) {
                continue;
            }

            $propertyAttributes = $propertyReflection->getAttributes();
            $columnAttribute = $this->reflection->findAttribute($propertyAttributes, Column::class);
            $versionAttribute = $this->reflection->findAttribute($propertyAttributes, Version::class);
            $embeddedAttribute = $this->reflection->findAttribute($propertyAttributes, Embedded::class);
            $softDeleteAttribute = $this->reflection->findAttribute($propertyAttributes, SoftDelete::class);
            $associationAttributes = $this->reflection->findAssociationAttributes($propertyAttributes);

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

                if ($embeddedAttribute !== null) {
                    throw new MappingException(
                        "Property '{$reflection->getName()}::{$propertyName}' cannot be both an embedded and an association",
                    );
                }

                if ($versionAttribute !== null) {
                    throw new MappingException(
                        "Version property '{$reflection->getName()}::{$propertyName}' cannot be an association",
                    );
                }

                if ($softDeleteAttribute !== null) {
                    throw new MappingException(
                        "Soft-delete property '{$reflection->getName()}::{$propertyName}' cannot be an association",
                    );
                }

                $associations[$propertyName] = $this->associationFactory->buildAssociation(
                    $reflection->getName(),
                    $propertyName,
                    $associationAttributes[0],
                    $tableName,
                );

                continue;
            }

            if ($embeddedAttribute !== null) {
                if ($columnAttribute !== null) {
                    throw new MappingException(
                        "Property '{$reflection->getName()}::{$propertyName}' cannot be both a column and an embedded",
                    );
                }

                if ($versionAttribute !== null) {
                    throw new MappingException(
                        "Version property '{$reflection->getName()}::{$propertyName}' cannot be an embedded",
                    );
                }

                if ($softDeleteAttribute !== null) {
                    throw new MappingException(
                        "Soft-delete property '{$reflection->getName()}::{$propertyName}' cannot be an embedded",
                    );
                }

                $embedded = $this->reflection->instantiateAttribute($embeddedAttribute, "{$reflection->getName()}::{$propertyName}");

                if (!$embedded instanceof Embedded) {
                    throw new MappingException(
                        "Property '{$reflection->getName()}::{$propertyName}' has an invalid #[Embedded] attribute",
                    );
                }

                $prefix = $embedded->prefix ?? MetadataReflection::toSnake($propertyName);
                $this->mapEmbeddedProperty(
                    $reflection->getName(),
                    $propertyName,
                    $propertyReflection,
                    $prefix,
                    $properties,
                    false,
                );

                continue;
            }

            if ($columnAttribute === null) {
                if ($versionAttribute !== null) {
                    throw new MappingException(
                        "Version property '{$reflection->getName()}::{$propertyName}' must also have a #[Column] attribute",
                    );
                }

                if ($softDeleteAttribute !== null) {
                    throw new MappingException(
                        "Soft-delete property '{$reflection->getName()}::{$propertyName}' must also have a #[Column] attribute",
                    );
                }

                continue;
            }

            $properties[$propertyName] = $this->buildColumnProperty(
                $reflection->getName(),
                $propertyName,
                $propertyReflection,
                $columnAttribute,
                $versionAttribute,
                $softDeleteAttribute,
                $versionProperty,
                $softDeleteProperty,
                $idProperties,
                $generatedProperties,
            );
        }

        return $this->finalizeMetadata(
            $reflection->getName(),
            $tableName,
            $properties,
            $associations,
            $idProperties,
            $versionProperty,
            $generatedProperties,
            $repositoryClass,
            $softDeleteProperty,
        );
    }

    /**
     * @param ReflectionAttribute<object> $columnAttribute
     * @param ReflectionAttribute<object>|null $versionAttribute
     * @param ReflectionAttribute<object>|null $softDeleteAttribute
     * @param list<string> $idProperties
     * @param list<string> $generatedProperties
     */
    private function buildColumnProperty(
        string $className,
        string $propertyName,
        ReflectionProperty $propertyReflection,
        ReflectionAttribute $columnAttribute,
        ?ReflectionAttribute $versionAttribute,
        ?ReflectionAttribute $softDeleteAttribute,
        ?string &$versionProperty,
        ?string &$softDeleteProperty,
        array &$idProperties,
        array &$generatedProperties,
    ): PropertyMetadata {
        $column = $this->reflection->instantiateAttribute($columnAttribute, "{$className}::{$propertyName}");

        if (!$column instanceof Column) {
            throw new MappingException(
                "Property '{$className}::{$propertyName}' has an invalid #[Column] attribute",
            );
        }

        if ($versionAttribute !== null) {
            if (!in_array($column->type, ['int', 'bigint', 'smallint'], true)) {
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

        if ($softDeleteAttribute !== null) {
            if ($versionAttribute !== null) {
                throw new MappingException(
                    "Soft-delete property '{$className}::{$propertyName}' cannot also be a version",
                );
            }

            if (!in_array($column->type, ['datetime', 'date'], true)) {
                throw new MappingException(
                    "Soft-delete property '{$className}::{$propertyName}' must have a datetime or date column type",
                );
            }

            if (!$column->nullable) {
                throw new MappingException(
                    "Soft-delete property '{$className}::{$propertyName}' must be nullable",
                );
            }

            if ($column->primary || $column->generated) {
                throw new MappingException(
                    "Soft-delete property '{$className}::{$propertyName}' cannot be primary or generated",
                );
            }

            if ($softDeleteProperty !== null) {
                throw new MappingException(
                    "Entity '{$className}' declares multiple soft-delete properties",
                );
            }

            $softDeleteProperty = $propertyName;
        }

        $columnName = $column->name ?? MetadataReflection::toSnake($propertyName);

        if (trim($columnName) === '') {
            throw new MappingException(
                "Property '{$className}::{$propertyName}' has an empty column name",
            );
        }

        if ($column->primary) {
            $idProperties[] = $propertyName;
        }

        if ($column->generated) {
            $generatedProperties[] = $propertyName;
        }

        return new PropertyMetadata(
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
            enumClass: $this->resolveBackedEnumClass($propertyReflection),
        );
    }

    private function resolveBackedEnumClass(ReflectionProperty $property): ?string
    {
        $type = $property->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        $name = $type->getName();

        if ($name === 'self' || $name === 'static') {
            $name = $property->getDeclaringClass()->getName();
        }

        $name = ltrim($name, '\\');

        if (!enum_exists($name) || !is_subclass_of($name, BackedEnum::class)) {
            return null;
        }

        return $name;
    }

    /**
     * @param array<string, PropertyMetadata> $properties
     */
    private function mapEmbeddedProperty(
        string $ownerClass,
        string $propertyPath,
        ReflectionProperty $property,
        string $prefix,
        array &$properties,
        bool $parentNullable,
    ): void {
        $type = $property->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            throw new MappingException(
                "Embedded property '{$ownerClass}::{$propertyPath}' must have a class type",
            );
        }

        $embeddedClass = ltrim($type->getName(), '\\');

        if ($embeddedClass === 'self' || $embeddedClass === 'static') {
            $embeddedClass = $property->getDeclaringClass()->getName();
        }

        $reflection = $this->reflection->reflectClass($embeddedClass);

        if (!$reflection->isInstantiable()) {
            throw new MappingException(
                "Embedded property '{$ownerClass}::{$propertyPath}' type '{$embeddedClass}' is not instantiable",
            );
        }

        if ($this->reflection->isMappedEntity($reflection)) {
            throw new MappingException(
                "Embedded property '{$ownerClass}::{$propertyPath}' type '{$embeddedClass}' must not be an entity",
            );
        }

        $typeAllowsNull = $property->getType() === null || $property->getType()->allowsNull();
        $this->mapEmbeddedClass(
            $ownerClass,
            $propertyPath,
            $reflection,
            trim($prefix),
            $properties,
            $parentNullable || $typeAllowsNull,
        );
    }

    /**
     * @param ReflectionClass<object> $embeddedReflection
     * @param array<string, PropertyMetadata> $properties
     */
    private function mapEmbeddedClass(
        string $ownerClass,
        string $propertyPath,
        ReflectionClass $embeddedReflection,
        string $prefix,
        array &$properties,
        bool $forceNullable,
    ): void {
        $embeddedClass = $embeddedReflection->getName();
        $mappedFields = 0;

        foreach ($this->reflection->collectProperties($embeddedClass) as $nestedName => $nestedProperty) {
            if ($nestedProperty->isStatic()) {
                continue;
            }

            $attributes = $nestedProperty->getAttributes();
            $columnAttribute = $this->reflection->findAttribute($attributes, Column::class);
            $embeddedAttribute = $this->reflection->findAttribute($attributes, Embedded::class);
            $versionAttribute = $this->reflection->findAttribute($attributes, Version::class);
            $associationAttributes = $this->reflection->findAssociationAttributes($attributes);

            if ($associationAttributes !== []) {
                throw new MappingException(
                    "Embedded property '{$ownerClass}::{$propertyPath}.{$nestedName}' cannot be an association",
                );
            }

            if ($versionAttribute !== null) {
                throw new MappingException(
                    "Embedded property '{$ownerClass}::{$propertyPath}.{$nestedName}' cannot be a version",
                );
            }

            if ($columnAttribute !== null && $embeddedAttribute !== null) {
                throw new MappingException(
                    "Embedded property '{$ownerClass}::{$propertyPath}.{$nestedName}' cannot be both a column and an embedded",
                );
            }

            if ($embeddedAttribute !== null) {
                $embedded = $this->reflection->instantiateAttribute(
                    $embeddedAttribute,
                    "{$ownerClass}::{$propertyPath}.{$nestedName}",
                );

                if (!$embedded instanceof Embedded) {
                    throw new MappingException(
                        "Embedded property '{$ownerClass}::{$propertyPath}.{$nestedName}' has an invalid #[Embedded] attribute",
                    );
                }

                $nestedPrefix = trim($embedded->prefix ?? MetadataReflection::toSnake($nestedName));
                $combinedPrefix = $prefix === ''
                    ? $nestedPrefix
                    : ($nestedPrefix === '' ? $prefix : $prefix . '_' . $nestedPrefix);
                $this->mapEmbeddedProperty(
                    $ownerClass,
                    $propertyPath . '.' . $nestedName,
                    $nestedProperty,
                    $combinedPrefix,
                    $properties,
                    $forceNullable,
                );
                $mappedFields++;

                continue;
            }

            if ($columnAttribute === null) {
                continue;
            }

            $column = $this->reflection->instantiateAttribute(
                $columnAttribute,
                "{$ownerClass}::{$propertyPath}.{$nestedName}",
            );

            if (!$column instanceof Column) {
                throw new MappingException(
                    "Embedded property '{$ownerClass}::{$propertyPath}.{$nestedName}' has an invalid #[Column] attribute",
                );
            }

            if ($column->primary || $column->generated) {
                throw new MappingException(
                    "Embedded property '{$ownerClass}::{$propertyPath}.{$nestedName}' cannot be a primary or generated column",
                );
            }

            $nestedColumnName = $column->name ?? MetadataReflection::toSnake($nestedName);
            $columnName = $prefix === '' ? $nestedColumnName : $prefix . '_' . $nestedColumnName;

            if (trim($columnName) === '') {
                throw new MappingException(
                    "Embedded property '{$ownerClass}::{$propertyPath}.{$nestedName}' has an empty column name",
                );
            }

            $propertyName = $propertyPath . '.' . $nestedName;
            $properties[$propertyName] = new PropertyMetadata(
                propertyName: $propertyName,
                columnName: $columnName,
                type: $column->type,
                primary: false,
                generated: false,
                nullable: $column->nullable || $forceNullable,
                length: $column->length,
                precision: $column->precision,
                scale: $column->scale,
                default: $column->default,
                isVersion: false,
                unique: $column->unique,
                declaringClass: $nestedProperty->getDeclaringClass()->getName(),
                enumClass: $this->resolveBackedEnumClass($nestedProperty),
            );
            $mappedFields++;
        }

        if ($mappedFields === 0) {
            throw new MappingException(
                "Embedded property '{$ownerClass}::{$propertyPath}' has no mapped columns",
            );
        }
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @param array<string, mixed> $raw
     */
    private function buildMetadataFromXml(ReflectionClass $reflection, array $raw): ClassMetadata
    {
        $className = $reflection->getName();
        $declaredProperties = $this->reflection->collectProperties($className);
        $tableName = is_string($raw['table'] ?? null) ? trim($raw['table']) : '';

        if ($tableName === '') {
            throw new MappingException("Entity '{$className}' has an empty table name");
        }

        $properties = [];
        $associations = [];
        $idProperties = [];
        $versionProperty = null;
        $generatedProperties = [];
        $softDeleteProperty = is_string($raw['softDeleteProperty'] ?? null) && trim($raw['softDeleteProperty']) !== ''
            ? trim($raw['softDeleteProperty'])
            : null;

        foreach ($declaredProperties as $declaredName => $declaredProperty) {
            if ($this->reflection->findAttribute($declaredProperty->getAttributes(), SoftDelete::class) === null) {
                continue;
            }

            if ($softDeleteProperty !== null && $softDeleteProperty !== $declaredName) {
                throw new MappingException("Entity '{$className}' declares multiple soft-delete properties");
            }

            $softDeleteProperty = $declaredName;
        }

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

            $columnName = $item['column'] ?? MetadataReflection::toSnake($propertyName);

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
                enumClass: $this->resolveBackedEnumClass($propertyReflection),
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

            $associations[$propertyName] = $this->associationFactory->buildAssociationFromXml($className, $propertyName, $item, $tableName);
        }

        if ($softDeleteProperty !== null) {
            $softProperty = $properties[$softDeleteProperty] ?? null;

            if ($softProperty === null) {
                throw new MappingException(
                    "Soft-delete property '{$className}::{$softDeleteProperty}' must be mapped as a column",
                );
            }

            if (!in_array($softProperty->type, ['datetime', 'date'], true)) {
                throw new MappingException(
                    "Soft-delete property '{$className}::{$softDeleteProperty}' must have a datetime or date column type",
                );
            }

            if (!$softProperty->nullable) {
                throw new MappingException(
                    "Soft-delete property '{$className}::{$softDeleteProperty}' must be nullable",
                );
            }

            if ($softProperty->primary || $softProperty->generated) {
                throw new MappingException(
                    "Soft-delete property '{$className}::{$softDeleteProperty}' cannot be primary or generated",
                );
            }
        }

        $repositoryClass = is_string($raw['repositoryClass'] ?? null) && trim($raw['repositoryClass']) !== ''
            ? ltrim(trim($raw['repositoryClass']), '\\')
            : null;

        if ($repositoryClass === null && $this->reflection->hasEntityAttribute($reflection)) {
            [, $repositoryClass] = $this->resolveEntityConfiguration($reflection, $className);
        }

        return $this->finalizeMetadata(
            $className,
            $tableName,
            $properties,
            $associations,
            $idProperties,
            $versionProperty,
            $generatedProperties,
            $repositoryClass,
            $softDeleteProperty,
        );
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
        ?string $repositoryClass = null,
        ?string $softDeleteProperty = null,
    ): ClassMetadata {
        if ($idProperties === []) {
            throw new MappingException("Entity '{$className}' must define at least one #[Column(primary: true)] identifier");
        }

        if ($repositoryClass !== null) {
            if (!class_exists($repositoryClass)) {
                throw new MappingException(
                    "Entity '{$className}' references unknown repository class '{$repositoryClass}'",
                );
            }

            if (!is_subclass_of($repositoryClass, EntityRepositoryInterface::class)) {
                throw new MappingException(
                    "Repository class '{$repositoryClass}' for entity '{$className}' must implement "
                    . EntityRepositoryInterface::class,
                );
            }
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
            $this->associationFactory->validateAssociation($className, $association, $tableName);
        }

        return new ClassMetadata(
            className: $className,
            tableName: $tableName,
            properties: $properties,
            associations: $associations,
            idProperties: $idProperties,
            versionProperty: $versionProperty,
            repositoryClass: $repositoryClass,
            softDeleteProperty: $softDeleteProperty,
        );
    }

    public function clearCache(): void
    {
        $this->metadata = [];
        self::$sharedMetadata = [];
        $this->reflection->clearCache();
    }

    /**
     * @return list<ClassMetadata>
     */
    public function getAllMetadata(): array
    {
        return array_values($this->metadata);
    }

}
