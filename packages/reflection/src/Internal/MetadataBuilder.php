<?php

declare(strict_types=1);

namespace Renesans\Reflection\Internal;

use ReflectionClass;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Renesans\Reflection\AttributeMetadata;
use Renesans\Reflection\ClassMetadata;
use Renesans\Reflection\FunctionMetadata;
use Renesans\Reflection\MethodMetadata;
use Renesans\Reflection\ParameterMetadata;
use Renesans\Reflection\PropertyMetadata;
use Renesans\Reflection\TypeMetadata;
use Throwable;

final class MetadataBuilder
{
    /**
     * @param ReflectionClass<object> $reflection
     */
    public static function buildClass(ReflectionClass $reflection): ClassMetadata
    {
        $name = $reflection->getName();
        $namespace = $reflection->getNamespaceName();

        $constructor = null;
        $constructorReflection = $reflection->getConstructor();
        if ($constructorReflection !== null) {
            $constructor = self::buildMethod($constructorReflection);
        }

        $methods = [];
        foreach ($reflection->getMethods() as $methodReflection) {
            if ($methodReflection->getDeclaringClass()->getName() !== $name) {
                continue;
            }
            $methodName = $methodReflection->getName();
            if ($methodReflection->isConstructor() && $constructor !== null) {
                $methods[$methodName] = $constructor;
                continue;
            }
            $methods[$methodName] = self::buildMethod($methodReflection);
        }

        $properties = [];
        foreach ($reflection->getProperties() as $propertyReflection) {
            if ($propertyReflection->getDeclaringClass()->getName() !== $name) {
                continue;
            }
            $properties[$propertyReflection->getName()] = self::buildProperty($propertyReflection);
        }

        $parentReflection = $reflection->getParentClass();
        $interfaces = [];
        foreach ($reflection->getInterfaceNames() as $interface) {
            $interfaces[] = $interface;
        }

        $traits = [];
        foreach ($reflection->getTraitNames() as $trait) {
            $traits[] = $trait;
        }

        return new ClassMetadata(
            $name,
            $namespace === '' ? null : $namespace,
            $reflection->getShortName(),
            $reflection->getFileName(),
            $reflection->isAbstract(),
            $reflection->isFinal(),
            $reflection->isInterface(),
            $reflection->isTrait(),
            $reflection->isEnum(),
            $reflection->isInstantiable(),
            $parentReflection !== false ? $parentReflection->getName() : null,
            $interfaces,
            $traits,
            $constructor,
            $methods,
            $properties,
            self::buildAttributes($reflection->getAttributes()),
        );
    }

    public static function buildMethod(ReflectionMethod $reflection): MethodMetadata
    {
        $declaringClass = $reflection->getDeclaringClass();
        $className = $declaringClass->getName();
        $parentReflection = $declaringClass->getParentClass();
        $parentClass = $parentReflection !== false ? $parentReflection->getName() : null;
        $classLower = strtolower($className);
        $parentLower = $parentClass !== null ? strtolower($parentClass) : null;
        $parameterReflections = $reflection->getParameters();
        $returnType = $reflection->getReturnType();

        $rawTypes = null;
        $needsRaw = self::referencesClass($returnType, $classLower, $parentLower);
        if (!$needsRaw) {
            foreach ($parameterReflections as $parameterReflection) {
                if (self::referencesClass($parameterReflection->getType(), $classLower, $parentLower)) {
                    $needsRaw = true;
                    break;
                }
            }
        }

        if ($needsRaw) {
            $rawTypes = SourceTypeResolver::methodSignatureTypes($reflection);
        }

        $parameters = [];
        foreach ($parameterReflections as $position => $parameterReflection) {
            $rawParameter = $rawTypes['parameters'][$position] ?? null;
            $parameters[] = self::buildParameter($parameterReflection, $position, $rawParameter, $className, $parentClass);
        }

        return new MethodMetadata(
            $reflection->getName(),
            $className,
            $reflection->isPublic(),
            $reflection->isProtected(),
            $reflection->isPrivate(),
            $reflection->isStatic(),
            $reflection->isAbstract(),
            $reflection->isFinal(),
            $parameters,
            self::buildType($returnType, $rawTypes['return'] ?? null, $className, $parentClass),
            self::buildAttributes($reflection->getAttributes()),
            $reflection->isConstructor(),
            $reflection->returnsReference(),
        );
    }

    public static function buildProperty(ReflectionProperty $reflection): PropertyMetadata
    {
        $hasDefaultValue = $reflection->hasDefaultValue();
        $defaultValue = null;
        if ($hasDefaultValue) {
            try {
                $defaultValue = $reflection->getDefaultValue();
            } catch (Throwable) {
                $hasDefaultValue = false;
            }
        }

        $isPromoted = $reflection->isPromoted();
        if ($isPromoted && !$hasDefaultValue) {
            foreach (self::constructorParameters($reflection->getDeclaringClass()) as $parameter) {
                if ($parameter->getName() !== $reflection->getName()) {
                    continue;
                }
                if ($parameter->isDefaultValueAvailable()) {
                    try {
                        $defaultValue = $parameter->getDefaultValue();
                        $hasDefaultValue = true;
                    } catch (Throwable) {
                        $hasDefaultValue = false;
                    }
                }
                break;
            }
        }

        $declaringClass = $reflection->getDeclaringClass();
        $className = $declaringClass->getName();
        $parentReflection = $declaringClass->getParentClass();
        $parentClass = $parentReflection !== false ? $parentReflection->getName() : null;
        $classLower = strtolower($className);
        $parentLower = $parentClass !== null ? strtolower($parentClass) : null;

        $rawType = null;
        if (self::referencesClass($reflection->getType(), $classLower, $parentLower)) {
            if ($isPromoted) {
                $rawType = self::promotedPropertyRawType($reflection, $className, $classLower, $parentLower);
            } else {
                $rawType = SourceTypeResolver::propertyTypeRaw($reflection);
            }
        }

        return new PropertyMetadata(
            $reflection->getName(),
            $className,
            $reflection->isPublic(),
            $reflection->isProtected(),
            $reflection->isPrivate(),
            $reflection->isStatic(),
            $reflection->isReadonly(),
            $isPromoted,
            self::buildType($reflection->getType(), $rawType, $className, $parentClass),
            $hasDefaultValue,
            $defaultValue,
            self::buildAttributes($reflection->getAttributes()),
        );
    }

    public static function buildFunction(ReflectionFunction $reflection): FunctionMetadata
    {
        $parameters = [];
        foreach ($reflection->getParameters() as $position => $parameterReflection) {
            $parameters[] = self::buildParameter($parameterReflection, $position);
        }

        $namespace = $reflection->getNamespaceName();

        return new FunctionMetadata(
            $reflection->getName(),
            $namespace === '' ? null : $namespace,
            $reflection->getShortName(),
            $parameters,
            self::buildType($reflection->getReturnType()),
            self::buildAttributes($reflection->getAttributes()),
        );
    }

    private static function buildParameter(
        ReflectionParameter $reflection,
        int $position,
        ?string $rawType = null,
        ?string $className = null,
        ?string $parentClass = null,
    ): ParameterMetadata {
        $hasDefaultValue = $reflection->isDefaultValueAvailable();
        $defaultValue = null;
        if ($hasDefaultValue) {
            try {
                $defaultValue = $reflection->getDefaultValue();
            } catch (Throwable) {
                $hasDefaultValue = false;
            }
        }

        return new ParameterMetadata(
            $reflection->getName(),
            $position,
            self::buildType($reflection->getType(), $rawType, $className, $parentClass),
            $reflection->allowsNull(),
            $reflection->isOptional(),
            $reflection->isVariadic(),
            $reflection->isPromoted(),
            $hasDefaultValue,
            $defaultValue,
            self::buildAttributes($reflection->getAttributes()),
        );
    }

    private static function buildType(
        ?ReflectionType $type,
        ?string $rawType = null,
        ?string $className = null,
        ?string $parentClass = null,
    ): ?TypeMetadata {
        if ($type === null) {
            return null;
        }

        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();
            if ($rawType !== null) {
                $lowerName = strtolower($name);
                if ($className !== null && $lowerName === strtolower($className) && self::rawHasKeyword($rawType, 'self')) {
                    $name = 'self';
                } elseif ($parentClass !== null && $lowerName === strtolower($parentClass) && self::rawHasKeyword($rawType, 'parent')) {
                    $name = 'parent';
                }
            }

            $lowerName = strtolower($name);
            $isBuiltin = $type->isBuiltin();
            if (in_array($lowerName, ['true', 'false', 'null', 'mixed', 'void', 'never'], true)) {
                $isBuiltin = true;
            } elseif (in_array($lowerName, ['self', 'parent', 'static'], true)) {
                $isBuiltin = false;
            }

            return new TypeMetadata(
                'named',
                $name,
                $isBuiltin,
                $type->allowsNull(),
            );
        }

        if ($type instanceof ReflectionUnionType) {
            $members = [];
            foreach ($type->getTypes() as $member) {
                $memberMetadata = self::buildType($member, $rawType, $className, $parentClass);
                if ($memberMetadata !== null) {
                    $members[] = $memberMetadata;
                }
            }

            return new TypeMetadata(
                'union',
                null,
                false,
                $type->allowsNull(),
                $members,
            );
        }

        if ($type instanceof ReflectionIntersectionType) {
            $members = [];
            foreach ($type->getTypes() as $member) {
                $memberMetadata = self::buildType($member, $rawType, $className, $parentClass);
                if ($memberMetadata !== null) {
                    $members[] = $memberMetadata;
                }
            }

            return new TypeMetadata(
                'intersection',
                null,
                false,
                $type->allowsNull(),
                $members,
            );
        }

        return null;
    }

    /**
     * @param list<\ReflectionAttribute<object>> $attributes
     * @return list<AttributeMetadata>
     */
    private static function buildAttributes(array $attributes): array
    {
        $result = [];
        foreach ($attributes as $attribute) {
            $result[] = new AttributeMetadata($attribute->getName(), $attribute->getArguments());
        }

        return $result;
    }

    /**
     * @param ReflectionClass<object> $class
     * @return list<ReflectionParameter>
     */
    private static function constructorParameters(ReflectionClass $class): array
    {
        $constructor = $class->getConstructor();
        if ($constructor === null) {
            return [];
        }

        $parameters = [];
        foreach ($constructor->getParameters() as $parameter) {
            $parameters[] = $parameter;
        }

        return $parameters;
    }

    private static function promotedPropertyRawType(
        ReflectionProperty $property,
        string $className,
        string $classLower,
        ?string $parentLower,
    ): ?string {
        $constructor = $property->getDeclaringClass()->getConstructor();
        if ($constructor === null) {
            return null;
        }

        if (!self::referencesClass($property->getType(), $classLower, $parentLower)) {
            return null;
        }

        $rawTypes = SourceTypeResolver::methodSignatureTypes($constructor);
        foreach ($constructor->getParameters() as $position => $parameter) {
            if ($parameter->getName() === $property->getName()) {
                return $rawTypes['parameters'][$position] ?? null;
            }
        }

        return null;
    }

    private static function referencesClass(?ReflectionType $type, string $classLower, ?string $parentLower): bool
    {
        if ($type === null) {
            return false;
        }

        if ($type instanceof ReflectionNamedType) {
            $name = strtolower($type->getName());
            if ($name === $classLower) {
                return true;
            }

            return $parentLower !== null && $name === $parentLower;
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                if (self::referencesClass($member, $classLower, $parentLower)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function rawHasKeyword(string $rawType, string $keyword): bool
    {
        return preg_match('/(?<![\\\\\w])' . $keyword . '(?![\\\\\w])/i', $rawType) === 1;
    }
}
