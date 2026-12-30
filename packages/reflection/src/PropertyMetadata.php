<?php

declare(strict_types=1);

namespace Renesans\Reflection;

use Renesans\Reflection\Exception\MetadataException;
use Renesans\Reflection\Internal\ValueCodec;

final class PropertyMetadata
{
    /**
     * @param list<AttributeMetadata> $attributes
     */
    public function __construct(
        public readonly string $name,
        public readonly string $declaringClass,
        public readonly bool $isPublic,
        public readonly bool $isProtected,
        public readonly bool $isPrivate,
        public readonly bool $isStatic,
        public readonly bool $isReadonly,
        public readonly bool $isPromoted,
        public readonly ?TypeMetadata $type = null,
        public readonly bool $hasDefaultValue = false,
        public readonly mixed $defaultValue = null,
        public readonly array $attributes = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $attributes = [];
        foreach ($this->attributes as $attribute) {
            $attributes[] = $attribute->toArray();
        }

        return [
            'name' => $this->name,
            'declaringClass' => $this->declaringClass,
            'isPublic' => $this->isPublic,
            'isProtected' => $this->isProtected,
            'isPrivate' => $this->isPrivate,
            'isStatic' => $this->isStatic,
            'isReadonly' => $this->isReadonly,
            'isPromoted' => $this->isPromoted,
            'type' => $this->type?->toArray(),
            'hasDefaultValue' => $this->hasDefaultValue,
            'defaultValue' => ValueCodec::encode($this->defaultValue),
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
        if (!is_string($name)) {
            throw new MetadataException('Invalid PropertyMetadata name');
        }

        $declaringClass = $data['declaringClass'] ?? null;
        if (!is_string($declaringClass)) {
            throw new MetadataException('Invalid PropertyMetadata declaringClass');
        }

        $type = null;
        if (isset($data['type'])) {
            if (!is_array($data['type'])) {
                throw new MetadataException('Invalid PropertyMetadata type');
            }
            $type = TypeMetadata::fromArray($data['type']);
        }

        $attributes = [];
        $attributesData = $data['attributes'] ?? [];
        if (!is_array($attributesData)) {
            throw new MetadataException('Invalid PropertyMetadata attributes');
        }
        foreach ($attributesData as $attributeData) {
            if (!is_array($attributeData)) {
                throw new MetadataException('Invalid PropertyMetadata attribute');
            }
            $attributes[] = AttributeMetadata::fromArray($attributeData, $allowedClasses);
        }

        return new self(
            $name,
            $declaringClass,
            self::requireBool($data, 'isPublic'),
            self::requireBool($data, 'isProtected'),
            self::requireBool($data, 'isPrivate'),
            self::requireBool($data, 'isStatic'),
            self::requireBool($data, 'isReadonly'),
            self::requireBool($data, 'isPromoted'),
            $type,
            self::requireBool($data, 'hasDefaultValue'),
            ValueCodec::decode($data['defaultValue'] ?? null, $allowedClasses),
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
            throw new MetadataException('Invalid PropertyMetadata ' . $field);
        }

        return $value;
    }
}
