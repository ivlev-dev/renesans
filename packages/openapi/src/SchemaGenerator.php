<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use BackedEnum;
use DateTimeInterface;
use ReflectionException;
use ReflectionProperty;
use Renesans\OpenApi\Attribute\ApiExample;
use Renesans\OpenApi\Attribute\ApiHide;
use Renesans\OpenApi\Attribute\ApiProperty;
use Renesans\OpenApi\Attribute\ApiSchema;
use Renesans\OpenApi\Exception\SchemaGenerationException as ExceptionSchemaGenerationException;
use Renesans\Reflection\AttributeMetadata;
use Renesans\Reflection\ClassMetadata;
use Renesans\Reflection\PropertyMetadata;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\TypeMetadata;
use Renesans\Serializer\Attribute\DateTimeFormat;
use Renesans\Serializer\Attribute\Ignore;
use Renesans\Serializer\Attribute\SerializedName;
use Renesans\Validation\Attribute\Boolean;
use Renesans\Validation\Attribute\Choice;
use Renesans\Validation\Attribute\Count;
use Renesans\Validation\Attribute\DateTime as DateTimeConstraint;
use Renesans\Validation\Attribute\Each;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Integer;
use Renesans\Validation\Attribute\Length;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Numeric;
use Renesans\Validation\Attribute\Positive;
use Renesans\Validation\Attribute\Range;
use Renesans\Validation\Attribute\Regex;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Attribute\Url;
use Renesans\Validation\Attribute\Uuid;
use Renesans\Validation\ConstraintInterface;
use Renesans\Validation\Attribute\Valid;
use stdClass;
use Throwable;

final class SchemaGenerator
{
    private const BUILTIN_SCHEMAS = [
        'int' => ['type' => 'integer'],
        'integer' => ['type' => 'integer'],
        'positive-int' => ['type' => 'integer'],
        'negative-int' => ['type' => 'integer'],
        'non-negative-int' => ['type' => 'integer'],
        'non-positive-int' => ['type' => 'integer'],
        'float' => ['type' => 'number'],
        'double' => ['type' => 'number'],
        'number' => ['type' => 'number'],
        'numeric' => ['type' => 'number'],
        'string' => ['type' => 'string'],
        'non-empty-string' => ['type' => 'string'],
        'literal-string' => ['type' => 'string'],
        'non-falsy-string' => ['type' => 'string'],
        'class-string' => ['type' => 'string'],
        'bool' => ['type' => 'boolean'],
        'boolean' => ['type' => 'boolean'],
        'true' => ['type' => 'boolean'],
        'false' => ['type' => 'boolean'],
        'null' => ['type' => 'null'],
        'array' => ['type' => 'array'],
        'iterable' => ['type' => 'array'],
        'list' => ['type' => 'array'],
        'non-empty-list' => ['type' => 'array'],
        'non-empty-array' => ['type' => 'array'],
        'object' => ['type' => 'object'],
        'mixed' => [],
        'callable' => [],
        'resource' => [],
        'scalar' => [],
    ];

    private readonly ReflectionCache $reflection;

    private bool $strict;

    /** @var array<string, array<string, mixed>> */
    private array $components = [];

    /** @var array<string, string> */
    private array $componentByClass = [];

    /** @var array<string, string> */
    private array $componentOwners = [];

    /** @var list<SchemaDiagnostic> */
    private array $diagnostics = [];

    /** @var array<string, array<string, mixed>> */
    private array $docExpressionCache = [];

    /** @var array<string, array<string, mixed>> */
    private array $typeSchemaCache = [];

    /** @var array<string, array{name: string, schema: array<string, mixed>}> */
    private static array $classSchemaCache = [];

    /** @var array<string, array{name: string, schema: array<string, mixed>, required: bool}> */
    private static array $propertyResultCache = [];

    /** @var array<string, string|false> */
    private static array $propertyDocCache = [];

    /** @var array<string, array{apiProperty: ApiProperty|null, apiExample: ApiExample|null, serializedName: string|null, dateTimeFormat: \Renesans\Serializer\Attribute\DateTimeFormat|null, constraints: list<ConstraintInterface>, hasRequired: bool, hasNotBlank: bool, docType: string|null, defaultValueOk: bool, defaultValue: mixed}|false> */
    private static array $propertyBlueprintCache = [];

    /** @var array<string, ApiSchema|false> */
    private static array $classApiSchemaCache = [];

    /** @var array<string, array{type: string, enum: list<int|string>}> */
    private static array $enumSchemaCache = [];

    /** @var array<string, list<PropertyMetadata>> */
    private static array $declaredPropertiesCache = [];

    /** @var array<string, string> */
    private static array $classNamespaceCache = [];

    /** @var array<string, string|false> */
    private static array $resolvedClassNameCache = [];

    /** @var array<string, array<string, mixed>> */
    private static array $docExpressionGlobalCache = [];

    public function __construct(?ReflectionCache $reflection = null, bool $strict = false)
    {
        $this->reflection = $reflection ?? new ReflectionCache();
        $this->strict = $strict;
    }

    public function reflectionCache(): ReflectionCache
    {
        return $this->reflection;
    }

    public function isStrict(): bool
    {
        return $this->strict;
    }

    public function setStrict(bool $strict): self
    {
        $this->strict = $strict;

        return $this;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function components(): array
    {
        return $this->components;
    }

    /**
     * @return list<SchemaDiagnostic>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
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
            return $this->unsupported($class, 'Class name must not be empty');
        }

        if (enum_exists($normalized)) {
            return $this->enumSchema($normalized);
        }

        if (!class_exists($normalized)) {
            return $this->unsupported($normalized, 'Class does not exist');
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
            return $this->unsupported($normalized, $exception->getMessage());
        }

        if (!$metadata->isInstantiable || $metadata->isInterface || $metadata->isTrait) {
            return $this->unsupported($normalized, 'Class is not an instantiable object');
        }

        $name = $this->allocateComponentName($metadata);
        $this->componentByClass[$normalized] = $name;
        $this->components[$name] = [];

        $cached = self::$classSchemaCache[$normalized] ?? null;

        if ($cached !== null && $cached['name'] === $name) {
            $this->components[$name] = $cached['schema'];

            return ['$ref' => '#/components/schemas/' . $name];
        }

        $diagnosticsBefore = count($this->diagnostics);
        $schema = $this->buildObjectSchema($metadata);
        $this->components[$name] = $schema;

        if (count($this->diagnostics) === $diagnosticsBefore && $schema !== [] && !self::containsRef($schema)) {
            self::$classSchemaCache[$normalized] = ['name' => $name, 'schema' => $schema];
        }

        return ['$ref' => '#/components/schemas/' . $name];
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaForTypeName(string $type): array
    {
        $trimmed = trim($type);

        if ($trimmed === '') {
            return $this->unsupported($type, 'Type name must not be empty');
        }

        return $this->resolveDocExpression($trimmed, null);
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaForTypeMetadata(TypeMetadata $type, ?string $docType = null, ?string $contextClass = null): array
    {
        $cacheKey = ($contextClass ?? '') . "\0" . ($docType ?? '') . "\0" . self::typeMetadataCacheKey($type);

        if (isset($this->typeSchemaCache[$cacheKey])) {
            return $this->typeSchemaCache[$cacheKey];
        }

        $diagnosticsBefore = count($this->diagnostics);

        if ($type->kind === 'union') {
            $schema = $this->resolveUnionMetadata($type, $docType, $contextClass);
        } elseif ($type->kind === 'intersection') {
            $allOf = [];

            foreach ($type->members as $member) {
                $allOf[] = $this->resolveTypeMetadataInternal($member, null, $contextClass);
            }

            $schema = ['allOf' => $allOf];

            if ($type->allowsNull) {
                $schema = $this->applyNullable($schema);
            }
        } else {
            $schema = $this->resolveTypeMetadataInternal($type, $docType, $contextClass);

            if ($type->allowsNull) {
                $schema = $this->applyNullable($schema);
            }
        }

        if ($schema !== [] && count($this->diagnostics) === $diagnosticsBefore) {
            $this->typeSchemaCache[$cacheKey] = $schema;
        }

        return $schema;
    }

    private static function typeMetadataCacheKey(TypeMetadata $type): string
    {
        if ($type->kind === 'named') {
            return 'n:' . ($type->name ?? '') . ':' . ($type->isBuiltin ? '1' : '0') . ':' . ($type->allowsNull ? '1' : '0');
        }

        $members = [];
        foreach ($type->members as $member) {
            $members[] = self::typeMetadataCacheKey($member);
        }

        return $type->kind . ':' . ($type->allowsNull ? '1' : '0') . '[' . implode(',', $members) . ']';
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

            $result = $this->buildProperty($property);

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

    /**
     * @return array{name: string, schema: array<string, mixed>, required: bool}|null
     */
    private function buildProperty(PropertyMetadata $property): ?array
    {
        $key = $property->declaringClass . "\0" . $property->name;
        $blueprint = self::$propertyBlueprintCache[$key] ?? false;

        if ($blueprint === false) {
            $blueprint = $this->createPropertyBlueprint($property);
            self::$propertyBlueprintCache[$key] = $blueprint;
        }

        if ($blueprint === false) {
            return null;
        }

        $cachedResult = self::$propertyResultCache[$key] ?? null;

        if ($cachedResult !== null) {
            return $cachedResult;
        }

        $diagnosticsBefore = count($this->diagnostics);
        $apiProperty = $blueprint['apiProperty'];
        $apiExample = $blueprint['apiExample'];
        $serializedName = $blueprint['serializedName'];
        $dateTimeFormat = $blueprint['dateTimeFormat'];
        $constraints = $blueprint['constraints'];
        $hasRequired = $blueprint['hasRequired'];
        $hasNotBlank = $blueprint['hasNotBlank'];
        $docType = $blueprint['docType'];
        $contextClass = $property->declaringClass;
        $schema = $property->type !== null
            ? $this->schemaForTypeMetadata($property->type, $docType, $contextClass)
            : ($docType !== null ? $this->resolveDocExpression($docType, $contextClass) : []);

        if ($dateTimeFormat !== null) {
            $schema = $this->applyDateTimeFormat($schema, $dateTimeFormat->format);
        }

        $schema = $this->applyConstraints($schema, $constraints);

        $nullable = $property->type !== null ? $property->type->allowsNull : false;

        if ($apiProperty !== null) {
            if ($apiProperty->type !== null) {
                $schema['type'] = $apiProperty->type;
            }

            if ($apiProperty->format !== null) {
                $schema['format'] = $apiProperty->format;
            }

            if ($apiProperty->description !== null) {
                $schema['description'] = $apiProperty->description;
            }

            if ($apiProperty->example !== null) {
                $schema['example'] = $apiProperty->example;
            } elseif ($apiExample !== null && $apiExample->value !== null) {
                $schema['example'] = $apiExample->value;
            }

            if ($apiProperty->default !== null) {
                $schema['default'] = $apiProperty->default;
            }

            if ($apiProperty->enum !== null) {
                $schema['enum'] = $apiProperty->enum;
            }

            if ($apiProperty->readOnly !== null) {
                $schema['readOnly'] = $apiProperty->readOnly;
            }

            if ($apiProperty->writeOnly !== null) {
                $schema['writeOnly'] = $apiProperty->writeOnly;
            }

            if ($apiProperty->deprecated !== null) {
                $schema['deprecated'] = $apiProperty->deprecated;
            }

            if ($apiProperty->nullable !== null) {
                $nullable = $apiProperty->nullable;
            }
        } elseif ($apiExample !== null && $apiExample->value !== null) {
            $schema['example'] = $apiExample->value;
        }

        if ($apiProperty === null || $apiProperty->default === null) {
            if ($blueprint['defaultValueOk'] && $blueprint['defaultValue'] !== null) {
                $schema['default'] = $blueprint['defaultValue'];
            }
        }

        if ($nullable) {
            $schema = $this->applyNullable($schema);
        } elseif ($apiProperty !== null && $apiProperty->nullable === false) {
            unset($schema['nullable']);
        }

        $required = $hasRequired || $hasNotBlank;

        if (!$required && $apiProperty === null) {
            $required = $property->type !== null
                && !$nullable
                && !$property->hasDefaultValue;
        }

        if ($apiProperty !== null && $apiProperty->required !== null) {
            $required = $apiProperty->required;
        }

        $name = $serializedName ?? $property->name;

        if ($apiProperty !== null && $apiProperty->name !== null) {
            $name = $apiProperty->name;
        }

        $result = [
            'name' => $name,
            'schema' => $schema,
            'required' => $required,
        ];

        if (
            count($this->diagnostics) === $diagnosticsBefore
            && $schema !== []
            && !self::containsRef($schema)
        ) {
            self::$propertyResultCache[$key] = $result;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveUnionMetadata(TypeMetadata $type, ?string $docType, ?string $contextClass): array
    {
        $nullable = $type->allowsNull;
        $members = [];

        foreach ($type->members as $member) {
            if ($member->kind === 'named' && $member->name !== null && strtolower($member->name) === 'null') {
                $nullable = true;
                continue;
            }

            $members[] = $member;
        }

        if ($members === []) {
            return ['type' => 'null'];
        }

        if (count($members) === 1) {
            $schema = $this->resolveTypeMetadataInternal($members[0], $docType, $contextClass);
        } else {
            $oneOf = [];

            foreach ($members as $member) {
                $oneOf[] = $this->resolveTypeMetadataInternal($member, null, $contextClass);
            }

            $schema = ['oneOf' => $oneOf];
        }

        if ($nullable) {
            $schema = $this->applyNullable($schema);
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveTypeMetadataInternal(TypeMetadata $type, ?string $docType, ?string $contextClass): array
    {
        if ($type->kind === 'union') {
            return $this->resolveUnionMetadata($type, $docType, $contextClass);
        }

        if ($type->kind === 'intersection') {
            $allOf = [];

            foreach ($type->members as $member) {
                $allOf[] = $this->resolveTypeMetadataInternal($member, null, $contextClass);
            }

            $schema = ['allOf' => $allOf];

            if ($type->allowsNull) {
                $schema = $this->applyNullable($schema);
            }

            return $schema;
        }

        $name = $type->name ?? 'mixed';
        $lower = strtolower($name);

        if (in_array($lower, ['array', 'iterable'], true)) {
            if ($docType !== null && trim($docType) !== '') {
                return $this->resolveDocExpression($docType, $contextClass);
            }

            return ['type' => 'array'];
        }

        if ($lower === 'mixed' && $docType !== null && trim($docType) !== '') {
            return $this->resolveDocExpression($docType, $contextClass);
        }

        return $this->resolveName($name, $contextClass);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveName(string $name, ?string $contextClass): array
    {
        $name = ltrim(trim($name), '\\');

        if ($name === '') {
            return $this->unsupported($name, 'Type name must not be empty');
        }

        $lower = strtolower($name);

        if ($lower === 'self' || $lower === 'static') {
            if ($contextClass === null) {
                return $this->unsupported($name, 'Self type without class context');
            }

            return $this->schemaForClass($contextClass);
        }

        if ($lower === 'parent') {
            if ($contextClass === null) {
                return $this->unsupported($name, 'Parent type without class context');
            }

            $parent = get_parent_class($contextClass);

            if ($parent === false) {
                return $this->unsupported($name, 'Class has no parent');
            }

            return $this->schemaForClass($parent);
        }

        $builtin = self::BUILTIN_SCHEMAS[$lower] ?? null;

        if ($builtin !== null) {
            return $builtin;
        }

        $resolvedClass = $this->resolveClassName($name, $contextClass);

        if ($resolvedClass === null) {
            return $this->unsupported($name, 'Unknown or unsupported type');
        }

        if ($resolvedClass === stdClass::class) {
            return ['type' => 'object'];
        }

        if (enum_exists($resolvedClass)) {
            return $this->enumSchema($resolvedClass);
        }

        if (is_a($resolvedClass, DateTimeInterface::class, true)) {
            return ['type' => 'string', 'format' => 'date-time'];
        }

        if (class_exists($resolvedClass)) {
            return $this->schemaForClass($resolvedClass);
        }

        return $this->unsupported($resolvedClass, 'Unsupported type');
    }

    private function resolveClassName(string $name, ?string $contextClass): ?string
    {
        if (class_exists($name) || interface_exists($name) || enum_exists($name) || trait_exists($name)) {
            return $name;
        }

        if ($contextClass === null) {
            return null;
        }

        $key = $contextClass . "\0" . $name;
        $cached = self::$resolvedClassNameCache[$key] ?? null;

        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        if (class_exists($contextClass) || interface_exists($contextClass) || enum_exists($contextClass)) {
            $namespace = self::$classNamespaceCache[$contextClass] ?? null;

            if ($namespace === null) {
                $namespace = (new \ReflectionClass($contextClass))->getNamespaceName();
                self::$classNamespaceCache[$contextClass] = $namespace;
            }

            if ($namespace !== '') {
                $candidate = $namespace . '\\' . $name;

                if (class_exists($candidate) || interface_exists($candidate) || enum_exists($candidate) || trait_exists($candidate)) {
                    self::$resolvedClassNameCache[$key] = $candidate;

                    return $candidate;
                }
            }
        }

        self::$resolvedClassNameCache[$key] = false;

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function enumSchema(string $class): array
    {
        $cached = self::$enumSchemaCache[$class] ?? null;

        if ($cached !== null) {
            return $cached;
        }

        if (!is_subclass_of($class, BackedEnum::class)) {
            return $this->unsupported($class, 'Unit enums are not supported; use a backed enum');
        }

        try {
            $reflection = new \ReflectionEnum($class);
        } catch (Throwable $exception) {
            return $this->unsupported($class, $exception->getMessage());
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

    /**
     * @return array<string, mixed>
     */
    private function resolveDocExpression(string $expression, ?string $contextClass): array
    {
        $cacheKey = ($contextClass ?? '') . "\0" . $expression;

        if (isset($this->docExpressionCache[$cacheKey])) {
            return $this->docExpressionCache[$cacheKey];
        }

        if (isset(self::$docExpressionGlobalCache[$cacheKey])) {
            return self::$docExpressionGlobalCache[$cacheKey];
        }

        $trimmed = trim($expression);
        $normalizedKey = ($contextClass ?? '') . "\0" . $trimmed;

        if ($normalizedKey !== $cacheKey) {
            if (isset($this->docExpressionCache[$normalizedKey])) {
                return $this->docExpressionCache[$normalizedKey];
            }

            if (isset(self::$docExpressionGlobalCache[$normalizedKey])) {
                return self::$docExpressionGlobalCache[$normalizedKey];
            }
        }

        $schema = $this->resolveDocExpressionUncached($trimmed, $contextClass);

        if ($schema !== []) {
            $this->docExpressionCache[$cacheKey] = $schema;
            $this->docExpressionCache[$normalizedKey] = $schema;

            if (!self::containsRef($schema)) {
                self::$docExpressionGlobalCache[$cacheKey] = $schema;
                self::$docExpressionGlobalCache[$normalizedKey] = $schema;
            }
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveDocExpressionUncached(string $expression, ?string $contextClass): array
    {
        while (str_starts_with($expression, '(') && str_ends_with($expression, ')') && $this->isBalancedOuter($expression)) {
            $expression = trim(substr($expression, 1, -1));
        }

        $parts = $this->splitTopLevel($expression, '|');

        if (count($parts) > 1) {
            $nullable = false;
            $schemas = [];

            foreach ($parts as $part) {
                $part = trim($part);

                if ($part === 'null') {
                    $nullable = true;
                    continue;
                }

                if ($part === '') {
                    continue;
                }

                $schemas[] = $this->resolveDocAtom($part, $contextClass);
            }

            if ($schemas === []) {
                return ['type' => 'null'];
            }

            $schema = count($schemas) === 1 ? $schemas[0] : ['oneOf' => $schemas];

            if ($nullable) {
                $schema = $this->applyNullable($schema);
            }

            return $schema;
        }

        return $this->resolveDocAtom($expression, $contextClass);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveDocAtom(string $expression, ?string $contextClass): array
    {
        $expression = trim($expression);
        $nullable = false;

        if (str_starts_with($expression, '?')) {
            $nullable = true;
            $expression = trim(substr($expression, 1));
        }

        if ($expression === '') {
            return $this->unsupported($expression, 'Empty type expression');
        }

        if (str_ends_with($expression, '[]')) {
            $inner = trim(substr($expression, 0, -2));
            $schema = ['type' => 'array', 'items' => $this->resolveDocAtom($inner, $contextClass)];

            return $nullable ? $this->applyNullable($schema) : $schema;
        }

        $genericStart = $this->findTopLevelChar($expression, '<');

        if ($genericStart !== null && str_ends_with($expression, '>')) {
            $base = trim(substr($expression, 0, $genericStart));
            $inside = trim(substr($expression, $genericStart + 1, -1));
            $args = array_map(static fn (string $arg): string => trim($arg), $this->splitTopLevel($inside, ','));
            $lowerBase = strtolower($base);

            if (in_array($lowerBase, ['array', 'iterable', 'non-empty-array'], true)) {
                if (count($args) === 1) {
                    $schema = ['type' => 'array', 'items' => $this->resolveDocExpression($args[0], $contextClass)];
                } elseif (count($args) >= 2) {
                    $keyType = strtolower($args[0]);
                    $valueSchema = $this->resolveDocExpression($args[1], $contextClass);

                    if (in_array($keyType, ['string', 'non-empty-string', 'literal-string', 'class-string'], true)) {
                        $schema = ['type' => 'object', 'additionalProperties' => $valueSchema];
                    } else {
                        $schema = ['type' => 'array', 'items' => $valueSchema];
                    }
                } else {
                    $schema = ['type' => 'array'];
                }

                return $nullable ? $this->applyNullable($schema) : $schema;
            }

            if (in_array($lowerBase, ['list', 'non-empty-list'], true)) {
                $itemType = $args[count($args) - 1] ?? 'mixed';
                $schema = ['type' => 'array', 'items' => $this->resolveDocExpression($itemType, $contextClass)];

                return $nullable ? $this->applyNullable($schema) : $schema;
            }

            if ($args !== []) {
                $schema = ['type' => 'array', 'items' => $this->resolveDocExpression($args[count($args) - 1], $contextClass)];

                return $nullable ? $this->applyNullable($schema) : $schema;
            }
        }

        $schema = $this->resolveName($expression, $contextClass);

        return $nullable ? $this->applyNullable($schema) : $schema;
    }

    private function propertyDocType(PropertyMetadata $property): ?string
    {
        $key = $property->declaringClass . "\0" . $property->name;

        if (isset(self::$propertyDocCache[$key])) {
            $cached = self::$propertyDocCache[$key];

            return $cached === false ? null : $cached;
        }

        $docType = $this->resolvePropertyDocType($property);
        self::$propertyDocCache[$key] = $docType ?? false;

        return $docType;
    }

    private function resolvePropertyDocType(PropertyMetadata $property): ?string
    {
        if (!class_exists($property->declaringClass)) {
            return null;
        }

        try {
            $reflection = new ReflectionProperty($property->declaringClass, $property->name);
        } catch (ReflectionException) {
            return null;
        }

        $doc = $reflection->getDocComment();

        if (is_string($doc)) {
            $varType = $this->extractDocType($doc, '@var');

            if ($varType !== null) {
                return $varType;
            }
        }

        if ($property->isPromoted) {
            if (!class_exists($property->declaringClass)) {
                return null;
            }

            try {
                $constructor = (new \ReflectionClass($property->declaringClass))->getConstructor();
            } catch (ReflectionException) {
                return null;
            }

            $constructorDoc = $constructor?->getDocComment();

            if (is_string($constructorDoc)) {
                return $this->extractParamDocType($constructorDoc, $property->name);
            }
        }

        return null;
    }

    /**
     * @return array{apiProperty: ApiProperty|null, apiExample: ApiExample|null, serializedName: string|null, dateTimeFormat: \Renesans\Serializer\Attribute\DateTimeFormat|null, constraints: list<ConstraintInterface>, hasRequired: bool, hasNotBlank: bool, docType: string|null, defaultValueOk: bool, defaultValue: mixed}|false
     */
    private function createPropertyBlueprint(PropertyMetadata $property): array|false
    {
        $apiProperty = null;
        $apiExample = null;
        $serializedName = null;
        $dateTimeFormat = null;
        $constraints = [];
        $hasRequired = false;
        $hasNotBlank = false;

        foreach ($property->attributes as $attributeMetadata) {
            $attribute = $this->instantiate($attributeMetadata);

            if ($attribute === null) {
                continue;
            }

            if ($attribute instanceof ApiHide || $attribute instanceof Ignore) {
                return false;
            }

            if ($attribute instanceof ApiProperty) {
                $apiProperty = $attribute;
            } elseif ($attribute instanceof ApiExample) {
                $apiExample = $attribute;
            } elseif ($attribute instanceof SerializedName) {
                $serializedName = $attribute->name;
            } elseif ($attribute instanceof DateTimeFormat) {
                $dateTimeFormat = $attribute;
            } elseif ($attribute instanceof Required) {
                $hasRequired = true;
                $constraints[] = $attribute;
            } elseif ($attribute instanceof NotBlank) {
                $hasNotBlank = true;
                $constraints[] = $attribute;
            } elseif ($attribute instanceof ConstraintInterface) {
                $constraints[] = $attribute;
            }
        }

        $defaultValueOk = false;
        $defaultValue = null;

        if ($property->hasDefaultValue) {
            $normalized = $this->normalizeValue($property->defaultValue);
            $defaultValueOk = $normalized['ok'];
            $defaultValue = $normalized['value'];
        }

        return [
            'apiProperty' => $apiProperty,
            'apiExample' => $apiExample,
            'serializedName' => $serializedName,
            'dateTimeFormat' => $dateTimeFormat,
            'constraints' => $constraints,
            'hasRequired' => $hasRequired,
            'hasNotBlank' => $hasNotBlank,
            'docType' => $this->propertyDocType($property),
            'defaultValueOk' => $defaultValueOk,
            'defaultValue' => $defaultValue,
        ];
    }

    private function classApiSchema(ClassMetadata $metadata): ?ApiSchema
    {
        $cached = self::$classApiSchemaCache[$metadata->name] ?? null;

        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        $apiSchema = $this->findAttributeInstance($metadata->attributes, ApiSchema::class);
        self::$classApiSchemaCache[$metadata->name] = $apiSchema instanceof ApiSchema ? $apiSchema : false;

        return $apiSchema instanceof ApiSchema ? $apiSchema : null;
    }

    /**
     * @param array<mixed> $schema
     */
    private static function containsRef(array $schema): bool
    {
        foreach ($schema as $key => $value) {
            if ($key === '$ref') {
                return true;
            }

            if (is_array($value) && self::containsRef($value)) {
                return true;
            }
        }

        return false;
    }

    private function extractDocType(string $doc, string $tag): ?string
    {
        $lines = preg_split('/\R/', $doc);

        if ($lines === false) {
            return null;
        }

        foreach ($lines as $line) {
            $position = strpos($line, $tag);

            if ($position === false) {
                continue;
            }

            $rest = trim(substr($line, $position + strlen($tag)));
            $rest = preg_replace('/\*\/\s*$/', '', $rest) ?? $rest;

            return $this->readTypeToken($rest);
        }

        return null;
    }

    private function extractParamDocType(string $doc, string $parameterName): ?string
    {
        $lines = preg_split('/\R/', $doc);

        if ($lines === false) {
            return null;
        }

        foreach ($lines as $line) {
            $position = strpos($line, '@param');

            if ($position === false) {
                continue;
            }

            $rest = trim(substr($line, $position + 6));
            $rest = preg_replace('/\*\/\s*$/', '', $rest) ?? $rest;

            if (preg_match('/(?<![A-Za-z0-9_])\$' . preg_quote($parameterName, '/') . '(?![A-Za-z0-9_])/', $rest) !== 1) {
                continue;
            }

            return $this->readTypeToken($rest);
        }

        return null;
    }

    private function readTypeToken(string $rest): ?string
    {
        $rest = ltrim($rest);

        if ($rest === '') {
            return null;
        }

        $length = strlen($rest);
        $depth = 0;
        $index = 0;
        $token = '';

        while ($index < $length) {
            $char = $rest[$index];

            if ($char === '<' || $char === '(' || $char === '[' || $char === '{') {
                $depth++;
                $token .= $char;
                $index++;
                continue;
            }

            if ($char === '>' || $char === ')' || $char === ']' || $char === '}') {
                $depth--;
                $token .= $char;
                $index++;
                continue;
            }

            if ($depth === 0 && ($char === ' ' || $char === "\t")) {
                $cursor = $index;

                while ($cursor < $length && ($rest[$cursor] === ' ' || $rest[$cursor] === "\t")) {
                    $cursor++;
                }

                if ($cursor < $length && $rest[$cursor] === '|') {
                    $cursor++;

                    while ($cursor < $length && ($rest[$cursor] === ' ' || $rest[$cursor] === "\t")) {
                        $cursor++;
                    }

                    $tail = $this->readTypeToken(substr($rest, $cursor));

                    if ($tail !== null && !str_starts_with($tail, '$')) {
                        $token = rtrim($token) . '|' . $tail;
                    }

                    break;
                }

                break;
            }

            $token .= $char;
            $index++;
        }

        $token = trim($token);

        if ($token === '' || str_starts_with($token, '$')) {
            return null;
        }

        return $token;
    }

    /**
     * @return list<string>
     */
    private function splitTopLevel(string $expression, string $delimiter): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        $length = strlen($expression);

        for ($index = 0; $index < $length; $index++) {
            $char = $expression[$index];

            if ($char === '<' || $char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === '>' || $char === ')' || $char === ']' || $char === '}') {
                $depth--;
            }

            if ($char === $delimiter && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }

            $current .= $char;
        }

        $parts[] = $current;

        return $parts;
    }

    private function findTopLevelChar(string $expression, string $needle): ?int
    {
        $depth = 0;
        $length = strlen($expression);

        for ($index = 0; $index < $length; $index++) {
            $char = $expression[$index];

            if ($char === '<' && $depth === 0 && $needle === '<') {
                return $index;
            }

            if ($char === '<' || $char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === '>' || $char === ')' || $char === ']' || $char === '}') {
                $depth--;
            }
        }

        return null;
    }

    private function isBalancedOuter(string $expression): bool
    {
        $depth = 0;
        $length = strlen($expression);

        for ($index = 0; $index < $length; $index++) {
            $char = $expression[$index];

            if ($char === '(') {
                $depth++;

                if ($depth === 1 && $index > 0) {
                    return false;
                }
            } elseif ($char === ')') {
                $depth--;

                if ($depth === 0 && $index < $length - 1) {
                    return false;
                }
            }
        }

        return $depth === 0;
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<ConstraintInterface> $constraints
     * @return array<string, mixed>
     */
    private function applyConstraints(array $schema, array $constraints): array
    {
        foreach ($constraints as $constraint) {
            if ($constraint instanceof Required || $constraint instanceof Valid) {
                continue;
            }

            if ($constraint instanceof NotBlank) {
                $current = isset($schema['minLength']) && is_int($schema['minLength']) ? $schema['minLength'] : 0;

                if ($current < 1) {
                    $schema['minLength'] = 1;
                }

                continue;
            }

            if ($constraint instanceof Length) {
                if ($constraint->min !== null) {
                    $schema['minLength'] = $constraint->min;
                }

                if ($constraint->max !== null) {
                    $schema['maxLength'] = $constraint->max;
                }

                continue;
            }

            if ($constraint instanceof Range) {
                if ($constraint->min !== null) {
                    $schema['minimum'] = $constraint->min;
                }

                if ($constraint->max !== null) {
                    $schema['maximum'] = $constraint->max;
                }

                continue;
            }

            if ($constraint instanceof Email) {
                $schema['format'] = 'email';

                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'string';
                }

                continue;
            }

            if ($constraint instanceof Url) {
                $schema['format'] = 'uri';

                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'string';
                }

                continue;
            }

            if ($constraint instanceof Regex) {
                $schema['pattern'] = $this->normalizePattern($constraint->pattern);

                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'string';
                }

                continue;
            }

            if ($constraint instanceof Choice) {
                $schema['enum'] = array_values($constraint->choices);

                continue;
            }

            if ($constraint instanceof Integer) {
                $schema['type'] = 'integer';

                continue;
            }

            if ($constraint instanceof Numeric) {
                $schema['type'] = 'number';

                continue;
            }

            if ($constraint instanceof Positive) {
                if ($constraint->allowZero) {
                    $schema['minimum'] = 0;
                } else {
                    $schema['exclusiveMinimum'] = 0;
                }

                continue;
            }

            if ($constraint instanceof Boolean) {
                $schema['type'] = 'boolean';

                continue;
            }

            if ($constraint instanceof DateTimeConstraint) {
                $schema['type'] = 'string';
                $schema['format'] = 'date-time';

                continue;
            }

            if ($constraint instanceof Uuid) {
                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'string';
                }

                $schema['format'] = 'uuid';

                continue;
            }

            if ($constraint instanceof Count) {
                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'array';
                }

                if ($constraint->min > 0) {
                    $schema['minItems'] = $constraint->min;
                }

                if ($constraint->max !== null) {
                    $schema['maxItems'] = $constraint->max;
                }

                continue;
            }

            if ($constraint instanceof Each) {
                if (!isset($schema['type']) && !isset($schema['$ref'])) {
                    $schema['type'] = 'array';
                }

                $items = $schema['items'] ?? [];

                if (!is_array($items)) {
                    $items = [];
                }

                /** @var array<string, mixed> $items */
                $nested = [];

                foreach ($constraint->constraints as $itemConstraint) {
                    if ($itemConstraint instanceof ConstraintInterface) {
                        $nested[] = $itemConstraint;
                    }
                }

                $schema['items'] = $this->applyConstraints($items, $nested);
            }
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function applyDateTimeFormat(array $schema, string $format): array
    {
        if (($schema['format'] ?? null) !== 'date-time') {
            return $schema;
        }

        $mapped = match ($format) {
            'Y-m-d' => 'date',
            'H:i:s' => 'time',
            default => null,
        };

        if ($mapped !== null) {
            $schema['format'] = $mapped;
        } else {
            $schema['x-php-format'] = $format;
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function applyNullable(array $schema): array
    {
        if (($schema['type'] ?? null) === 'null') {
            return $schema;
        }

        if ($schema === []) {
            return ['nullable' => true];
        }

        $schema['nullable'] = true;

        return $schema;
    }

    private function normalizePattern(string $pattern): string
    {
        if ($pattern === '') {
            return $pattern;
        }

        $delimiter = $pattern[0];

        if (ctype_alnum($delimiter) || $delimiter === '\\' || $delimiter === ' ') {
            return $pattern;
        }

        $length = strlen($pattern);

        for ($index = $length - 1; $index > 0; $index--) {
            if ($pattern[$index] !== $delimiter) {
                continue;
            }

            $backslashes = 0;

            for ($cursor = $index - 1; $cursor >= 0 && $pattern[$cursor] === '\\'; $cursor--) {
                $backslashes++;
            }

            if ($backslashes % 2 === 1) {
                continue;
            }

            $flags = substr($pattern, $index + 1);

            if ($flags !== '' && preg_match('/^[imsuxADSUXJ]+$/', $flags) !== 1) {
                continue;
            }

            return substr($pattern, 1, $index - 1);
        }

        return $pattern;
    }

    /**
     * @return array{ok: bool, value: mixed}
     */
    private function normalizeValue(mixed $value): array
    {
        if ($value instanceof BackedEnum) {
            return ['ok' => true, 'value' => $value->value];
        }

        if (is_scalar($value) || $value === null) {
            return ['ok' => true, 'value' => $value];
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                $normalized = $this->normalizeValue($item);

                if (!$normalized['ok']) {
                    return ['ok' => false, 'value' => null];
                }

                $result[$key] = $normalized['value'];
            }

            return ['ok' => true, 'value' => $result];
        }

        return ['ok' => false, 'value' => null];
    }

    /**
     * @param list<AttributeMetadata> $attributes
     * @return object|null
     */
    private function findAttributeInstance(array $attributes, string $class): ?object
    {
        foreach ($attributes as $attribute) {
            if (strcasecmp(ltrim($attribute->name, '\\'), ltrim($class, '\\')) !== 0) {
                continue;
            }

            return $this->instantiate($attribute);
        }

        return null;
    }

    private function instantiate(AttributeMetadata $attribute): ?object
    {
        try {
            return $attribute->instantiate();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function unsupported(string $subject, string $message): array
    {
        if ($this->strict) {
            throw new ExceptionSchemaGenerationException($message . ': ' . $subject);
        }

        $this->diagnostics[] = new SchemaDiagnostic($subject, $message);

        return [];
    }
}
