<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata;

use ReflectionAttribute;
use ReflectionClass;
use ReflectionProperty;
use Renesans\Orm\Attribute\Entity;
use Renesans\Orm\Attribute\ManyToMany;
use Renesans\Orm\Attribute\ManyToOne;
use Renesans\Orm\Attribute\OneToMany;
use Renesans\Orm\Attribute\OneToOne;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Metadata\Xml\XmlMappingLoader;
use Throwable;

/**
 * Reflection, attribute metadata and class-name helpers shared by metadata builders.
 *
 * @internal
 */
final class MetadataReflection
{
    private ?XmlMappingLoader $xmlLoader;

    /** @var array<string, array<string, ReflectionProperty>> */
    private array $declaredProperties = [];

    public function __construct(?XmlMappingLoader $xmlLoader = null)
    {
        $this->xmlLoader = $xmlLoader;
    }

    public function getXmlLoader(): ?XmlMappingLoader
    {
        return $this->xmlLoader;
    }

    public function setXmlLoader(?XmlMappingLoader $xmlLoader): void
    {
        $this->xmlLoader = $xmlLoader;
    }

    public function clearCache(): void
    {
        $this->declaredProperties = [];
    }

    /**
     * @return array<string, ReflectionProperty>
     */
    public function collectProperties(string $class): array
    {
        $cacheKey = strtolower($class);

        if (isset($this->declaredProperties[$cacheKey])) {
            return $this->declaredProperties[$cacheKey];
        }

        $result = [];
        $current = $class;

        while ($current !== null) {
            $reflection = $this->reflectClass($current);

            foreach ($reflection->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() !== $current) {
                    continue;
                }

                $name = $property->getName();

                if (!isset($result[$name])) {
                    $result[$name] = $property;
                }
            }

            $parent = $reflection->getParentClass();
            $current = $parent === false ? null : $parent->getName();
        }

        return $this->declaredProperties[$cacheKey] = $result;
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    public function isMappedEntity(ReflectionClass $reflection): bool
    {
        if ($this->hasEntityAttribute($reflection)) {
            return true;
        }

        return $this->xmlLoader !== null && $this->xmlLoader->has($reflection->getName());
    }

    public function findTargetProperty(string $targetClass, string $propertyName): ?ReflectionProperty
    {
        $properties = $this->collectProperties($targetClass);

        return $properties[$propertyName] ?? null;
    }

    /**
     * @return ReflectionClass<object>
     */
    public function reflectClass(string $class): ReflectionClass
    {
        if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
            throw new MappingException("Class '{$class}' not found");
        }

        return new ReflectionClass($class);
    }

    public function tableForClass(string $class): string
    {
        $normalized = ltrim($class, '\\');

        if ($this->xmlLoader !== null && $this->xmlLoader->has($normalized)) {
            $raw = $this->xmlLoader->getRaw($normalized);
            $table = $raw['table'] ?? null;

            if (is_string($table) && trim($table) !== '') {
                return trim($table);
            }

            $reflection = $this->reflectClass($normalized);

            return self::tableFromClass($reflection->getName());
        }

        $reflection = $this->reflectClass($class);
        $attribute = $this->findAttribute($reflection->getAttributes(), Entity::class);

        if ($attribute !== null) {
            $instance = $this->instantiateAttribute($attribute, $reflection->getName());

            if ($instance instanceof Entity && $instance->table !== null) {
                return $instance->table;
            }
        }

        return self::tableFromClass($reflection->getName());
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    public function hasEntityAttribute(ReflectionClass $reflection): bool
    {
        return $this->findAttribute($reflection->getAttributes(), Entity::class) !== null;
    }

    /**
     * @param list<ReflectionAttribute<object>> $attributes
     * @return ReflectionAttribute<object>|null
     */
    public function findAttribute(array $attributes, string $name): ?ReflectionAttribute
    {
        $normalized = ltrim($name, '\\');

        foreach ($attributes as $attribute) {
            if (strcasecmp(ltrim($attribute->getName(), '\\'), $normalized) === 0) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * @param list<ReflectionAttribute<object>> $attributes
     * @return list<ReflectionAttribute<object>>
     */
    public function findAssociationAttributes(array $attributes): array
    {
        $result = [];

        foreach ($attributes as $attribute) {
            $name = ltrim($attribute->getName(), '\\');

            if (
                strcasecmp($name, OneToOne::class) === 0
                || strcasecmp($name, ManyToOne::class) === 0
                || strcasecmp($name, OneToMany::class) === 0
                || strcasecmp($name, ManyToMany::class) === 0
            ) {
                $result[] = $attribute;
            }
        }

        return $result;
    }

    /**
     * @param ReflectionAttribute<object>|null $attribute
     */
    public function instantiateAttribute(?ReflectionAttribute $attribute, string $context): object
    {
        if ($attribute === null) {
            throw new MappingException("Required attribute missing on {$context}");
        }

        try {
            return $attribute->newInstance();
        } catch (MappingException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new MappingException("Failed to instantiate attribute on {$context}: {$error->getMessage()}", 0, $error);
        }
    }

    /**
     * @return array{type: string, targetEntity: string}|null
     */
    public function resolveAssociationDescriptor(string $class, string $propertyName): ?array
    {
        $normalized = ltrim($class, '\\');

        if ($this->xmlLoader !== null && $this->xmlLoader->has($normalized)) {
            $raw = $this->xmlLoader->getRaw($normalized);

            foreach ($raw['associations'] ?? [] as $association) {
                if (($association['field'] ?? null) === $propertyName) {
                    return [
                        'type' => (string) $association['type'],
                        'targetEntity' => (string) $association['targetEntity'],
                    ];
                }
            }

            return null;
        }

        $property = $this->findTargetProperty($normalized, $propertyName);

        if ($property === null) {
            return null;
        }

        $attributes = $this->findAssociationAttributes($property->getAttributes());

        if (count($attributes) !== 1) {
            return null;
        }

        $instance = $this->instantiateAttribute($attributes[0], "{$normalized}::{$propertyName}");
        $type = match (true) {
            $instance instanceof OneToOne => AssociationMetadata::ONE_TO_ONE,
            $instance instanceof ManyToOne => AssociationMetadata::MANY_TO_ONE,
            $instance instanceof OneToMany => AssociationMetadata::ONE_TO_MANY,
            $instance instanceof ManyToMany => AssociationMetadata::MANY_TO_MANY,
            default => null,
        };

        if ($type === null || !property_exists($instance, 'targetEntity')) {
            return null;
        }

        return [
            'type' => $type,
            'targetEntity' => ltrim((string) $instance->targetEntity, '\\'),
        ];
    }

    /**
     * @param array<int|string, mixed> $columns
     * @return list<string>
     */
    public static function normalizeJoinColumns(array $columns, string $default): array
    {
        if ($columns === []) {
            return [$default];
        }

        if (isset($columns['name']) && is_string($columns['name']) && $columns['name'] !== '') {
            return [$columns['name']];
        }

        $result = [];

        foreach ($columns as $key => $value) {
            if (is_string($value) && trim($value) !== '') {
                $result[] = $value;
            } elseif (is_string($key) && trim($key) !== '' && !is_bool($value)) {
                $result[] = $key;
            }
        }

        if ($result === []) {
            throw new MappingException('ManyToMany join columns must contain at least one column name');
        }

        return $result;
    }

    public static function tableFromClass(string $class): string
    {
        $position = strrpos($class, '\\');
        $short = $position === false ? $class : substr($class, $position + 1);

        return self::toSnake($short);
    }

    public static function toSnake(string $name): string
    {
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $name);

        return strtolower($snake ?? $name);
    }

    public static function associationColumn(string $property): string
    {
        return self::toSnake($property) . '_id';
    }
}
