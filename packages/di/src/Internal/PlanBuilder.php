<?php

declare(strict_types=1);

namespace Renesans\DI\Internal;

use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Renesans\DI\Attribute\Inject;
use Renesans\Reflection\AttributeMetadata;
use Renesans\Reflection\ParameterMetadata;
use Renesans\Reflection\TypeMetadata;

final class PlanBuilder
{
    /** @var list<string> */
    private const NATIVE_BUILTINS = [
        'mixed',
        'void',
        'never',
        'null',
        'false',
        'true',
        'int',
        'float',
        'string',
        'bool',
        'array',
        'object',
        'callable',
        'iterable',
    ];

    /**
     * @param list<ParameterMetadata> $parameters
     * @return list<ParameterDescriptor>
     */
    public function fromMetadata(array $parameters, ?string $declaringClass, ?string $parentClass): array
    {
        $plan = [];

        foreach ($parameters as $parameter) {
            $plan[] = $this->descriptorFromMetadata($parameter, $declaringClass, $parentClass);
        }

        return $plan;
    }

    /**
     * @return list<ParameterDescriptor>
     */
    public function fromClosure(\Closure $closure): array
    {
        $reflection = new ReflectionFunction($closure);
        $scope = $reflection->getClosureScopeClass();
        $declaringClass = $scope?->getName();
        $parentClass = null;

        if ($scope !== null) {
            $parent = $scope->getParentClass();
            if ($parent !== false) {
                $parentClass = $parent->getName();
            }
        }

        $plan = [];

        foreach ($reflection->getParameters() as $parameter) {
            $plan[] = $this->descriptorFromNative($parameter, $declaringClass, $parentClass);
        }

        return $plan;
    }

    private function descriptorFromMetadata(
        ParameterMetadata $parameter,
        ?string $declaringClass,
        ?string $parentClass,
    ): ParameterDescriptor {
        [$kind, $candidates] = $this->classifyMetadataType($parameter->type, $declaringClass, $parentClass);
        $allowsNull = $parameter->type !== null && ($parameter->allowsNull || $parameter->type->allowsNull);

        return new ParameterDescriptor(
            $parameter->name,
            $parameter->isVariadic,
            $parameter->hasDefaultValue,
            $parameter->defaultValue,
            $allowsNull,
            $kind,
            $candidates,
            $this->extractInjectId($parameter->attributes),
        );
    }

    /**
     * @param list<AttributeMetadata> $attributes
     */
    private function extractInjectId(array $attributes): ?string
    {
        foreach ($attributes as $attribute) {
            if (strcasecmp($attribute->name, Inject::class) !== 0) {
                continue;
            }

            $id = $attribute->getArgument('id');

            if ($id === null) {
                $id = $attribute->getArgument(0);
            }

            return $id !== null ? (string) $id : null;
        }

        return null;
    }

    /**
     * @return array{0: int, 1: list<string>}
     */
    private function classifyMetadataType(
        ?TypeMetadata $type,
        ?string $declaringClass,
        ?string $parentClass,
    ): array {
        if ($type === null) {
            return [ParameterDescriptor::TYPE_NONE, []];
        }

        if ($type->kind === 'intersection') {
            return [ParameterDescriptor::TYPE_INTERSECTION, []];
        }

        if ($type->kind === 'named') {
            $name = $type->name;

            if ($name === null || $type->isBuiltin) {
                return [ParameterDescriptor::TYPE_BUILTIN, []];
            }

            $lower = strtolower($name);

            if ($lower === 'self' || $lower === 'static') {
                return [
                    ParameterDescriptor::TYPE_CLASS,
                    $declaringClass !== null ? [$declaringClass] : [],
                ];
            }

            if ($lower === 'parent') {
                return [
                    ParameterDescriptor::TYPE_CLASS,
                    $parentClass !== null ? [$parentClass] : [],
                ];
            }

            return [ParameterDescriptor::TYPE_CLASS, [$name]];
        }

        $candidates = [];

        foreach ($type->members as $member) {
            foreach ($this->metadataClassCandidates($member, $declaringClass, $parentClass) as $candidate) {
                $candidates[] = $candidate;
            }
        }

        return [ParameterDescriptor::TYPE_UNION, array_values(array_unique($candidates))];
    }

    /**
     * @return list<string>
     */
    private function metadataClassCandidates(
        TypeMetadata $member,
        ?string $declaringClass,
        ?string $parentClass,
    ): array {
        if ($member->kind !== 'named') {
            $candidates = [];

            foreach ($member->members as $nested) {
                foreach ($this->metadataClassCandidates($nested, $declaringClass, $parentClass) as $candidate) {
                    $candidates[] = $candidate;
                }
            }

            return $candidates;
        }

        $name = $member->name;

        if ($name === null || $member->isBuiltin) {
            return [];
        }

        $lower = strtolower($name);

        if ($lower === 'self' || $lower === 'static') {
            return $declaringClass !== null ? [$declaringClass] : [];
        }

        if ($lower === 'parent') {
            return $parentClass !== null ? [$parentClass] : [];
        }

        return [$name];
    }

    private function descriptorFromNative(
        ReflectionParameter $parameter,
        ?string $declaringClass,
        ?string $parentClass,
    ): ParameterDescriptor {
        $injectId = null;

        foreach ($parameter->getAttributes(Inject::class) as $attribute) {
            $arguments = $attribute->getArguments();

            if (array_key_exists('id', $arguments)) {
                $id = $arguments['id'];
            } elseif (array_key_exists(0, $arguments)) {
                $id = $arguments[0];
            } else {
                $id = null;
            }

            $injectId = $id !== null ? (string) $id : null;
            break;
        }

        $type = $parameter->getType();
        [$kind, $candidates] = $this->classifyNativeType($type, $declaringClass, $parentClass);
        $hasDefault = $parameter->isDefaultValueAvailable();
        $defaultValue = $hasDefault ? $parameter->getDefaultValue() : null;

        return new ParameterDescriptor(
            $parameter->getName(),
            $parameter->isVariadic(),
            $hasDefault,
            $defaultValue,
            $type !== null && $parameter->allowsNull(),
            $kind,
            $candidates,
            $injectId,
        );
    }

    /**
     * @return array{0: int, 1: list<string>}
     */
    private function classifyNativeType(
        ?ReflectionType $type,
        ?string $declaringClass,
        ?string $parentClass,
    ): array {
        if ($type === null) {
            return [ParameterDescriptor::TYPE_NONE, []];
        }

        if ($type instanceof ReflectionIntersectionType) {
            return [ParameterDescriptor::TYPE_INTERSECTION, []];
        }

        if ($type instanceof ReflectionUnionType) {
            $candidates = [];

            foreach ($type->getTypes() as $member) {
                foreach ($this->nativeClassCandidates($member, $declaringClass, $parentClass) as $candidate) {
                    $candidates[] = $candidate;
                }
            }

            return [ParameterDescriptor::TYPE_UNION, array_values(array_unique($candidates))];
        }

        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();
            $lower = strtolower($name);

            if ($type->isBuiltin() || in_array($lower, self::NATIVE_BUILTINS, true)) {
                return [ParameterDescriptor::TYPE_BUILTIN, []];
            }

            if ($lower === 'self' || $lower === 'static') {
                return [
                    ParameterDescriptor::TYPE_CLASS,
                    $declaringClass !== null ? [$declaringClass] : [],
                ];
            }

            if ($lower === 'parent') {
                return [
                    ParameterDescriptor::TYPE_CLASS,
                    $parentClass !== null ? [$parentClass] : [],
                ];
            }

            return [ParameterDescriptor::TYPE_CLASS, [$name]];
        }

        return [ParameterDescriptor::TYPE_NONE, []];
    }

    /**
     * @return list<string>
     */
    private function nativeClassCandidates(
        ReflectionType $member,
        ?string $declaringClass,
        ?string $parentClass,
    ): array {
        if ($member instanceof ReflectionUnionType || $member instanceof ReflectionIntersectionType) {
            $candidates = [];

            foreach ($member->getTypes() as $nested) {
                foreach ($this->nativeClassCandidates($nested, $declaringClass, $parentClass) as $candidate) {
                    $candidates[] = $candidate;
                }
            }

            return $candidates;
        }

        if (!$member instanceof ReflectionNamedType) {
            return [];
        }

        $name = $member->getName();
        $lower = strtolower($name);

        if ($member->isBuiltin() || in_array($lower, self::NATIVE_BUILTINS, true)) {
            return [];
        }

        if ($lower === 'self' || $lower === 'static') {
            return $declaringClass !== null ? [$declaringClass] : [];
        }

        if ($lower === 'parent') {
            return $parentClass !== null ? [$parentClass] : [];
        }

        return [$name];
    }
}
