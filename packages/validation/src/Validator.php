<?php

declare(strict_types=1);

namespace Renesans\Validation;

use Closure;
use InvalidArgumentException;
use Renesans\Reflection\ReflectionCache;
use Renesans\Validation\Attribute\Groups;
use Renesans\Validation\Attribute\Nullable;
use Renesans\Validation\Attribute\Valid;
use Renesans\Validation\Internal\CallableMessageTranslator;
use Renesans\Validation\Internal\CallablePresenceChecker;
use Renesans\Validation\Internal\Path;

final class Validator
{
    /** @var array<string, array{properties: list<array{name: string, public: bool, getter: Closure, constraints: list<ConstraintInterface>, valid: bool, nullable: bool, groups: array<string, true>}>, classConstraints: list<ConstraintInterface>}> */
    private array $metadata = [];

    private readonly ReflectionCache $reflection;

    private static ?ReflectionCache $defaultReflection = null;

    /** @var \WeakMap<ReflectionCache, array<string, array{properties: list<array{name: string, public: bool, getter: Closure, constraints: list<ConstraintInterface>, valid: bool, nullable: bool, groups: array<string, true>}>, classConstraints: list<ConstraintInterface>}>>|null */
    private static ?\WeakMap $metadataByReflection = null;

    private readonly ?MessageTranslatorInterface $messageTranslator;

    private readonly ?PresenceCheckerInterface $presenceChecker;

    public function __construct(
        ?ReflectionCache $reflection = null,
        MessageTranslatorInterface|callable|null $translator = null,
        PresenceCheckerInterface|callable|null $presenceChecker = null,
    ) {
        $this->reflection = $reflection ?? (self::$defaultReflection ??= new ReflectionCache());
        $this->messageTranslator = self::normalizeTranslator($translator);
        $this->presenceChecker = self::normalizePresenceChecker($presenceChecker);
    }

    /**
     * @param list<string>|null $groups
     */
    public function validate(object $object, ?array $groups = null): ValidationResult
    {
        $context = new ValidationContext($object, $groups);
        $visited = [];
        $groupSet = $groups === null || $groups === [] ? null : array_fill_keys($groups, true);
        $this->configureContext($context, $groups, $groupSet, $visited);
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
        $this->configureContext($context, $groups, $groupSet, $visited);
        foreach ($list as $constraint) {
            $constraint->validate($value, $path, $context);
        }

        return new ValidationResult($context->getViolations());
    }

    /**
     * @param list<string>|null $groups
     * @param array<string, true>|null $groupSet
     * @param array<int, true> $visited
     */
    private function configureContext(
        ValidationContext $context,
        ?array $groups,
        ?array $groupSet,
        array &$visited,
    ): void {
        $context->setMessageTranslator($this->messageTranslator);
        $context->setPresenceChecker($this->presenceChecker);
        $context->setPathResolver(
            fn (string $path): array => $this->resolvePathValue($context->getRoot(), $path),
        );
        $context->setNestedValidator(
            function (mixed $value, string $path) use ($context, $groups, $groupSet, &$visited): void {
                $this->validateValidValue($value, $path, $context, $groups, $groupSet, $visited);
            },
        );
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

            if ($value === null && $property['nullable']) {
                continue;
            }

            foreach ($property['constraints'] as $constraint) {
                $constraint->validate($value, $path, $context);
            }

            if ($property['valid']) {
                $context->validateNested($value, $path);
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
                $elementPath = Path::append($path, $key);
                if (is_object($item) || is_iterable($item)) {
                    $this->validateValidValue($item, $elementPath, $context, $groups, $groupSet, $visited);
                }
            }
        }
    }

    /**
     * @return array{found: bool, value: mixed}
     */
    private function resolvePathValue(mixed $root, string $path): array
    {
        $current = $root;

        foreach (Path::segments($path) as $segment) {
            if (is_array($current)) {
                $key = self::arrayKey($segment);
                if (!array_key_exists($key, $current)) {
                    return ['found' => false, 'value' => null];
                }

                $current = $current[$key];
                continue;
            }

            if (is_object($current)) {
                $resolved = $this->readObjectProperty($current, $segment);
                if (!$resolved['found']) {
                    return ['found' => false, 'value' => null];
                }

                $current = $resolved['value'];
                continue;
            }

            return ['found' => false, 'value' => null];
        }

        return ['found' => true, 'value' => $current];
    }

    /**
     * @return array{found: bool, value: mixed}
     */
    private function readObjectProperty(object $object, string $name): array
    {
        $metadata = $this->metadataFor($object::class);
        foreach ($metadata['properties'] as $property) {
            if ($property['name'] !== $name) {
                continue;
            }

            $value = $property['public']
                ? $object->{$property['name']} ?? null
                : ($property['getter'])($object);

            return ['found' => true, 'value' => $value];
        }

        $publicProperties = get_object_vars($object);
        if (array_key_exists($name, $publicProperties)) {
            return ['found' => true, 'value' => $publicProperties[$name]];
        }

        return ['found' => false, 'value' => null];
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
     * @return array{properties: list<array{name: string, public: bool, getter: Closure, constraints: list<ConstraintInterface>, valid: bool, nullable: bool, groups: array<string, true>}>, classConstraints: list<ConstraintInterface>}
     */
    private function metadataFor(string $class): array
    {
        if (isset($this->metadata[$class])) {
            return $this->metadata[$class];
        }

        self::$metadataByReflection ??= new \WeakMap();
        $cache = self::$metadataByReflection[$this->reflection] ?? [];

        if (isset($cache[$class])) {
            return $this->metadata[$class] = $cache[$class];
        }

        $hierarchy = [];
        $current = $this->reflection->class($class);

        while (true) {
            array_unshift($hierarchy, $current);

            if ($current->parent === null) {
                break;
            }

            try {
                $current = $this->reflection->class($current->parent);
            } catch (\Throwable) {
                break;
            }
        }

        $properties = [];
        foreach ($hierarchy as $currentClass) {
            foreach ($currentClass->properties as $property) {
                if ($property->isStatic) {
                    continue;
                }

                $constraints = [];
                $valid = false;
                $nullable = false;
                $groups = [];

                foreach ($property->attributes as $attributeMetadata) {
                    $attributeName = ltrim($attributeMetadata->name, '\\');

                    if ($attributeName === Valid::class) {
                        $valid = true;

                        continue;
                    }

                    if ($attributeName === Nullable::class) {
                        $nullable = true;

                        continue;
                    }

                    if ($attributeName === Groups::class) {
                        $instance = $attributeMetadata->instantiate();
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

                    $instance = $attributeMetadata->instantiate();
                    if ($instance instanceof ConstraintInterface) {
                        $constraints[] = $instance;
                    }
                }

                $name = $property->name;
                $declaring = $property->declaringClass;

                if (!class_exists($declaring)) {
                    continue;
                }

                $properties[] = [
                    'name' => $name,
                    'public' => $property->isPublic,
                    'getter' => Closure::bind(
                        static function (object $object) use ($name): mixed {
                            return $object->$name ?? null;
                        },
                        null,
                        $declaring,
                    ),
                    'constraints' => $constraints,
                    'valid' => $valid,
                    'nullable' => $nullable,
                    'groups' => $groups,
                ];
            }
        }

        $classConstraints = [];
        $classMetadata = $this->reflection->class($class);

        foreach ($classMetadata->attributes as $attributeMetadata) {
            $attributeName = ltrim($attributeMetadata->name, '\\');

            if (!class_exists($attributeName) || !is_a($attributeName, ConstraintInterface::class, true)) {
                continue;
            }

            $instance = $attributeMetadata->instantiate();
            if ($instance instanceof ConstraintInterface) {
                $classConstraints[] = $instance;
            }
        }

        $metadata = [
            'properties' => $properties,
            'classConstraints' => $classConstraints,
        ];
        $cache[$class] = $metadata;
        self::$metadataByReflection[$this->reflection] = $cache;
        $this->metadata[$class] = $metadata;

        return $metadata;
    }

    private static function normalizeTranslator(
        MessageTranslatorInterface|callable|null $translator,
    ): ?MessageTranslatorInterface {
        if ($translator === null || $translator instanceof MessageTranslatorInterface) {
            return $translator;
        }

        return new CallableMessageTranslator($translator);
    }

    private static function normalizePresenceChecker(
        PresenceCheckerInterface|callable|null $checker,
    ): ?PresenceCheckerInterface {
        if ($checker === null || $checker instanceof PresenceCheckerInterface) {
            return $checker;
        }

        return new CallablePresenceChecker($checker);
    }

    private static function arrayKey(string $segment): string|int
    {
        if ($segment !== '' && ctype_digit($segment) && (string) (int) $segment === $segment) {
            return (int) $segment;
        }

        return $segment;
    }
}
