<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Closure;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Renesans\Orm\Exception\OrmException;
use Throwable;

final class ReflectionHelper
{
    /** @var array<string, array<string, ReflectionProperty>> */
    private static array $properties = [];

    /** @var array<string, ReflectionClass<object>> */
    private static array $classes = [];

    /** @var array<string, bool> */
    private static array $instantiable = [];

    /** @var array<string, bool> */
    private static array $final = [];

    /** @var array<string, array<string, Closure>> */
    private static array $readers = [];

    /** @var array<string, array<string, Closure>> */
    private static array $writers = [];

    public static function getProperty(string $class, string $property): ?ReflectionProperty
    {
        $key = strtolower($class);

        if (!isset(self::$properties[$key])) {
            self::loadProperties($key, $class);
        }

        return self::$properties[$key][$property] ?? null;
    }

    public static function read(object $entity, string $property, mixed $default = null): mixed
    {
        if (str_contains($property, '.')) {
            $segments = explode('.', $property);
            $leaf = (string) array_pop($segments);
            $current = $entity;

            foreach ($segments as $segment) {
                $value = self::read($current, $segment, null);

                if (!is_object($value)) {
                    return $default;
                }

                $current = $value;
            }

            return self::read($current, $leaf, $default);
        }

        $key = strtolower($entity::class);

        if (!isset(self::$properties[$key])) {
            self::loadProperties($key, $entity::class);
        }

        $reader = self::$readers[$key][$property] ?? null;

        if ($reader !== null) {
            try {
                return $reader($entity);
            } catch (Throwable) {
                return $default;
            }
        }

        $reflection = self::$properties[$key][$property] ?? null;

        if ($reflection === null) {
            return $default;
        }

        try {
            if (!$reflection->isInitialized($entity)) {
                return $default;
            }

            return $reflection->getValue($entity);
        } catch (Throwable) {
            return $default;
        }
    }

    public static function write(object $entity, string $property, mixed $value): void
    {
        if (str_contains($property, '.')) {
            $segments = explode('.', $property);
            $leaf = (string) array_pop($segments);
            $current = $entity;

            foreach ($segments as $segment) {
                $next = self::read($current, $segment, null);

                if (!is_object($next)) {
                    $next = self::instantiatePropertyType($current::class, $segment);

                    if ($next === null) {
                        throw new OrmException(
                            "Cannot initialize embedded property '" . $current::class . "::{$segment}'",
                        );
                    }

                    self::write($current, $segment, $next);
                }

                $current = $next;
            }

            self::write($current, $leaf, $value);

            return;
        }

        $key = strtolower($entity::class);

        if (!isset(self::$properties[$key])) {
            self::loadProperties($key, $entity::class);
        }

        $writer = self::$writers[$key][$property] ?? null;

        if ($writer !== null) {
            try {
                $writer($entity, $value);

                return;
            } catch (Throwable $error) {
                throw new OrmException(
                    "Failed to set property '" . $entity::class . "::{$property}': {$error->getMessage()}",
                    0,
                    $error,
                );
            }
        }

        $reflection = self::$properties[$key][$property] ?? null;

        if ($reflection === null) {
            throw new OrmException("Property '" . $entity::class . "::{$property}' does not exist");
        }

        try {
            $reflection->setValue($entity, $value);
        } catch (Throwable $error) {
            throw new OrmException(
                "Failed to set property '" . $entity::class . "::{$property}': {$error->getMessage()}",
                0,
                $error,
            );
        }
    }

    public static function propertyAllowsNull(string $class, string $property): bool
    {
        $reflection = self::getProperty($class, $property);

        if ($reflection === null) {
            return true;
        }

        $type = $reflection->getType();

        return $type === null || $type->allowsNull();
    }

    public static function propertyTypeClass(string $class, string $property): ?string
    {
        $reflection = self::getProperty($class, $property);

        if ($reflection === null) {
            return null;
        }

        $type = $reflection->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        $typeClass = $type->getName();

        if ($typeClass === 'self' || $typeClass === 'static') {
            $typeClass = $reflection->getDeclaringClass()->getName();
        }

        if (!class_exists($typeClass)) {
            return null;
        }

        return $typeClass;
    }

    public static function instantiatePropertyType(string $class, string $property): ?object
    {
        $typeClass = self::propertyTypeClass($class, $property);

        if ($typeClass === null) {
            return null;
        }

        return self::instantiate($typeClass);
    }

    public static function isInitialized(object $entity, string $property): bool
    {
        $reflection = self::getProperty($entity::class, $property);

        if ($reflection === null) {
            return false;
        }

        try {
            return $reflection->isInitialized($entity);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    public static function getPropertyNames(string $class): array
    {
        $key = strtolower($class);
        self::loadProperties($key, $class);

        return array_keys(self::$properties[$key] ?? []);
    }

    public static function instantiate(string $class): object
    {
        $key = strtolower($class);

        try {
            /** @var class-string $classString */
            $classString = $class;
            $reflection = self::$classes[$key] ??= new ReflectionClass($classString);

            if (!isset(self::$instantiable[$key])) {
                self::$instantiable[$key] = $reflection->isInstantiable();
            }

            if (!self::$instantiable[$key]) {
                throw new OrmException("Class '{$class}' is not instantiable");
            }

            return $reflection->newInstanceWithoutConstructor();
        } catch (OrmException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new OrmException("Failed to instantiate '{$class}': {$error->getMessage()}", 0, $error);
        }
    }

    public static function isFinal(string $class): bool
    {
        $key = strtolower($class);

        if (isset(self::$final[$key])) {
            return self::$final[$key];
        }

        try {
            /** @var class-string $classString */
            $classString = $class;
            $reflection = self::$classes[$key] ??= new ReflectionClass($classString);

            return self::$final[$key] = $reflection->isFinal();
        } catch (Throwable) {
            return self::$final[$key] = false;
        }
    }

    public static function copyState(object $target, object $source, string $entityClass): void
    {
        /** @var class-string $entityClassName */
        $entityClassName = $entityClass;
        $reflection = new ReflectionClass($entityClassName);

        for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
            foreach ($current->getProperties() as $property) {
                if ($property->isStatic() || $property->getDeclaringClass()->getName() !== $current->getName()) {
                    continue;
                }

                if (!$property->isInitialized($source)) {
                    continue;
                }

                try {
                    $property->setValue($target, $property->getValue($source));
                } catch (Throwable) {
                    // Property may be readonly or type-incompatible; skip it and copy the rest.
                }
            }
        }
    }

    private static function loadProperties(string $key, string $class): void
    {
        if (isset(self::$properties[$key])) {
            return;
        }

        $properties = [];
        $readers = [];
        $writers = [];

        if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
            self::$properties[$key] = [];

            return;
        }

        $reflection = new ReflectionClass($class);

        for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
            foreach ($current->getProperties() as $property) {
                if ($property->isStatic()) {
                    continue;
                }

                $name = $property->getName();

                if (!isset($properties[$name])) {
                    $properties[$name] = $property;
                    $declaring = $property->getDeclaringClass()->getName();
                    $reader = Closure::bind(
                        static function (object $entity) use ($name): mixed {
                            return $entity->{$name};
                        },
                        null,
                        $declaring,
                    );
                    $writer = Closure::bind(
                        static function (object $entity, mixed $value) use ($name): void {
                            $entity->{$name} = $value;
                        },
                        null,
                        $declaring,
                    );

                    $readers[$name] = $reader;
                    $writers[$name] = $writer;
                }
            }
        }

        self::$properties[$key] = $properties;
        self::$readers[$key] = $readers;
        self::$writers[$key] = $writers;
    }
}
