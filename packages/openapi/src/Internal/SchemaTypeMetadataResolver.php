<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

use Renesans\Reflection\TypeMetadata;

/**
 * Builds schemas from reflection type metadata (named, union and intersection types).
 *
 * @internal
 */
final class SchemaTypeMetadataResolver
{
    /** @var array<string, array<string, mixed>> */
    private array $typeSchemaCache = [];

    public function __construct(
        private readonly SchemaNameResolver $names,
        private readonly SchemaDocTypeResolver $docs,
        private readonly SchemaConstraintsApplier $constraints,
        private readonly SchemaIssueReporter $issues,
    ) {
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

        $diagnosticsBefore = $this->issues->count();

        if ($type->kind === 'union') {
            $schema = $this->resolveUnionMetadata($type, $docType, $contextClass);
        } elseif ($type->kind === 'intersection') {
            $allOf = [];

            foreach ($type->members as $member) {
                $allOf[] = $this->resolveTypeMetadataInternal($member, null, $contextClass);
            }

            $schema = ['allOf' => $allOf];

            if ($type->allowsNull) {
                $schema = $this->constraints->applyNullable($schema);
            }
        } else {
            $schema = $this->resolveTypeMetadataInternal($type, $docType, $contextClass);

            if ($type->allowsNull) {
                $schema = $this->constraints->applyNullable($schema);
            }
        }

        if ($schema !== [] && $this->issues->count() === $diagnosticsBefore) {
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
            $schema = $this->constraints->applyNullable($schema);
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
                $schema = $this->constraints->applyNullable($schema);
            }

            return $schema;
        }

        $name = $type->name ?? 'mixed';
        $lower = strtolower($name);

        if (in_array($lower, ['array', 'iterable'], true)) {
            if ($docType !== null && trim($docType) !== '') {
                return $this->docs->resolveDocExpression($docType, $contextClass);
            }

            return ['type' => 'array'];
        }

        if ($lower === 'mixed' && $docType !== null && trim($docType) !== '') {
            return $this->docs->resolveDocExpression($docType, $contextClass);
        }

        return $this->names->resolveName($name, $contextClass);
    }
}
