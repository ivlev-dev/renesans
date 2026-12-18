<?php

declare(strict_types=1);

namespace Renesans\Serializer;

use BackedEnum;
use Closure;
use DateTimeInterface;
use ReflectionClass;
use ReflectionProperty;
use Renesans\Serializer\Attribute\DateTimeFormat;
use Renesans\Serializer\Attribute\Ignore;
use Renesans\Serializer\Attribute\SerializedName;
use Renesans\Serializer\Attribute\XmlAttribute;
use Renesans\Serializer\Attribute\XmlList;
use Renesans\Serializer\Attribute\XmlRoot;
use Renesans\Serializer\Attribute\XmlValue;
use Renesans\Serializer\Exception\MappingException;
use Renesans\Serializer\Internal\NormalizerProperty;
use UnitEnum;

final class Normalizer
{
    /** @var array<string, array{properties: list<NormalizerProperty>, root: string}> */
    private array $metadata = [];

    private ?JsonEncoder $jsonEncoder = null;

    private ?XmlEncoder $xmlEncoder = null;

    public function normalize(mixed $value, bool $xml = false): mixed
    {
        $seen = [];

        return $this->normalizeValue($value, $xml, $seen, null);
    }

    public function normalizeJson(object $object): string
    {
        $normalized = $this->normalize($object, false);
        $encoder = $this->jsonEncoder ??= new JsonEncoder();

        return $encoder->encodeArray($normalized);
    }

    public function normalizeXml(object $object): string
    {
        $normalized = $this->normalize($object, true);
        $root = $this->metadataFor($object::class)['root'];
        $encoder = $this->xmlEncoder ??= new XmlEncoder();

        return $encoder->encode(is_array($normalized) ? $normalized : [], $root);
    }

    /**
     * @param array<int, true> $seen
     */
    private function normalizeValue(mixed $value, bool $xml, array &$seen, ?string $dateFormat): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format($dateFormat ?? DateTimeInterface::ATOM);
        }

        if ($value instanceof UnitEnum) {
            return $value instanceof BackedEnum ? $value->value : $value->name;
        }

        if (is_array($value)) {
            $needsNormalization = false;

            foreach ($value as $item) {
                if (!is_scalar($item) && $item !== null) {
                    $needsNormalization = true;
                    break;
                }
            }

            if (!$needsNormalization) {
                return $value;
            }

            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = is_scalar($item) || $item === null
                    ? $item
                    : $this->normalizeValue($item, $xml, $seen, $dateFormat);
            }

            return $result;
        }

        if (is_object($value)) {
            $id = spl_object_id($value);
            if (isset($seen[$id])) {
                throw new MappingException('Circular reference detected while normalizing object');
            }

            $seen[$id] = true;

            try {
                return $this->normalizeObject($value, $xml, $seen);
            } finally {
                unset($seen[$id]);
            }
        }

        return $value;
    }

    /**
     * @param array<int, true> $seen
     * @return array<string, mixed>
     */
    private function normalizeObject(object $object, bool $xml, array &$seen): array
    {
        $metadata = $this->metadataFor($object::class);
        $result = [];

        if (!$xml) {
            foreach ($metadata['properties'] as $property) {
                if (!$property->reflection->isInitialized($object)) {
                    continue;
                }

                $value = $property->public ? $object->{$property->name} : ($property->getter)($object);
                $result[$property->key] = is_scalar($value) || $value === null
                    ? $value
                    : $this->normalizeValue($value, false, $seen, $property->dateFormat);
            }

            return $result;
        }

        foreach ($metadata['properties'] as $property) {
            if (!$property->reflection->isInitialized($object)) {
                continue;
            }

            $value = $property->public ? $object->{$property->name} : ($property->getter)($object);

            if (is_scalar($value) || $value === null) {
                $normalized = $value;
            } else {
                $normalized = $this->normalizeValue($value, true, $seen, $property->dateFormat);
            }

            if ($normalized === null) {
                continue;
            }

            if ($property->xmlAttributeKey !== null) {
                $result[$property->xmlAttributeKey] = $normalized;
                continue;
            }

            if ($property->xmlValue) {
                $result['#text'] = $normalized;
                continue;
            }

            if ($property->xmlList !== null) {
                $xmlList = $property->xmlList;
                $list = is_array($normalized) ? array_values($normalized) : [$normalized];
                if ($xmlList['wrapper'] !== null) {
                    $result[$xmlList['wrapper']] = [$xmlList['item'] => $list];
                } else {
                    $result[$xmlList['item']] = $list;
                }
                continue;
            }

            $result[$property->key] = $normalized;
        }

        return $result;
    }

    /**
     * @param class-string $class
     * @return array{properties: list<NormalizerProperty>, root: string}
     */
    private function metadataFor(string $class): array
    {
        if (isset($this->metadata[$class])) {
            return $this->metadata[$class];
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

            $properties[] = new NormalizerProperty(
                name: $name,
                key: $key,
                xmlAttributeKey: $xmlAttribute !== null ? '@' . ($xmlAttribute->name ?? $key) : null,
                xmlValue: $xmlValue,
                xmlList: $xmlList !== null ? ['item' => $xmlList->item, 'wrapper' => $xmlList->wrapper] : null,
                dateFormat: $dateFormat,
                reflection: $property,
                getter: Closure::bind(
                    static function (object $object) use ($name): mixed {
                        return $object->$name ?? null;
                    },
                    null,
                    $declaring,
                ),
                public: $property->isPublic(),
            );
        }

        $root = $reflection->getShortName();
        foreach ($reflection->getAttributes(XmlRoot::class) as $attribute) {
            $root = $attribute->newInstance()->name;
            break;
        }

        $metadata = [
            'properties' => $properties,
            'root' => $root,
        ];
        $this->metadata[$class] = $metadata;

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
