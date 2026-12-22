<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

use BackedEnum;
use DateTimeInterface;
use ReflectionEnum;
use Renesans\OpenApi\Attribute\ApiSchema;
use Renesans\Reflection\ClassMetadata;
use Renesans\Reflection\ReflectionCache;
use stdClass;
use Throwable;

/**
 * Builds component object schemas, enum schemas and component names.
 *
 * @internal
 */
final class SchemaClassSchemaBuilder
{
    /** @var array<string, array<string, mixed>> */
    private array $components = [];

    /** @var array<string, string> */
    private array $componentByClass = [];

    /** @var array<string, string> */
    private array $componentOwners = [];

    /** @var array<string, array{name: string, schema: array<string, mixed>}> */
    private static array $classSchemaCache = [];

    /** @var array<string, ApiSchema|false> */
    private static array $classApiSchemaCache = [];

    /** @var array<string, array{type: string, enum: list<int|string>}> */
    private static array $enumSchemaCache = [];

    /** @var array<string, list<\Renesans\Reflection\PropertyMetadata>> */
    private static array $declaredPropertiesCache = [];

    public function __construct(
        private readonly ReflectionCache $reflection,
        private readonly SchemaPropertySchemaFactory $properties,
        private readonly SchemaIssueReporter $issues,
    ) {
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function components(): array
    {
        return $this->components;
    }

    public function componentName(string $class): ?string
    {
        return $this->componentByClass[ltrim($class, '\\')] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaForClass(string $class): array
    {
        $normalized = ltrim($class, '\\');

        if ($normalized === '') {
            return $this->issues->unsupported($class, 'Class name must not be empty');
        }

        if (enum_exists($normalized)) {
            return $this->enumSchema($normalized);
        }

        if (!class_exists($normalized)) {
            return $this->issues->unsupported($normalized, 'Class does not exist');
        }

        if (is_a($normalized, DateTimeInterface::class, true)) {
            return ['type' => 'string', 'format' => 'date-time'];
        }

        if ($normalized === stdClass::class) {
            return ['type' => 'object'];
        }

        if (isset($this->componentByClass[$normalized])) {
            return ['$ref' => '#/components/schemas/' . $this->componentByClass[$normalized]];
        }

        try {
            $metadata = $this->reflection->class($normalized);
        } catch (Throwable $exception) {
            return $this->issues->unsupported($normalized, $exception->getMessage());
        }

        if (!$metadata->isInstantiable || $metadata->isInterface || $metadata->isTrait) {
            return $this->issues->unsupported($normalized, 'Class is not an instantiable object');
        }

        $name = $this->allocateComponentName($metadata);
        $this->componentByClass[$normalized] = $name;
        $this->components[$name] = [];

        $cached = self::$classSchemaCache[$normalized] ?? null;

        if ($cached !== null && $cached['name'] === $name) {
            $this->components[$name] = $cached['schema'];

            return ['$ref' => '#/components/schemas/' . $name];
        }

        $diagnosticsBefore = $this->issues->count();
        $schema = $this->buildObjectSchema($metadata);
        $this->components[$name] = $schema;

        if ($this->issues->count() === $diagnosticsBefore && $schema !== [] && !SchemaArrayUtil::containsRef($schema)) {
            self::$classSchemaCache[$normalized] = ['name' => $name, 'schema' => $schema];
        }

        return ['$ref' => '#/components/schemas/' . $name];
    }

    /**
     * @return array<string, mixed>
     */
    public function enumSchema(string $class): array
    {
        $cached = self::$enumSchemaCache[$class] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        if (!is_subclass_of($class, BackedEnum::class)) {
            return $this->issues->unsupported($class, 'Unit enums are not supported; use a backed enum');
        }

        try {
            $reflection = new ReflectionEnum($class);
        } catch (Throwable $exception) {
            return $this->issues->unsupported($class, $exception->getMessage());
        }

        $values = [];

        foreach ($reflection->getCases() as $case) {
            $values[] = $case->getBackingValue();
        }

        $type = $reflection->getBackingType()?->getName() === 'int' ? 'integer' : 'string';

        $schema = [
            'type' => $type,
            'enum' => $values,
        ];
        self::$enumSchemaCache[$class] = $schema;

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildObjectSchema(ClassMetadata $metadata): array
    {
        $properties = [];
        $required = [];
        $declaredProperties = self::$declaredPropertiesCache[$metadata->name] ?? null;

        if ($declaredProperties === null) {
            $chain = [];
            $current = $metadata;

            while (true) {
                $chain[] = $current;

                if ($current->parent === null) {
                    break;
                }

                try {
                    $current = $this->reflection->class($current->parent);
                } catch (Throwable) {
                    break;
                }
            }

            $resolved = [];

            foreach (array_reverse($chain) as $classMetadata) {
                foreach ($classMetadata->properties as $property) {
                    $resolved[$property->name] = $property;
                }
            }

            $declaredProperties = array_values($resolved);
            self::$declaredPropertiesCache[$metadata->name] = $declaredProperties;
        }

        foreach ($declaredProperties as $property) {
            if ($property->isStatic) {
                continue;
            }

            if (!$property->isPublic && !$property->isPromoted) {
                continue;
            }

            $result = $this->properties->buildProperty($property);

            if ($result === null) {
                continue;
            }

            $properties[$result['name']] = $result['schema'];

            if ($result['required']) {
                $required[] = $result['name'];
            }
        }

        $schema = [
            'type' => 'object',
            'properties' => $properties,
        ];

        if ($required !== []) {
            $schema['required'] = $required;
        }

        $apiSchema = $this->classApiSchema($metadata);

        if ($apiSchema instanceof ApiSchema) {
            if ($apiSchema->title !== null) {
                $schema['title'] = $apiSchema->title;
            }

            if ($apiSchema->description !== null) {
                $schema['description'] = $apiSchema->description;
            }

            if ($apiSchema->example !== null) {
                $schema['example'] = $apiSchema->example;
            }

            if ($apiSchema->deprecated !== null) {
                $schema['deprecated'] = $apiSchema->deprecated;
            }

            if ($apiSchema->additionalProperties !== null) {
                $schema['additionalProperties'] = $apiSchema->additionalProperties;
            }
        }

        return $schema;
    }

    private function allocateComponentName(ClassMetadata $metadata): string
    {
        $apiSchema = $this->classApiSchema($metadata);
        $explicit = $apiSchema instanceof ApiSchema ? $apiSchema->name : null;
        $base = $explicit ?? $metadata->shortName;

        if ($base === '') {
            $base = 'Schema';
        }

        $candidate = $base;

        if (!isset($this->componentOwners[$candidate]) || $this->componentOwners[$candidate] === $metadata->name) {
            $this->componentOwners[$candidate] = $metadata->name;

            return $candidate;
        }

        if ($explicit === null) {
            $candidate = str_replace('\\', '.', $metadata->name);

            if (!isset($this->componentOwners[$candidate]) || $this->componentOwners[$candidate] === $metadata->name) {
                $this->componentOwners[$candidate] = $metadata->name;

                return $candidate;
            }
        }

        $index = 2;

        while (isset($this->componentOwners[$base . '_' . $index]) && $this->componentOwners[$base . '_' . $index] !== $metadata->name) {
            $index++;
        }

        $candidate = $base . '_' . $index;
        $this->componentOwners[$candidate] = $metadata->name;

        return $candidate;
    }

    private function classApiSchema(ClassMetadata $metadata): ?ApiSchema
    {
        $cached = self::$classApiSchemaCache[$metadata->name] ?? null;

        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        $apiSchema = SchemaAttributeReader::findAttributeInstance($metadata->attributes, ApiSchema::class);
        self::$classApiSchemaCache[$metadata->name] = $apiSchema instanceof ApiSchema ? $apiSchema : false;

        return $apiSchema instanceof ApiSchema ? $apiSchema : null;
    }
}
