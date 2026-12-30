<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm;

use Renesans\MongoDb\Odm\Exception\OdmException;

final class ClassMetadata
{
    /**
     * @param class-string $entityClass
     * @param array<string, string> $fieldMap
     * @param array<string, ReferenceMetadata> $referenceMap
     * @param list<string> $properties
     * @param array<string, class-string> $propertyDeclaringClass
     */
    public function __construct(
        public readonly string $entityClass,
        public readonly string $collection,
        public readonly string $idProperty,
        public readonly array $fieldMap = [],
        public readonly array $referenceMap = [],
        public readonly array $properties = [],
        public readonly bool $idIsString = false,
        public readonly array $propertyDeclaringClass = [],
        public readonly string $idType = 'object_id',
    ) {
    }

    public function getEntityClass(): string
    {
        return $this->entityClass;
    }

    public function getCollection(): string
    {
        return $this->collection;
    }

    public function getIdProperty(): string
    {
        return $this->idProperty;
    }

    public function getIdIsString(): bool
    {
        return $this->idIsString;
    }

    public function isStringId(): bool
    {
        return $this->idIsString;
    }

    public function getIdType(): string
    {
        return $this->idType;
    }

    public function getFieldName(string $property): string
    {
        if ($property === $this->idProperty) {
            return '_id';
        }

        if (isset($this->fieldMap[$property])) {
            return $this->fieldMap[$property];
        }

        if (isset($this->referenceMap[$property])) {
            return $this->referenceMap[$property]->name;
        }

        throw new OdmException(
            'Property "' . $property . '" is not mapped in class "' . $this->entityClass . '"',
        );
    }

    /**
     * @return array<string, string>
     */
    public function getFieldMap(): array
    {
        return $this->fieldMap;
    }

    /**
     * @return array<string, ReferenceMetadata>
     */
    public function getReferenceMap(): array
    {
        return $this->referenceMap;
    }

    public function getReference(string $property): ?ReferenceMetadata
    {
        return $this->referenceMap[$property] ?? null;
    }

    /**
     * @return list<string>
     */
    public function getProperties(): array
    {
        return $this->properties;
    }

    public function hasProperty(string $property): bool
    {
        return in_array($property, $this->properties, true);
    }

    /**
     * @return class-string
     */
    public function getPropertyDeclaringClass(string $property): string
    {
        return $this->propertyDeclaringClass[$property] ?? $this->entityClass;
    }
}
