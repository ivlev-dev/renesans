<?php

declare(strict_types=1);

namespace Renesans\Serializer;

use BackedEnum;
use Closure;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use ReflectionClass;
use ReflectionEnum;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Renesans\Serializer\Attribute\CollectionOf;
use Renesans\Serializer\Attribute\DateTimeFormat;
use Renesans\Serializer\Attribute\Ignore;
use Renesans\Serializer\Attribute\SerializedName;
use Renesans\Serializer\Attribute\XmlAttribute;
use Renesans\Serializer\Attribute\XmlList;
use Renesans\Serializer\Attribute\XmlValue;
use Renesans\Serializer\Exception\MappingException;
use Renesans\Serializer\Internal\DenormalizerProperty;
use Throwable;
use TypeError;
use UnitEnum;
use ValueError;

final class Denormalizer
{
    /** @var array<string, array{reflection: ReflectionClass<object>, properties: list<DenormalizerProperty>}> */
    private array $classMetadata = [];

    /** @var array<string, string|null> */
    private array $enumBacking = [];

    private ?JsonDecoder $jsonDecoder = null;

    private ?XmlDecoder $xmlDecoder = null;

    public function __construct(
        private readonly bool $strict = false,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function denormalize(array $data, string $class, bool $xml = false): object
    {
        return $this->denormalizeObject($data, $class, $xml, '');
    }

    public function denormalizeJson(string $json, string $class): object
    {
        $data = ($this->jsonDecoder ??= new JsonDecoder())->decodeArray($json);

        return $this->denormalize($data, $class, false);
    }

    public function denormalizeXml(string $xml, string $class): object
    {
        $data = ($this->xmlDecoder ??= new XmlDecoder())->decode($xml);

        return $this->denormalize($data, $class, true);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function denormalizeObject(array $data, string $class, bool $xml, string $path): object
    {
        $metadata = $this->metadataFor($class, $path);
        $reflection = $metadata['reflection'];

        try {
            $object = $reflection->newInstanceWithoutConstructor();
        } catch (Throwable $exception) {
            throw new MappingException(
                sprintf('Unable to instantiate class "%s"%s: %s', $class, $this->at($path), $exception->getMessage()),
                0,
                $exception,
            );
        }

        $strict = $this->strict;
        /** @var array<string, true> $consumed */
        $consumed = [];

        if ($xml) {
            foreach ($metadata['properties'] as $plan) {
                $propertyPath = $path === '' ? $plan->name : $path . '.' . $plan->name;
                $hasValue = false;
                $value = null;
                $xmlAttributeKey = $plan->xmlAttributeKey;

                if ($xmlAttributeKey !== null) {
                    if ($strict) {
                        $consumed[$xmlAttributeKey] = true;
                    }
                    if (array_key_exists($xmlAttributeKey, $data)) {
                        $hasValue = true;
                        $value = $data[$xmlAttributeKey];
                    }
                } elseif ($plan->xmlValue) {
                    if ($strict) {
                        $consumed['#text'] = true;
                    }
                    if (array_key_exists('#text', $data)) {
                        $hasValue = true;
                        $value = $data['#text'];
                    }
                } elseif ($plan->xmlList !== null) {
                    $xmlList = $plan->xmlList;
                    if ($xmlList['wrapper'] !== null) {
                        if ($strict) {
                            $consumed[$xmlList['wrapper']] = true;
                        }
                        $container = $data[$xmlList['wrapper']] ?? null;
                        if (is_array($container) && array_key_exists($xmlList['item'], $container)) {
                            $hasValue = true;
                            $value = $this->normalizeXmlListValue($container[$xmlList['item']]);
                        }
                    } else {
                        $key = $xmlList['item'];
                        if ($strict) {
                            $consumed[$key] = true;
                        }
                        if (array_key_exists($key, $data)) {
                            $hasValue = true;
                            $value = $this->normalizeXmlListValue($data[$key]);
                        }
                    }
                } else {
                    $key = $plan->key;
                    if ($strict) {
                        $consumed[$key] = true;
                    }
                    if (array_key_exists($key, $data)) {
                        $hasValue = true;
                        $value = $data[$key];
                    }
                }

                if (!$hasValue) {
                    continue;
                }

                if ($value === null) {
                    if ($plan->allowsNull) {
                        if ($plan->directAssign) {
                            $object->{$plan->name} = null;
                        } else {
                            ($plan->setter)($object, null);
                        }
                    }
                    continue;
                }

                $kind = $plan->kind;
                if (
                    ($kind === 'string' && is_string($value))
                    || ($kind === 'int' && is_int($value))
                    || ($kind === 'bool' && is_bool($value))
                    || ($kind === 'float' && is_float($value) && is_finite($value))
                    || $kind === 'mixed'
                ) {
                    if ($plan->directAssign) {
                        $object->{$plan->name} = $value;
                    } else {
                        ($plan->setter)($object, $value);
                    }
                    continue;
                }

                $converted = $this->convertPlanValue($value, $plan, $propertyPath, true);

                if ($plan->directAssign) {
                    $object->{$plan->name} = $converted;
                } else {
                    ($plan->setter)($object, $converted);
                }
            }
        } else {
            foreach ($metadata['properties'] as $plan) {
                $key = $plan->key;
                if ($strict) {
                    $consumed[$key] = true;
                }
                if (!array_key_exists($key, $data)) {
                    continue;
                }

                $value = $data[$key];

                if ($value === null) {
                    if ($plan->allowsNull) {
                        if ($plan->directAssign) {
                            $object->{$plan->name} = null;
                        } else {
                            ($plan->setter)($object, null);
                        }
                    }
                    continue;
                }

                $kind = $plan->kind;
                if (
                    ($kind === 'string' && is_string($value))
                    || ($kind === 'int' && is_int($value))
                    || ($kind === 'bool' && is_bool($value))
                    || ($kind === 'float' && is_float($value) && is_finite($value))
                    || $kind === 'mixed'
                ) {
                    if ($plan->directAssign) {
                        $object->{$plan->name} = $value;
                    } else {
                        ($plan->setter)($object, $value);
                    }
                    continue;
                }

                $propertyPath = $path === '' ? $plan->name : $path . '.' . $plan->name;
                $converted = $this->convertPlanValue($value, $plan, $propertyPath, false);

                if ($plan->directAssign) {
                    $object->{$plan->name} = $converted;
                } else {
                    ($plan->setter)($object, $converted);
                }
            }
        }

        if ($strict) {
            foreach (array_keys($data) as $key) {
                if (!array_key_exists($key, $consumed)) {
                    throw new MappingException(sprintf(
                        'Unknown field "%s"%s',
                        (string) $key,
                        $this->at($path),
                    ));
                }
            }
        }

        return $object;
    }

    /**
     * @return array{reflection: ReflectionClass<object>, properties: list<DenormalizerProperty>}
     */
    private function metadataFor(string $class, string $path): array
    {
        if (isset($this->classMetadata[$class])) {
            return $this->classMetadata[$class];
        }

        if (!class_exists($class)) {
            throw new MappingException(sprintf('Class "%s" does not exist%s', $class, $this->at($path)));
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
            $typeInfo = $this->describeType($property->getType(), $property);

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
     * @return array{kind: string, typeName: string|null, allowsNull: bool, dateTarget: string|null}
     */
    private function describeType(?ReflectionType $type, ReflectionProperty $property): array
    {
        if ($type === null) {
            return ['kind' => 'none', 'typeName' => null, 'allowsNull' => true, 'dateTarget' => null];
        }

        if ($type instanceof ReflectionUnionType) {
            return ['kind' => 'union', 'typeName' => null, 'allowsNull' => $type->allowsNull(), 'dateTarget' => null];
        }

        if ($type instanceof ReflectionIntersectionType) {
            return ['kind' => 'intersection', 'typeName' => null, 'allowsNull' => $type->allowsNull(), 'dateTarget' => null];
        }

        if (!$type instanceof ReflectionNamedType) {
            return ['kind' => 'none', 'typeName' => null, 'allowsNull' => true, 'dateTarget' => null];
        }

        $allowsNull = $type->allowsNull() || $type->getName() === 'mixed';
        $name = $type->getName();
        $lower = strtolower($name);

        if ($lower === 'self' || $lower === 'static' || $lower === 'parent') {
            $declaring = $property->getDeclaringClass();
            if ($lower === 'parent') {
                $parent = $declaring->getParentClass();
                if ($parent === false) {
                    return ['kind' => 'invalid_parent', 'typeName' => null, 'allowsNull' => $allowsNull, 'dateTarget' => null];
                }
                $name = $parent->getName();
            } else {
                $name = $declaring->getName();
            }
            $lower = strtolower($name);
        }

        if (in_array($lower, ['mixed', 'int', 'float', 'string', 'bool', 'true', 'false', 'array', 'object', 'iterable', 'callable', 'null'], true)) {
            return ['kind' => $lower, 'typeName' => null, 'allowsNull' => $allowsNull, 'dateTarget' => null];
        }

        if (is_a($name, DateTimeInterface::class, true)) {
            return ['kind' => 'date', 'typeName' => $name, 'allowsNull' => $allowsNull, 'dateTarget' => $this->resolveDateTimeClass($name)];
        }

        if (enum_exists($name)) {
            return ['kind' => 'enum', 'typeName' => $name, 'allowsNull' => $allowsNull, 'dateTarget' => null];
        }

        if (interface_exists($name) && !class_exists($name)) {
            return ['kind' => 'interface', 'typeName' => $name, 'allowsNull' => $allowsNull, 'dateTarget' => null];
        }

        if (class_exists($name)) {
            return ['kind' => 'class', 'typeName' => $name, 'allowsNull' => $allowsNull, 'dateTarget' => null];
        }

        return ['kind' => 'unsupported', 'typeName' => $name, 'allowsNull' => $allowsNull, 'dateTarget' => null];
    }

    private function convertPlanValue(mixed $value, DenormalizerProperty $plan, string $path, bool $xml): mixed
    {
        $kind = $plan->kind;

        if ($kind === 'int') {
            return is_int($value) ? $value : $this->convertInt($value, $path);
        }

        if ($kind === 'string') {
            return is_string($value) ? $value : $this->convertString($value, $path);
        }

        if ($kind === 'bool') {
            return is_bool($value) ? $value : $this->convertBool($value, $path);
        }

        if ($kind === 'float') {
            return is_float($value) && is_finite($value) ? $value : $this->convertFloat($value, $path);
        }

        if ($kind === 'mixed') {
            return $value;
        }

        if ($kind === 'array') {
            return $this->convertArray($value, $path, $xml, $plan->collectionClass);
        }

        if ($kind === 'enum') {
            return $this->convertEnum($value, $plan->typeName, $path);
        }

        if ($kind === 'date') {
            return $this->convertDateTimePrepared($value, $plan->dateTarget, $path, $plan->dateFormat);
        }

        if ($kind === 'class') {
            $name = $plan->typeName;
            if ($value instanceof $name) {
                return $value;
            }
            if (is_array($value)) {
                return $this->denormalizeObject($value, $name, $xml, $path);
            }
            if ($xml && is_scalar($value)) {
                return $this->denormalizeObject(['#text' => $value], $name, true, $path);
            }
            throw new MappingException(sprintf(
                'Value at "%s" must be an array to map to %s, got %s',
                $path,
                $name,
                get_debug_type($value),
            ));
        }

        if ($kind === 'interface') {
            $name = $plan->typeName;
            if ($value instanceof $name) {
                return $value;
            }
            throw new MappingException(sprintf(
                'Value at "%s" must implement %s, got %s',
                $path,
                $name,
                get_debug_type($value),
            ));
        }

        if ($kind === 'true' || $kind === 'false') {
            return $this->convertLiteralBool($value, $kind === 'true', $path);
        }

        if ($kind === 'object') {
            return is_object($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be an object, got %s', $path, get_debug_type($value)));
        }

        if ($kind === 'iterable') {
            return is_iterable($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be iterable, got %s', $path, get_debug_type($value)));
        }

        if ($kind === 'callable') {
            return is_callable($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be callable', $path));
        }

        if ($kind === 'null') {
            throw new MappingException(sprintf('Value at "%s" must be null', $path));
        }

        if ($kind === 'union') {
            return $this->convertUnion($value, $plan->type, $path, $xml, $plan->collectionClass, $plan->reflection);
        }

        if ($kind === 'intersection') {
            if (!is_object($value)) {
                throw new MappingException(sprintf(
                    'Value at "%s" must be an object matching intersection type, got %s',
                    $path,
                    get_debug_type($value),
                ));
            }

            foreach ($plan->type->getTypes() as $candidate) {
                if (!is_a($value, $candidate->getName())) {
                    throw new MappingException(sprintf(
                        'Value at "%s" must implement %s',
                        $path,
                        $candidate->getName(),
                    ));
                }
            }

            return $value;
        }

        if ($kind === 'unsupported') {
            throw new MappingException(sprintf('Unsupported type "%s" at "%s"', $plan->typeName, $path));
        }

        if ($kind === 'invalid_parent') {
            throw new MappingException(sprintf('Property at "%s" has invalid parent type', $path));
        }

        return $value;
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

    /**
     * @template T of object
     * @param class-string<T> $attributeClass
     * @return T|null
     */
    private function attribute(ReflectionProperty $property, string $attributeClass): ?object
    {
        $attributes = $property->getAttributes($attributeClass);

        if ($attributes === []) {
            return null;
        }

        return $attributes[0]->newInstance();
    }

    /**
     * @return list<mixed>
     */
    private function normalizeXmlListValue(mixed $raw): array
    {
        if (is_array($raw) && array_is_list($raw)) {
            return $raw;
        }

        return [$raw];
    }

    private function allowsNull(?ReflectionType $type): bool
    {
        if ($type === null) {
            return true;
        }

        if ($type instanceof ReflectionNamedType) {
            return $type->allowsNull() || $type->getName() === 'mixed';
        }

        return $type->allowsNull();
    }

    private function convertUnion(
        mixed $value,
        ReflectionUnionType $type,
        string $path,
        bool $xml,
        ?string $collectionClass,
        ?ReflectionProperty $property,
    ): mixed {
        $candidates = [];
        foreach ($type->getTypes() as $candidate) {
            if ($candidate instanceof ReflectionNamedType && $candidate->getName() === 'null') {
                continue;
            }
            $candidates[] = $candidate;
        }

        if ($candidates === []) {
            if ($this->allowsNull($type)) {
                return null;
            }

            throw new MappingException(sprintf('Value at "%s" does not match union type', $path));
        }

        $last = null;

        foreach ($candidates as $candidate) {
            try {
                if ($candidate instanceof ReflectionNamedType) {
                    return $this->convertNamed($value, $candidate, $path, $xml, $collectionClass, $property);
                }

                if (is_object($value)) {
                    $matches = true;
                    foreach ($candidate->getTypes() as $member) {
                        if (!is_a($value, $member->getName())) {
                            $matches = false;
                            break;
                        }
                    }
                    if ($matches) {
                        return $value;
                    }
                }
            } catch (MappingException $exception) {
                $last = $exception;
            }
        }

        throw new MappingException(
            sprintf('Value at "%s" does not match any union type, got %s', $path, get_debug_type($value)),
            0,
            $last,
        );
    }

    private function convertNamed(
        mixed $value,
        ReflectionNamedType $type,
        string $path,
        bool $xml,
        ?string $collectionClass,
        ?ReflectionProperty $property,
    ): mixed {
        $name = $type->getName();
        $lower = strtolower($name);

        if (($lower === 'self' || $lower === 'static' || $lower === 'parent') && $property !== null) {
            $declaring = $property->getDeclaringClass();
            if ($lower === 'parent') {
                $parent = $declaring->getParentClass();
                if ($parent === false) {
                    throw new MappingException(sprintf('Property at "%s" has invalid parent type', $path));
                }
                $name = $parent->getName();
            } else {
                $name = $declaring->getName();
            }
            $lower = strtolower($name);
        }

        return match ($lower) {
            'mixed' => $value,
            'int' => $this->convertInt($value, $path),
            'float' => $this->convertFloat($value, $path),
            'string' => $this->convertString($value, $path),
            'bool' => $this->convertBool($value, $path),
            'true' => $this->convertLiteralBool($value, true, $path),
            'false' => $this->convertLiteralBool($value, false, $path),
            'array' => $this->convertArray($value, $path, $xml, $collectionClass),
            'object' => is_object($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be an object, got %s', $path, get_debug_type($value))),
            'iterable' => is_iterable($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be iterable, got %s', $path, get_debug_type($value))),
            'callable' => is_callable($value)
                ? $value
                : throw new MappingException(sprintf('Value at "%s" must be callable', $path)),
            'null' => throw new MappingException(sprintf('Value at "%s" must be null', $path)),
            default => $this->convertObjectType($value, $name, $path, $xml, $property),
        };
    }

    private function convertObjectType(
        mixed $value,
        string $name,
        string $path,
        bool $xml,
        ?ReflectionProperty $property,
    ): mixed {
        if (is_a($name, DateTimeInterface::class, true)) {
            return $this->convertDateTime($value, $name, $path, $property);
        }

        if (enum_exists($name)) {
            return $this->convertEnum($value, $name, $path);
        }

        if (interface_exists($name) && !class_exists($name)) {
            if ($value instanceof $name) {
                return $value;
            }

            throw new MappingException(sprintf(
                'Value at "%s" must implement %s, got %s',
                $path,
                $name,
                get_debug_type($value),
            ));
        }

        if (class_exists($name)) {
            if ($value instanceof $name) {
                return $value;
            }

            if (is_array($value)) {
                return $this->denormalizeObject($value, $name, $xml, $path);
            }

            if ($xml && is_scalar($value)) {
                return $this->denormalizeObject(['#text' => $value], $name, true, $path);
            }

            throw new MappingException(sprintf(
                'Value at "%s" must be an array to map to %s, got %s',
                $path,
                $name,
                get_debug_type($value),
            ));
        }

        throw new MappingException(sprintf('Unsupported type "%s" at "%s"', $name, $path));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function convertArray(mixed $value, string $path, bool $xml, ?string $collectionClass): array
    {
        if (!is_array($value)) {
            throw new MappingException(sprintf(
                'Value at "%s" must be an array, got %s',
                $path,
                get_debug_type($value),
            ));
        }

        if ($collectionClass === null) {
            return $value;
        }

        $collectionIsEnum = enum_exists($collectionClass);
        if (!$collectionIsEnum && !class_exists($collectionClass)) {
            throw new MappingException(sprintf(
                'Collection class "%s" does not exist at "%s"',
                $collectionClass,
                $path,
            ));
        }

        $result = [];
        foreach ($value as $key => $item) {
            $itemPath = $path . '[' . (string) $key . ']';

            if ($item === null) {
                throw new MappingException(sprintf('Collection item at "%s" must not be null', $itemPath));
            }

            if (is_object($item) && $item instanceof $collectionClass) {
                $result[$key] = $item;
                continue;
            }

            if ($collectionIsEnum) {
                $result[$key] = $this->convertEnum($item, $collectionClass, $itemPath);
                continue;
            }

            if (is_array($item)) {
                $result[$key] = $this->denormalizeObject($item, $collectionClass, $xml, $itemPath);
                continue;
            }

            if ($xml && is_scalar($item)) {
                $result[$key] = $this->denormalizeObject(['#text' => $item], $collectionClass, true, $itemPath);
                continue;
            }

            throw new MappingException(sprintf(
                'Collection item at "%s" must be an array to map to %s, got %s',
                $itemPath,
                $collectionClass,
                get_debug_type($item),
            ));
        }

        return $result;
    }

    /**
     * @param class-string<UnitEnum> $enumClass
     */
    private function convertEnum(mixed $value, string $enumClass, string $path): UnitEnum
    {
        if ($value instanceof $enumClass) {
            return $value;
        }

        if (!array_key_exists($enumClass, $this->enumBacking)) {
            $reflection = new ReflectionEnum($enumClass);
            if (!$reflection->isBacked()) {
                $this->enumBacking[$enumClass] = null;
            } else {
                $backingType = $reflection->getBackingType();
                $this->enumBacking[$enumClass] = $backingType->getName();
            }
        }

        $backingName = $this->enumBacking[$enumClass];

        if ($backingName === null) {
            throw new MappingException(sprintf(
                'Value at "%s" must be an instance of enum %s',
                $path,
                $enumClass,
            ));
        }

        if ($backingName === 'int') {
            $raw = $this->convertInt($value, $path);
        } elseif ($backingName === 'string') {
            $raw = $this->convertString($value, $path);
        } else {
            throw new MappingException(sprintf('Enum "%s" at "%s" has unsupported backing type', $enumClass, $path));
        }

        if (!is_subclass_of($enumClass, BackedEnum::class)) {
            throw new MappingException(sprintf('Enum "%s" at "%s" is not backed', $enumClass, $path));
        }

        try {
            $case = $enumClass::from($raw);
        } catch (ValueError|TypeError $exception) {
            throw new MappingException(
                sprintf(
                    'Value "%s" at "%s" is not a valid backing value for enum %s',
                    (string) $raw,
                    $path,
                    $enumClass,
                ),
                0,
                $exception,
            );
        }

        return $case;
    }

    private function convertDateTime(
        mixed $value,
        string $targetName,
        string $path,
        ?ReflectionProperty $property,
    ): DateTimeInterface {
        $targetClass = $this->resolveDateTimeClass($targetName);
        $format = $property !== null ? $this->attribute($property, DateTimeFormat::class)?->format : null;

        return $this->convertDateTimePrepared($value, $targetClass, $path, $format);
    }

    /**
     * @param class-string<DateTime>|class-string<DateTimeImmutable> $targetClass
     */
    private function convertDateTimePrepared(
        mixed $value,
        string $targetClass,
        string $path,
        ?string $format,
    ): DateTimeInterface {
        if ($value instanceof DateTimeInterface) {
            if ($value instanceof $targetClass) {
                return $value;
            }

            if ($targetClass === DateTime::class || is_a($targetClass, DateTime::class, true)) {
                if ($targetClass !== DateTime::class) {
                    throw new MappingException(sprintf(
                        'Value at "%s" cannot be converted to %s',
                        $path,
                        $targetClass,
                    ));
                }

                return DateTime::createFromInterface($value);
            }

            if ($targetClass === DateTimeImmutable::class) {
                return DateTimeImmutable::createFromInterface($value);
            }

            throw new MappingException(sprintf(
                'Value at "%s" cannot be converted to %s',
                $path,
                $targetClass,
            ));
        }

        if (!is_string($value)) {
            throw new MappingException(sprintf(
                'Value at "%s" must be a date string to map to %s, got %s',
                $path,
                $targetClass,
                get_debug_type($value),
            ));
        }

        if ($format !== null) {
            $parsed = $targetClass::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();

            if (
                $parsed === false
                || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            ) {
                throw new MappingException(sprintf(
                    'Value at "%s" does not match date format "%s"',
                    $path,
                    $format,
                ));
            }

            if ($parsed->format($format) !== $value) {
                throw new MappingException(sprintf(
                    'Value at "%s" does not match date format "%s"',
                    $path,
                    $format,
                ));
            }

            return $parsed;
        }

        try {
            return new $targetClass($value);
        } catch (Throwable $exception) {
            throw new MappingException(
                sprintf('Unable to parse date value at "%s": %s', $path, $exception->getMessage()),
                0,
                $exception,
            );
        }
    }

    /**
     * @return class-string<DateTime>|class-string<DateTimeImmutable>
     */
    private function resolveDateTimeClass(string $name): string
    {
        if ($name === DateTimeInterface::class) {
            return DateTimeImmutable::class;
        }

        if ($name === DateTime::class || is_a($name, DateTime::class, true)) {
            return $name;
        }

        if ($name === DateTimeImmutable::class || is_a($name, DateTimeImmutable::class, true)) {
            return $name;
        }

        return DateTimeImmutable::class;
    }

    private function convertInt(mixed $value, string $path): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            if (is_finite($value) && floor($value) === $value && $value >= PHP_INT_MIN && $value <= PHP_INT_MAX) {
                return (int) $value;
            }

            throw new MappingException(sprintf(
                'Value at "%s" must be an integer, got non-integer float',
                $path,
            ));
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            $length = strlen($trimmed);

            if ($length > 0) {
                $sign = $trimmed[0];
                $offset = $sign === '+' || $sign === '-' ? 1 : 0;
                $digitsLength = $length - $offset;

                if ($digitsLength > 0) {
                    $digits = $offset === 1 ? substr($trimmed, 1) : $trimmed;

                    if (ctype_digit($digits)) {
                        if ($digits[0] === '0') {
                            if (ltrim($digits, '0') === '') {
                                return 0;
                            }
                        } else {
                            $int = (int) $trimmed;
                            if ((string) $int === ($sign === '+' ? $digits : $trimmed)) {
                                return $int;
                            }
                        }
                    }
                }
            }
        }

        throw new MappingException(sprintf(
            'Value at "%s" must be an integer, got %s',
            $path,
            get_debug_type($value),
        ));
    }

    private function convertFloat(mixed $value, string $path): float
    {
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;
            if (is_finite($float)) {
                return $float;
            }

            throw new MappingException(sprintf('Value at "%s" must be a finite float', $path));
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if (is_numeric($trimmed)) {
                $float = (float) $trimmed;
                if (is_finite($float)) {
                    return $float;
                }
            }
        }

        throw new MappingException(sprintf(
            'Value at "%s" must be a float, got %s',
            $path,
            get_debug_type($value),
        ));
    }

    private function convertString(mixed $value, string $path): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        throw new MappingException(sprintf(
            'Value at "%s" must be a string, got %s',
            $path,
            get_debug_type($value),
        ));
    }

    private function convertBool(mixed $value, string $path): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            if ($value === 1) {
                return true;
            }

            if ($value === 0) {
                return false;
            }
        }

        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if ($lower === 'true' || $lower === '1') {
                return true;
            }

            if ($lower === 'false' || $lower === '0') {
                return false;
            }
        }

        throw new MappingException(sprintf(
            'Value at "%s" must be a boolean, got %s',
            $path,
            get_debug_type($value),
        ));
    }

    private function convertLiteralBool(mixed $value, bool $expected, string $path): bool
    {
        $converted = $this->convertBool($value, $path);

        if ($converted !== $expected) {
            throw new MappingException(sprintf(
                'Value at "%s" must be %s',
                $path,
                $expected ? 'true' : 'false',
            ));
        }

        return $converted;
    }

    private function at(string $path): string
    {
        return $path === '' ? '' : sprintf(' at "%s"', $path);
    }
}
