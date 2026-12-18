<?php

declare(strict_types=1);

namespace Renesans\Validation;

use Closure;
use InvalidArgumentException;
use ReflectionClass;
use Renesans\Reflection\ReflectionCache;
use Renesans\Validation\Attribute\Groups;
use Renesans\Validation\Attribute\Valid;

final class Validator
{
    /** @var array<string, array{properties: list<array{name: string, public: bool, getter: Closure, constraints: list<ConstraintInterface>, valid: bool, groups: array<string, true>}>, classConstraints: list<ConstraintInterface>}> */
    private array $metadata = [];

    public function __construct(
        private readonly ?ReflectionCache $reflection = null,
    ) {
    }

    /**
     * @param list<string>|null $groups
     */
    public function validate(object $object, ?array $groups = null): ValidationResult
    {
        $context = new ValidationContext($object, $groups);
        $visited = [];
        $groupSet = $groups === null || $groups === [] ? null : array_fill_keys($groups, true);
        $this->validateObject($object, '', $context, $groups, $groupSet, $visited);

        return new ValidationResult($context->getViolations());
    }

    /**
     * @param list<string>|null $groups
     */
    public function validateOrThrow(object $object, ?array $groups = null): void
    {
        $result = $this->validate($object, $groups);
        if (!$result->isValid()) {
            throw new ValidationException($result);
        }
    }

    /**
     * @param ConstraintInterface|array<int, mixed> $constraints
     * @param list<string>|null $groups
     */
    public function validateValue(
        mixed $value,
        ConstraintInterface|array $constraints,
        string $path = '',
        ?array $groups = null,
    ): ValidationResult {
        $list = [];
        if ($constraints instanceof ConstraintInterface) {
            $list[] = $constraints;
        } else {
            foreach ($constraints as $constraint) {
                if (!$constraint instanceof ConstraintInterface) {
                    throw new InvalidArgumentException('Constraints must implement ConstraintInterface');
                }

                $list[] = $constraint;
            }
        }

        $context = new ValidationContext($value, $groups);
        $visited = [];
        $groupSet = $groups === null || $groups === [] ? null : array_fill_keys($groups, true);
        foreach ($list as $constraint) {
            if ($constraint instanceof Valid) {
                $this->validateValidValue($value, $path, $context, $groups, $groupSet, $visited);

                continue;
            }

            $constraint->validate($value, $path, $context);
        }

        return new ValidationResult($context->getViolations());
    }

    /**
     * @param list<string>|null $groups
     * @param array<string, true>|null $groupSet
     * @param array<int, true> $visited
     */
    private function validateObject(
        object $object,
        string $prefix,
        ValidationContext $context,
        ?array $groups,
        ?array $groupSet,
        array &$visited,
    ): void {
        $id = spl_object_id($object);
        if (isset($visited[$id])) {
            return;
        }

        $visited[$id] = true;
        $metadata = $this->metadataFor($object::class);

        foreach ($metadata['properties'] as $property) {
            if ($groupSet !== null && $property['groups'] !== [] && !$this->intersectsGroups($property['groups'], $groupSet)) {
                continue;
            }

            $path = $prefix === '' ? $property['name'] : $prefix . '.' . $property['name'];
            $value = $property['public']
                ? $object->{$property['name']} ?? null
                : ($property['getter'])($object);

            foreach ($property['constraints'] as $constraint) {
                $constraint->validate($value, $path, $context);
            }

            if ($property['valid']) {
                $this->validateValidValue($value, $path, $context, $groups, $groupSet, $visited);
            }
        }

        foreach ($metadata['classConstraints'] as $constraint) {
            $constraint->validate($object, $prefix, $context);
        }

        unset($visited[$id]);
    }

    /**
     * @param list<string>|null $groups
     * @param array<string, true>|null $groupSet
     * @param array<int, true> $visited
     */
    private function validateValidValue(
        mixed $value,
        string $path,
        ValidationContext $context,
        ?array $groups,
        ?array $groupSet,
        array &$visited,
    ): void {
        if (is_object($value)) {
            $this->validateObject($value, $path, $context, $groups, $groupSet, $visited);

            return;
        }

        if (is_iterable($value)) {
            foreach ($value as $key => $item) {
                if (is_object($item)) {
                    $elementPath = $path . '[' . (string) $key . ']';
                    $this->validateObject($item, $elementPath, $context, $groups, $groupSet, $visited);
                }
            }
        }
    }

    /**
     * @param array<string, true> $propertyGroups
     * @param array<string, true> $requestedGroups
     */
    private function intersectsGroups(array $propertyGroups, array $requestedGroups): bool
    {
        foreach ($propertyGroups as $group => $_) {
            if (isset($requestedGroups[$group])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param class-string $class
     * @return array{properties: list<array{name: string, public: bool, getter: Closure, constraints: list<ConstraintInterface>, valid: bool, groups: array<string, true>}>, classConstraints: list<ConstraintInterface>}
     */
    private function metadataFor(string $class): array
    {
        if (isset($this->metadata[$class])) {
            return $this->metadata[$class];
        }

        $hierarchy = [];
        $current = new ReflectionClass($class);
        while ($current !== false) {
            array_unshift($hierarchy, $current);
            $current = $current->getParentClass();
        }

        $properties = [];
        foreach ($hierarchy as $currentClass) {
            $currentName = $currentClass->getName();
            foreach ($currentClass->getProperties() as $reflection) {
                if ($reflection->isStatic() || $reflection->getDeclaringClass()->getName() !== $currentName) {
                    continue;
                }

                $constraints = [];
                $valid = false;
                $groups = [];

                foreach ($reflection->getAttributes() as $attribute) {
                    $attributeName = $attribute->getName();
                    if ($attributeName === Valid::class) {
                        $valid = true;

                        continue;
                    }

                    if ($attributeName === Groups::class) {
                        $instance = $attribute->newInstance();
                        if ($instance instanceof Groups) {
                            foreach ($instance->groups as $group) {
                                $groups[$group] = true;
                            }
                        }

                        continue;
                    }

                    if (!class_exists($attributeName) || !is_a($attributeName, ConstraintInterface::class, true)) {
                        continue;
                    }

                    $instance = $attribute->newInstance();
                    if ($instance instanceof ConstraintInterface) {
                        $constraints[] = $instance;
                    }
                }

                $name = $reflection->getName();
                $declaring = $reflection->getDeclaringClass()->getName();
                $properties[] = [
                    'name' => $name,
                    'public' => $reflection->isPublic(),
                    'getter' => Closure::bind(
                        static function (object $object) use ($name): mixed {
                            return $object->$name ?? null;
                        },
                        null,
                        $declaring,
                    ),
                    'constraints' => $constraints,
                    'valid' => $valid,
                    'groups' => $groups,
                ];
            }
        }

        $classConstraints = [];
        $reflectionClass = new ReflectionClass($class);
        foreach ($reflectionClass->getAttributes() as $attribute) {
            $attributeName = $attribute->getName();
            if (!class_exists($attributeName) || !is_a($attributeName, ConstraintInterface::class, true)) {
                continue;
            }

            $instance = $attribute->newInstance();
            if ($instance instanceof ConstraintInterface) {
                $classConstraints[] = $instance;
            }
        }

        $metadata = [
            'properties' => $properties,
            'classConstraints' => $classConstraints,
        ];
        $this->metadata[$class] = $metadata;

        return $metadata;
    }
}
