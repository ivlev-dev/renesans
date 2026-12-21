<?php

declare(strict_types=1);

namespace Renesans\Reflection;

use Renesans\Reflection\Exception\MetadataException;

final class FunctionMetadata
{
    /**
     * @param list<ParameterMetadata> $parameters
     * @param list<AttributeMetadata> $attributes
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $namespace,
        public readonly string $shortName,
        public readonly array $parameters = [],
        public readonly ?TypeMetadata $returnType = null,
        public readonly array $attributes = [],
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
            'namespace' => $this->namespace,
            'shortName' => $this->shortName,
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
            throw new MetadataException('Invalid FunctionMetadata name');
        }

        $shortName = $data['shortName'] ?? null;
        if (!is_string($shortName)) {
            throw new MetadataException('Invalid FunctionMetadata shortName');
        }

        $namespace = $data['namespace'] ?? null;
        if ($namespace !== null && !is_string($namespace)) {
            throw new MetadataException('Invalid FunctionMetadata namespace');
        }

        $parameters = [];
        $parametersData = $data['parameters'] ?? [];
        if (!is_array($parametersData)) {
            throw new MetadataException('Invalid FunctionMetadata parameters');
        }
        foreach ($parametersData as $parameterData) {
            if (!is_array($parameterData)) {
                throw new MetadataException('Invalid FunctionMetadata parameter');
            }
            $parameters[] = ParameterMetadata::fromArray($parameterData, $allowedClasses);
        }

        $returnType = null;
        if (isset($data['returnType'])) {
            if (!is_array($data['returnType'])) {
                throw new MetadataException('Invalid FunctionMetadata returnType');
            }
            $returnType = TypeMetadata::fromArray($data['returnType']);
        }

        $attributes = [];
        $attributesData = $data['attributes'] ?? [];
        if (!is_array($attributesData)) {
            throw new MetadataException('Invalid FunctionMetadata attributes');
        }
        foreach ($attributesData as $attributeData) {
            if (!is_array($attributeData)) {
                throw new MetadataException('Invalid FunctionMetadata attribute');
            }
            $attributes[] = AttributeMetadata::fromArray($attributeData, $allowedClasses);
        }

        return new self($name, $namespace, $shortName, $parameters, $returnType, $attributes);
    }
}
