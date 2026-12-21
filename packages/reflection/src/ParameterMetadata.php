<?php

declare(strict_types=1);

namespace Renesans\Reflection;

use Renesans\Reflection\Exception\MetadataException;
use Renesans\Reflection\Internal\ValueCodec;

final class ParameterMetadata
{
    /**
     * @param list<AttributeMetadata> $attributes
     */
    public function __construct(
        public readonly string $name,
        public readonly int $position,
        public readonly ?TypeMetadata $type,
        public readonly bool $allowsNull,
        public readonly bool $isOptional,
        public readonly bool $isVariadic,
        public readonly bool $isPromoted,
        public readonly bool $hasDefaultValue,
        public readonly mixed $defaultValue,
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
            'position' => $this->position,
            'type' => $this->type?->toArray(),
            'allowsNull' => $this->allowsNull,
            'isOptional' => $this->isOptional,
            'isVariadic' => $this->isVariadic,
            'isPromoted' => $this->isPromoted,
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
            throw new MetadataException('Invalid ParameterMetadata name');
        }

        $type = null;
        if (isset($data['type'])) {
            if (!is_array($data['type'])) {
                throw new MetadataException('Invalid ParameterMetadata type');
            }
            $type = TypeMetadata::fromArray($data['type']);
        }

        $attributes = [];
        $attributesData = $data['attributes'] ?? [];
        if (!is_array($attributesData)) {
            throw new MetadataException('Invalid ParameterMetadata attributes');
        }
        foreach ($attributesData as $attributeData) {
            if (!is_array($attributeData)) {
                throw new MetadataException('Invalid ParameterMetadata attribute');
            }
            $attributes[] = AttributeMetadata::fromArray($attributeData, $allowedClasses);
        }

        return new self(
            $name,
            (int) ($data['position'] ?? 0),
            $type,
            (bool) ($data['allowsNull'] ?? false),
            (bool) ($data['isOptional'] ?? false),
            (bool) ($data['isVariadic'] ?? false),
            (bool) ($data['isPromoted'] ?? false),
            (bool) ($data['hasDefaultValue'] ?? false),
            ValueCodec::decode($data['defaultValue'] ?? null, $allowedClasses),
            $attributes,
        );
    }
}
