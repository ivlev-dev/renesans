<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata;

use Renesans\Orm\Exception\MappingException;

final class ClassMetadata
{
    /**
     * @param array<string, PropertyMetadata> $properties
     * @param array<string, AssociationMetadata> $associations
     * @param list<string> $idProperties
     */
    public function __construct(
        public readonly string $className,
        public readonly string $tableName,
        public readonly array $properties,
        public readonly array $associations,
        public readonly array $idProperties,
        public readonly ?string $versionProperty = null,
        public readonly ?string $repositoryClass = null,
        public readonly ?string $softDeleteProperty = null,
    ) {
        if ($idProperties === []) {
            throw new MappingException("Entity '{$className}' must define at least one identifier property");
        }
    }

    public function getProperty(string $name): ?PropertyMetadata
    {
        return $this->properties[$name] ?? null;
    }

    public function hasProperty(string $name): bool
    {
        return isset($this->properties[$name]);
    }

    public function getAssociation(string $name): ?AssociationMetadata
    {
        return $this->associations[$name] ?? null;
    }

    public function hasAssociation(string $name): bool
    {
        return isset($this->associations[$name]);
    }

    public function isIdentifier(string $propertyName): bool
    {
        return in_array($propertyName, $this->idProperties, true);
    }

    public function getSingleIdentifierProperty(): ?string
    {
        return count($this->idProperties) === 1 ? $this->idProperties[0] : null;
    }

    /**
     * @return list<string>
     */
    public function getIdentifierColumnNames(): array
    {
        $columns = [];

        foreach ($this->idProperties as $property) {
            $columns[] = $this->properties[$property]->columnName;
        }

        return $columns;
    }

    public function getColumnName(string $propertyName): ?string
    {
        if (isset($this->properties[$propertyName])) {
            return $this->properties[$propertyName]->columnName;
        }

        $association = $this->associations[$propertyName] ?? null;

        if ($association !== null && $association->columnName !== null) {
            return $association->columnName;
        }

        return null;
    }

    public function getPropertyNameByColumn(string $columnName): ?string
    {
        foreach ($this->properties as $property) {
            if ($property->columnName === $columnName) {
                return $property->propertyName;
            }
        }

        foreach ($this->associations as $association) {
            if ($association->columnName === $columnName) {
                return $association->propertyName;
            }
        }

        return null;
    }

    public function getVersionProperty(): ?PropertyMetadata
    {
        if ($this->versionProperty === null) {
            return null;
        }

        return $this->properties[$this->versionProperty] ?? null;
    }

    public function isSoftDeletable(): bool
    {
        return $this->softDeleteProperty !== null;
    }

    public function getSoftDeleteProperty(): ?PropertyMetadata
    {
        if ($this->softDeleteProperty === null) {
            return null;
        }

        return $this->properties[$this->softDeleteProperty] ?? null;
    }

    public function getSoftDeleteColumnName(): ?string
    {
        return $this->getSoftDeleteProperty()?->columnName;
    }
}
