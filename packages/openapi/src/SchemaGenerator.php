<?php

declare(strict_types=1);

namespace Renesans\OpenApi;

use Renesans\OpenApi\Internal\SchemaClassSchemaBuilder;
use Renesans\OpenApi\Internal\SchemaConstraintsApplier;
use Renesans\OpenApi\Internal\SchemaDocTypeParser;
use Renesans\OpenApi\Internal\SchemaDocTypeResolver;
use Renesans\OpenApi\Internal\SchemaIssueReporter;
use Renesans\OpenApi\Internal\SchemaNameResolver;
use Renesans\OpenApi\Internal\SchemaPropertySchemaFactory;
use Renesans\OpenApi\Internal\SchemaTypeMetadataResolver;
use Renesans\Reflection\ReflectionCache;
use Renesans\Reflection\TypeMetadata;

final class SchemaGenerator
{
    private readonly ReflectionCache $reflection;

    private readonly SchemaIssueReporter $issues;

    private readonly SchemaDocTypeResolver $docResolver;

    private readonly SchemaTypeMetadataResolver $typeResolver;

    private readonly SchemaClassSchemaBuilder $classBuilder;

    public function __construct(?ReflectionCache $reflection = null, bool $strict = false)
    {
        $this->reflection = $reflection ?? new ReflectionCache();
        $this->issues = new SchemaIssueReporter($strict);

        $parser = new SchemaDocTypeParser();
        $constraints = new SchemaConstraintsApplier();

        $names = new SchemaNameResolver($this->issues);
        $docResolver = new SchemaDocTypeResolver(
            $parser,
            $this->issues,
            $constraints,
            static fn (string $name, ?string $contextClass): array => $names->resolveName($name, $contextClass),
        );
        $typeResolver = new SchemaTypeMetadataResolver($names, $docResolver, $constraints, $this->issues);
        $properties = new SchemaPropertySchemaFactory(
            $typeResolver,
            $docResolver,
            $constraints,
            $parser,
            $this->issues,
        );
        $classBuilder = new SchemaClassSchemaBuilder($this->reflection, $properties, $this->issues);
        $names->setSchemaForClass($classBuilder->schemaForClass(...));

        $this->docResolver = $docResolver;
        $this->typeResolver = $typeResolver;
        $this->classBuilder = $classBuilder;
    }

    public function reflectionCache(): ReflectionCache
    {
        return $this->reflection;
    }

    public function isStrict(): bool
    {
        return $this->issues->isStrict();
    }

    public function setStrict(bool $strict): self
    {
        $this->issues->setStrict($strict);

        return $this;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function components(): array
    {
        return $this->classBuilder->components();
    }

    /**
     * @return list<SchemaDiagnostic>
     */
    public function diagnostics(): array
    {
        return $this->issues->diagnostics();
    }

    public function componentName(string $class): ?string
    {
        return $this->classBuilder->componentName($class);
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaForClass(string $class): array
    {
        return $this->classBuilder->schemaForClass($class);
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaForTypeName(string $type): array
    {
        $trimmed = trim($type);

        if ($trimmed === '') {
            return $this->issues->unsupported($type, 'Type name must not be empty');
        }

        return $this->docResolver->resolveDocExpression($trimmed, null);
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaForTypeMetadata(TypeMetadata $type, ?string $docType = null, ?string $contextClass = null): array
    {
        return $this->typeResolver->schemaForTypeMetadata($type, $docType, $contextClass);
    }
}
