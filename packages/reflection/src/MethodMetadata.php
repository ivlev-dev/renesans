<?php

declare(strict_types=1);

namespace Renesans\Reflection;

use Renesans\Reflection\Exception\MetadataException;

final class MethodMetadata
{
    /**
     * @param list<ParameterMetadata> $parameters
     * @param list<AttributeMetadata> $attributes
     */
    public function __construct(
        public readonly string $name,
        public readonly string $declaringClass,
        public readonly bool $isPublic,
        public readonly bool $isProtected,
        public readonly bool $isPrivate,
        public readonly bool $isStatic,
        public readonly bool $isAbstract,
        public readonly bool $isFinal,
        public readonly array $parameters = [],
        public readonly ?TypeMetadata $returnType = null,
        public readonly array $attributes = [],
        public readonly bool $isConstructor = false,
        public readonly bool $returnsReference = false,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $parameters = [];
        foreach ($this->parameters as $parameter) {
            $parameters[] = $parameter->toArray();
        }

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
            'isAbstract' => $this->isAbstract,
            'isFinal' => $this->isFinal,
            'isConstructor' => $this->isConstructor,
            'returnsReference' => $this->returnsReference,
            'parameters' => $parameters,
            'returnType' => $this->returnType?->toArray(),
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
            throw new MetadataException('Invalid MethodMetadata name');
        }

        $declaringClass = $data['declaringClass'] ?? null;
        if (!is_string($declaringClass)) {
            throw new MetadataException('Invalid MethodMetadata declaringClass');
        }

        $parameters = [];
        $parametersData = $data['parameters'] ?? [];
        if (!is_array($parametersData)) {
            throw new MetadataException('Invalid MethodMetadata parameters');
        }
        foreach ($parametersData as $parameterData) {
            if (!is_array($parameterData)) {
                throw new MetadataException('Invalid MethodMetadata parameter');
            }
            $parameters[] = ParameterMetadata::fromArray($parameterData, $allowedClasses);
        }

        $returnType = null;
        if (isset($data['returnType'])) {
            if (!is_array($data['returnType'])) {
                throw new MetadataException('Invalid MethodMetadata returnType');
            }
            $returnType = TypeMetadata::fromArray($data['returnType']);
        }

        $attributes = [];
        $attributesData = $data['attributes'] ?? [];
        if (!is_array($attributesData)) {
            throw new MetadataException('Invalid MethodMetadata attributes');
        }
        foreach ($attributesData as $attributeData) {
            if (!is_array($attributeData)) {
                throw new MetadataException('Invalid MethodMetadata attribute');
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
            self::requireBool($data, 'isAbstract'),
            self::requireBool($data, 'isFinal'),
            $parameters,
            $returnType,
            $attributes,
            self::requireBool($data, 'isConstructor'),
            self::requireBool($data, 'returnsReference'),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requireBool(array $data, string $field): bool
    {
        $value = $data[$field] ?? false;
        if (!is_bool($value)) {
            throw new MetadataException('Invalid MethodMetadata ' . $field);
        }

        return $value;
    }
}
