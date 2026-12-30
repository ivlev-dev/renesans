<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm;

use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\Odm\Attribute\Document;
use Renesans\MongoDb\Odm\Attribute\Field;
use Renesans\MongoDb\Odm\Attribute\Id;
use Renesans\MongoDb\Odm\Attribute\Reference;
use Renesans\MongoDb\Odm\Exception\OdmException;

final class MetadataFactory
{
    private const int SHARED_CACHE_LIMIT = 1024;

    /** @var array<string, ClassMetadata> */
    private array $cache = [];

    /** @var array<string, ClassMetadata> */
    private static array $sharedCache = [];

    public function clearCache(): void
    {
        $this->cache = [];
        self::$sharedCache = [];
    }

    public function getMetadata(string $class): ClassMetadata
    {
        $normalized = ltrim($class, '\\');
        if ($normalized === '') {
            throw new OdmException('Document class name must not be empty');
        }

        $cacheKey = strtolower($normalized);
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        if (isset(self::$sharedCache[$cacheKey])) {
            return $this->cache[$cacheKey] = self::$sharedCache[$cacheKey];
        }

        if (!class_exists($normalized)) {
            throw new OdmException('Document class "' . $normalized . '" does not exist');
        }

        $reflection = new ReflectionClass($normalized);

        if ($reflection->isInterface() || $reflection->isTrait() || $reflection->isEnum() || $reflection->isAbstract()) {
            throw new OdmException('Class "' . $normalized . '" cannot be used as a document');
        }

        $documentAttributes = $reflection->getAttributes(Document::class);
        if ($documentAttributes === []) {
            throw new OdmException('Class "' . $normalized . '" is missing #[Document] attribute');
        }

        if (count($documentAttributes) > 1) {
            throw new OdmException('Class "' . $normalized . '" has multiple #[Document] attributes');
        }

        $documentAttribute = $documentAttributes[0]->newInstance();
        $collection = $documentAttribute->collection ?? $reflection->getShortName();
        self::validateCollection($collection, $normalized);

        $properties = $this->collectProperties($reflection);

        $idProperty = null;
        $idIsString = false;
        $idType = 'object_id';
        $fieldMap = [];
        $referenceMap = [];
        $mappedProperties = [];
        $declaringClasses = [];
        $usedFieldNames = ['_id' => true];

        foreach ($properties as $property) {
            $name = $property->getName();
            if ($property->isStatic()) {
                continue;
            }

            $idAttributes = $property->getAttributes(Id::class);
            $fieldAttributes = $property->getAttributes(Field::class);
            $referenceAttributes = $property->getAttributes(Reference::class);

            if (count($idAttributes) > 1) {
                throw new OdmException('Property "' . $normalized . '::$' . $name . '" has multiple #[Id] attributes');
            }

            if (count($fieldAttributes) > 1) {
                throw new OdmException('Property "' . $normalized . '::$' . $name . '" has multiple #[Field] attributes');
            }

            if (count($referenceAttributes) > 1) {
                throw new OdmException(
                    'Property "' . $normalized . '::$' . $name . '" has multiple #[Reference] attributes',
                );
            }

            if ($idAttributes !== [] && ($fieldAttributes !== [] || $referenceAttributes !== [])) {
                throw new OdmException(
                    'Property "' . $normalized . '::$' . $name . '" cannot combine #[Id] with #[Field] or #[Reference]',
                );
            }

            if ($fieldAttributes !== [] && $referenceAttributes !== []) {
                throw new OdmException(
                    'Property "' . $normalized . '::$' . $name . '" cannot combine #[Field] and #[Reference]',
                );
            }

            if ($idAttributes !== []) {
                if ($idProperty !== null) {
                    throw new OdmException(
                        'Class "' . $normalized . '" must have exactly one #[Id] property',
                    );
                }

                $idProperty = $name;
                $idType = self::resolveIdType($property, $normalized, $name);
                $idIsString = $idType === 'string';
                $mappedProperties[] = $name;
                $declaringClasses[$name] = $property->getDeclaringClass()->getName();

                continue;
            }

            if ($fieldAttributes !== []) {
                $fieldAttribute = $fieldAttributes[0]->newInstance();
                $fieldName = $fieldAttribute->name ?? $name;
                self::validateFieldName($fieldName, $normalized, $name);

                if (isset($usedFieldNames[$fieldName])) {
                    throw new OdmException(
                        'Duplicate mapped field name "' . $fieldName . '" in class "' . $normalized . '"',
                    );
                }

                $usedFieldNames[$fieldName] = true;
                $fieldMap[$name] = $fieldName;
                $mappedProperties[] = $name;
                $declaringClasses[$name] = $property->getDeclaringClass()->getName();

                continue;
            }

            if ($referenceAttributes !== []) {
                $referenceAttribute = $referenceAttributes[0]->newInstance();
                $targetClass = ltrim($referenceAttribute->targetDocument, '\\');
                if ($targetClass === '' || !class_exists($targetClass)) {
                    throw new OdmException(
                        'Reference target class "' . $referenceAttribute->targetDocument
                        . '" does not exist for property "' . $normalized . '::$' . $name . '"',
                    );
                }

                $referenceName = $referenceAttribute->name ?? $name;
                self::validateFieldName($referenceName, $normalized, $name);

                if (isset($usedFieldNames[$referenceName])) {
                    throw new OdmException(
                        'Duplicate mapped field name "' . $referenceName . '" in class "' . $normalized . '"',
                    );
                }

                $usedFieldNames[$referenceName] = true;
                $referenceMap[$name] = new ReferenceMetadata(
                    $targetClass,
                    $referenceName,
                    $referenceAttribute->many,
                );
                $mappedProperties[] = $name;
                $declaringClasses[$name] = $property->getDeclaringClass()->getName();
            }
        }

        if ($idProperty === null) {
            throw new OdmException('Class "' . $normalized . '" must have exactly one #[Id] property');
        }

        $metadata = new ClassMetadata(
            $reflection->getName(),
            $collection,
            $idProperty,
            $fieldMap,
            $referenceMap,
            $mappedProperties,
            $idIsString,
            $declaringClasses,
            $idType,
        );

        $this->cache[$cacheKey] = $metadata;
        if (count(self::$sharedCache) >= self::SHARED_CACHE_LIMIT) {
            unset(self::$sharedCache[array_key_first(self::$sharedCache)]);
        }
        self::$sharedCache[$cacheKey] = $metadata;

        return $metadata;
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @return array<string, ReflectionProperty>
     */
    private function collectProperties(ReflectionClass $reflection): array
    {
        $chain = [];
        $current = $reflection;

        while ($current !== false) {
            $chain[] = $current;
            $current = $current->getParentClass();
        }

        $properties = [];

        foreach (array_reverse($chain) as $class) {
            foreach ($class->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }

                $properties[$property->getName()] = $property;
            }
        }

        return $properties;
    }

    private static function validateCollection(string $collection, string $class): void
    {
        if ($collection === '') {
            throw new OdmException('Collection name for class "' . $class . '" must not be empty');
        }

        if (str_contains($collection, "\0")) {
            throw new OdmException('Collection name for class "' . $class . '" contains a null byte');
        }

        if (str_contains($collection, '$')) {
            throw new OdmException('Collection name for class "' . $class . '" contains an invalid "$" character');
        }

        if (str_starts_with($collection, 'system.')) {
            throw new OdmException('Collection name for class "' . $class . '" must not start with "system."');
        }
    }

    private static function validateFieldName(string $fieldName, string $class, string $property): void
    {
        if ($fieldName === '') {
            throw new OdmException(
                'Mapped field name for "' . $class . '::$' . $property . '" must not be empty',
            );
        }

        if (str_contains($fieldName, "\0") || str_contains($fieldName, '$')) {
            throw new OdmException(
                'Mapped field name for "' . $class . '::$' . $property . '" is invalid',
            );
        }
    }

    private static function resolveIdType(ReflectionProperty $property, string $class, string $name): string
    {
        $type = $property->getType();

        if ($type === null) {
            throw new OdmException(
                'Identifier property "' . $class . '::$' . $name . '" must have a supported type (string, ObjectId, int)',
            );
        }

        $names = [];

        if ($type instanceof ReflectionNamedType) {
            $names[] = $type->getName();
        } elseif ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if (!$member instanceof ReflectionNamedType) {
                    throw new OdmException(
                        'Identifier property "' . $class . '::$' . $name . '" must have a supported type (string, ObjectId, int)',
                    );
                }

                $names[] = $member->getName();
            }
        } else {
            throw new OdmException(
                'Identifier property "' . $class . '::$' . $name . '" must have a supported type (string, ObjectId, int)',
            );
        }

        $nonNull = array_values(array_filter($names, static fn (string $item): bool => $item !== 'null'));

        if (count($nonNull) !== 1) {
            throw new OdmException(
                'Identifier property "' . $class . '::$' . $name . '" must have a supported type (string, ObjectId, int)',
            );
        }

        $resolved = $nonNull[0];

        if ($resolved === 'string') {
            return 'string';
        }

        if ($resolved === 'int') {
            return 'int';
        }

        if ($resolved === ObjectId::class || $resolved === 'ObjectId') {
            return 'object_id';
        }

        throw new OdmException(
            'Identifier property "' . $class . '::$' . $name . '" has unsupported type "' . $resolved
            . '"; supported types: string, ObjectId, int',
        );
    }
}
