<?php

declare(strict_types=1);

namespace Renesans\Serializer\Internal;

use Closure;
use ReflectionClass;
use ReflectionProperty;
use Renesans\Serializer\Attribute\CollectionOf;
use Renesans\Serializer\Attribute\DateTimeFormat;
use Renesans\Serializer\Attribute\Ignore;
use Renesans\Serializer\Attribute\SerializedName;
use Renesans\Serializer\Attribute\XmlAttribute;
use Renesans\Serializer\Attribute\XmlList;
use Renesans\Serializer\Attribute\XmlValue;
use Renesans\Serializer\Exception\MappingException;

/**
 * Builds and caches per-class denormalization metadata.
 *
 * @internal
 */
final class DenormalizerMetadataFactory
{
    /** @var array<string, array{reflection: ReflectionClass<object>, properties: list<DenormalizerProperty>}> */
    private array $classMetadata = [];

    public function __construct(private readonly DenormalizerTypeResolver $types)
    {
    }

    /**
     * @return array{reflection: ReflectionClass<object>, properties: list<DenormalizerProperty>}
     */
    public function metadataFor(string $class, string $path = ''): array
    {
        if (isset($this->classMetadata[$class])) {
            return $this->classMetadata[$class];
        }

        if (!class_exists($class)) {
            $suffix = $path === '' ? '' : sprintf(' at "%s"', $path);
            throw new MappingException(sprintf('Class "%s" does not exist%s', $class, $suffix));
        }

        $reflection = new ReflectionClass($class);
        $properties = [];

        foreach ($this->properties($reflection) as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $serialized = null;
            $xmlAttribute = null;
            $xmlValue = false;
            $xmlList = null;
            $collection = null;
            $ignore = false;
            $dateFormat = null;

            foreach ($property->getAttributes() as $attribute) {
                $attributeName = $attribute->getName();

                if ($attributeName === Ignore::class) {
                    $ignore = true;
                } elseif ($attributeName === SerializedName::class) {
                    $instance = $attribute->newInstance();
                    if ($instance instanceof SerializedName) {
                        $serialized = $instance->name;
                    }
                } elseif ($attributeName === XmlAttribute::class) {
                    $instance = $attribute->newInstance();
                    if ($instance instanceof XmlAttribute) {
                        $xmlAttribute = $instance;
                    }
                } elseif ($attributeName === XmlValue::class) {
                    $xmlValue = true;
                } elseif ($attributeName === XmlList::class) {
                    $instance = $attribute->newInstance();
                    if ($instance instanceof XmlList) {
                        $xmlList = $instance;
                    }
                } elseif ($attributeName === CollectionOf::class) {
                    $instance = $attribute->newInstance();
                    if ($instance instanceof CollectionOf) {
                        $collection = $instance;
                    }
                } elseif ($attributeName === DateTimeFormat::class) {
                    $instance = $attribute->newInstance();
                    if ($instance instanceof DateTimeFormat) {
                        $dateFormat = $instance->format;
                    }
                }
            }

            if ($ignore) {
                continue;
            }

            $name = $property->getName();
            $key = $serialized ?? $name;
            $declaring = $property->getDeclaringClass()->getName();
            $typeInfo = $this->types->describeType($property->getType(), $property);

            $properties[] = new DenormalizerProperty(
                name: $name,
                key: $key,
                xmlAttributeKey: $xmlAttribute !== null ? '@' . ($xmlAttribute->name ?? $serialized ?? $name) : null,
                xmlValue: $xmlValue,
                xmlList: $xmlList !== null ? ['item' => $xmlList->item, 'wrapper' => $xmlList->wrapper] : null,
                collectionClass: $collection?->class,
                dateFormat: $dateFormat,
                reflection: $property,
                setter: Closure::bind(
                    static function (object $object, mixed $value) use ($name): void {
                        $object->$name = $value;
                    },
                    null,
                    $declaring,
                ),
                directAssign: $property->isPublic() && !$property->isReadOnly(),
                type: $property->getType(),
                kind: $typeInfo['kind'],
                typeName: $typeInfo['typeName'],
                allowsNull: $typeInfo['allowsNull'],
                dateTarget: $typeInfo['dateTarget'],
            );
        }

        $metadata = [
            'reflection' => $reflection,
            'properties' => $properties,
        ];
        $this->classMetadata[$class] = $metadata;

        return $metadata;
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @return array<string, ReflectionProperty>
     */
    private function properties(ReflectionClass $reflection): array
    {
        $properties = [];

        foreach ($reflection->getProperties() as $property) {
            $properties[$property->getName()] = $property;
        }

        $parent = $reflection->getParentClass();
        while ($parent !== false) {
            foreach ($parent->getProperties(ReflectionProperty::IS_PRIVATE) as $property) {
                if (!isset($properties[$property->getName()])) {
                    $properties[$property->getName()] = $property;
                }
            }
            $parent = $parent->getParentClass();
        }

        return $properties;
    }
}
