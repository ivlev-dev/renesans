<?php

declare(strict_types=1);

namespace Renesans\Reflection;

use Renesans\Reflection\Exception\MetadataException;
use Renesans\Reflection\Internal\ValueCodec;

final class AttributeMetadata
{
    /**
     * @param array<int|string, mixed> $arguments
     */
    public function __construct(
        public readonly string $name,
        public readonly array $arguments = [],
    ) {
    }

    public function instantiate(): object
    {
        $class = $this->name;

        if (!class_exists($class)) {
            throw new MetadataException('Unknown attribute class: ' . $class);
        }

        $reflection = new \ReflectionClass($class);

        if ($reflection->getAttributes(\Attribute::class) === []) {
            throw new MetadataException('Class is not an attribute: ' . $class);
        }

        return new $class(...$this->arguments);
    }

    public function getArgument(string|int $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->arguments) ? $this->arguments[$key] : $default;
    }

    /**
     * @return array{name: string, arguments: array<int|string, mixed>}
     */
    public function toArray(): array
    {
        $arguments = ValueCodec::encode($this->arguments);
        if (!is_array($arguments)) {
            $arguments = [];
        }

        return [
            'name' => $this->name,
            'arguments' => $arguments,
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
            throw new MetadataException('Invalid AttributeMetadata name');
        }

        $argumentsData = $data['arguments'] ?? [];
        if (!is_array($argumentsData)) {
            throw new MetadataException('Invalid AttributeMetadata arguments');
        }

        $decoded = ValueCodec::decode($argumentsData, $allowedClasses);
        if (!is_array($decoded)) {
            throw new MetadataException('Invalid AttributeMetadata arguments');
        }

        return new self($name, $decoded);
    }
}
