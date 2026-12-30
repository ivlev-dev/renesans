<?php

declare(strict_types=1);

namespace Renesans\Reflection;

use Renesans\Reflection\Exception\MetadataException;

final class ClassMetadata
{
    /** @var array<string, MethodMetadata> */
    private array $methodIndex = [];

    /** @var array<string, PropertyMetadata> */
    private array $propertyIndex = [];

    /**
     * @param list<string> $interfaces
     * @param list<string> $traits
     * @param array<string, MethodMetadata> $methods
     * @param array<string, PropertyMetadata> $properties
     * @param list<AttributeMetadata> $attributes
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $namespace,
        public readonly string $shortName,
        public readonly string|false $fileName,
        public readonly bool $isAbstract,
        public readonly bool $isFinal,
        public readonly bool $isInterface,
        public readonly bool $isTrait,
        public readonly bool $isEnum,
        public readonly bool $isInstantiable,
        public readonly ?string $parent = null,
        public readonly array $interfaces = [],
        public readonly array $traits = [],
        public readonly ?MethodMetadata $constructor = null,
        public readonly array $methods = [],
        public readonly array $properties = [],
        public readonly array $attributes = [],
    ) {
        foreach ($methods as $method) {
            $this->methodIndex[strtolower($method->name)] = $method;
        }

        foreach ($properties as $property) {
            $this->propertyIndex[strtolower($property->name)] = $property;
        }
    }

    public function getMethod(string $name): ?MethodMetadata
    {
        return $this->methodIndex[strtolower($name)] ?? null;
    }

    public function getProperty(string $name): ?PropertyMetadata
    {
        return $this->propertyIndex[strtolower($name)] ?? null;
    }

    public function hasAttribute(string $name): bool
    {
        if ($this->attributes === []) {
            return false;
        }

        return $this->getAttribute($name) !== null;
    }

    public function getAttribute(string $name): ?AttributeMetadata
    {
        if ($this->attributes === []) {
            return null;
        }

        $normalized = ltrim($name, '\\');
        foreach ($this->attributes as $attribute) {
            if (strcasecmp($attribute->name, $normalized) === 0) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * @return list<AttributeMetadata>
     */
    public function getAttributes(string $name): array
    {
        if ($this->attributes === []) {
            return [];
        }

        $normalized = ltrim($name, '\\');
        $result = [];
        foreach ($this->attributes as $attribute) {
            if (strcasecmp($attribute->name, $normalized) === 0) {
                $result[] = $attribute;
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $methods = [];
        foreach ($this->methods as $key => $method) {
            if ($this->constructor !== null && $method === $this->constructor) {
                continue;
            }

            $methods[$key] = $method->toArray();
        }

        $properties = [];
        foreach ($this->properties as $key => $property) {
            $properties[$key] = $property->toArray();
        }

        $attributes = [];
        foreach ($this->attributes as $attribute) {
            $attributes[] = $attribute->toArray();
        }

        return [
            'name' => $this->name,
            'namespace' => $this->namespace,
            'shortName' => $this->shortName,
            'fileName' => $this->fileName,
            'isAbstract' => $this->isAbstract,
            'isFinal' => $this->isFinal,
            'isInterface' => $this->isInterface,
            'isTrait' => $this->isTrait,
            'isEnum' => $this->isEnum,
            'isInstantiable' => $this->isInstantiable,
            'parent' => $this->parent,
            'interfaces' => $this->interfaces,
            'traits' => $this->traits,
            'constructor' => $this->constructor?->toArray(),
            'methods' => $methods,
            'properties' => $properties,
            'attributes' => $attributes,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<array-key, mixed> $allowedClasses
     */
    public static function fromArray(array $data, array $allowedClasses = []): self
    {
        $name = $data['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new MetadataException('Invalid ClassMetadata name');
        }

        $shortName = $data['shortName'] ?? null;
        if (!is_string($shortName)) {
            throw new MetadataException('Invalid ClassMetadata shortName');
        }

        $namespace = $data['namespace'] ?? null;
        if ($namespace !== null && !is_string($namespace)) {
            throw new MetadataException('Invalid ClassMetadata namespace');
        }

        $fileName = $data['fileName'] ?? false;
        if ($fileName !== false && !is_string($fileName)) {
            throw new MetadataException('Invalid ClassMetadata fileName');
        }

        $parent = $data['parent'] ?? null;
        if ($parent !== null && !is_string($parent)) {
            throw new MetadataException('Invalid ClassMetadata parent');
        }

        $interfaces = self::stringList($data['interfaces'] ?? [], 'interfaces');
        $traits = self::stringList($data['traits'] ?? [], 'traits');

        $constructor = null;
        if (isset($data['constructor'])) {
            if (!is_array($data['constructor'])) {
                throw new MetadataException('Invalid ClassMetadata constructor');
            }
            $constructor = MethodMetadata::fromArray($data['constructor'], $allowedClasses);
        }

        $methods = [];
        $methodsData = $data['methods'] ?? [];
        if (!is_array($methodsData)) {
            throw new MetadataException('Invalid ClassMetadata methods');
        }
        foreach ($methodsData as $key => $methodData) {
            if (!is_string($key) || !is_array($methodData)) {
                throw new MetadataException('Invalid ClassMetadata method');
            }
            $methods[$key] = MethodMetadata::fromArray($methodData, $allowedClasses);
        }

        if ($constructor !== null && strcasecmp($constructor->declaringClass, $name) === 0 && !isset($methods[$constructor->name])) {
            $methods[$constructor->name] = $constructor;
        }

        $properties = [];
        $propertiesData = $data['properties'] ?? [];
        if (!is_array($propertiesData)) {
            throw new MetadataException('Invalid ClassMetadata properties');
        }
        foreach ($propertiesData as $key => $propertyData) {
            if (!is_string($key) || !is_array($propertyData)) {
                throw new MetadataException('Invalid ClassMetadata property');
            }
            $properties[$key] = PropertyMetadata::fromArray($propertyData, $allowedClasses);
        }

        $attributes = [];
        $attributesData = $data['attributes'] ?? [];
        if (!is_array($attributesData)) {
            throw new MetadataException('Invalid ClassMetadata attributes');
        }
        foreach ($attributesData as $attributeData) {
            if (!is_array($attributeData)) {
                throw new MetadataException('Invalid ClassMetadata attribute');
            }
            $attributes[] = AttributeMetadata::fromArray($attributeData, $allowedClasses);
        }

        return new self(
            $name,
            $namespace,
            $shortName,
            $fileName,
            self::requireBool($data, 'isAbstract'),
            self::requireBool($data, 'isFinal'),
            self::requireBool($data, 'isInterface'),
            self::requireBool($data, 'isTrait'),
            self::requireBool($data, 'isEnum'),
            self::requireBool($data, 'isInstantiable'),
            $parent,
            $interfaces,
            $traits,
            $constructor,
            $methods,
            $properties,
            $attributes,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireBool(array $data, string $field): bool
    {
        $value = $data[$field] ?? false;
        if (!is_bool($value)) {
            throw new MetadataException('Invalid ClassMetadata ' . $field);
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            throw new MetadataException('Invalid ClassMetadata ' . $field);
        }

        $result = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new MetadataException('Invalid ClassMetadata ' . $field . ' item');
            }
            $result[] = $item;
        }

        return $result;
    }
}
