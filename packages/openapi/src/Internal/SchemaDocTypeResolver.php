<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

use Closure;

/**
 * Resolves PHPDoc type expressions (generics, unions, arrays) to schemas.
 *
 * @internal
 */
final class SchemaDocTypeResolver
{
    /** @var array<string, array<string, mixed>> */
    private array $docExpressionCache = [];

    /** @var array<string, array<string, mixed>> */
    private static array $docExpressionGlobalCache = [];

    /**
     * @param Closure(string, ?string): array<string, mixed> $resolveName
     */
    public function __construct(
        private readonly SchemaDocTypeParser $parser,
        private readonly SchemaIssueReporter $issues,
        private readonly SchemaConstraintsApplier $constraints,
        private readonly Closure $resolveName,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveDocExpression(string $expression, ?string $contextClass): array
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

            if (!SchemaArrayUtil::containsRef($schema)) {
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
        while (str_starts_with($expression, '(') && str_ends_with($expression, ')') && $this->parser->isBalancedOuter($expression)) {
            $expression = trim(substr($expression, 1, -1));
        }

        $parts = $this->parser->splitTopLevel($expression, '|');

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
                $schema = $this->constraints->applyNullable($schema);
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
            return $this->issues->unsupported($expression, 'Empty type expression');
        }

        if (str_ends_with($expression, '[]')) {
            $inner = trim(substr($expression, 0, -2));
            $schema = ['type' => 'array', 'items' => $this->resolveDocAtom($inner, $contextClass)];

            return $nullable ? $this->constraints->applyNullable($schema) : $schema;
        }

        $genericStart = $this->parser->findTopLevelChar($expression, '<');

        if ($genericStart !== null && str_ends_with($expression, '>')) {
            $base = trim(substr($expression, 0, $genericStart));
            $inside = trim(substr($expression, $genericStart + 1, -1));
            $args = array_map(
                static fn (string $arg): string => trim($arg),
                $this->parser->splitTopLevel($inside, ','),
            );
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

                return $nullable ? $this->constraints->applyNullable($schema) : $schema;
            }

            if (in_array($lowerBase, ['list', 'non-empty-list'], true)) {
                $itemType = $args[count($args) - 1] ?? 'mixed';
                $schema = ['type' => 'array', 'items' => $this->resolveDocExpression($itemType, $contextClass)];

                return $nullable ? $this->constraints->applyNullable($schema) : $schema;
            }

            if ($args !== []) {
                $schema = ['type' => 'array', 'items' => $this->resolveDocExpression($args[count($args) - 1], $contextClass)];

                return $nullable ? $this->constraints->applyNullable($schema) : $schema;
            }
        }

        $schema = ($this->resolveName)($expression, $contextClass);

        return $nullable ? $this->constraints->applyNullable($schema) : $schema;
    }
}
