<?php

declare(strict_types=1);

namespace Renesans\Serializer\Internal;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

/**
 * Resolves reflection types into denormalizer type descriptors.
 *
 * @internal
 */
final class DenormalizerTypeResolver
{
    /**
     * @return array{kind: string, typeName: string|null, allowsNull: bool, dateTarget: string|null}
     */
    public function describeType(?ReflectionType $type, ReflectionProperty $property): array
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
            $resolved = $this->resolveRelativeName($name, $property);
            if ($resolved === null) {
                return ['kind' => 'invalid_parent', 'typeName' => null, 'allowsNull' => $allowsNull, 'dateTarget' => null];
            }
            $name = $resolved;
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

    public function allowsNull(?ReflectionType $type): bool
    {
        if ($type === null) {
            return true;
        }

        if ($type instanceof ReflectionNamedType) {
            return $type->allowsNull() || $type->getName() === 'mixed';
        }

        return $type->allowsNull();
    }

    /**
     * @return class-string<DateTime>|class-string<DateTimeImmutable>
     */
    public function resolveDateTimeClass(string $name): string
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

    /**
     * Resolves self/static/parent relative type names; null means parent is missing.
     */
    public function resolveRelativeName(string $name, ReflectionProperty $property): ?string
    {
        $lower = strtolower($name);

        if ($lower === 'parent') {
            $parent = $property->getDeclaringClass()->getParentClass();
            if ($parent === false) {
                return null;
            }

            return $parent->getName();
        }

        if ($lower === 'self' || $lower === 'static') {
            return $property->getDeclaringClass()->getName();
        }

        return $name;
    }
}
