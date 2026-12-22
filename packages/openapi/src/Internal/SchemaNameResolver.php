<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

use Closure;
use DateTimeInterface;
use stdClass;

/**
 * Resolves type names to JSON Schema fragments.
 *
 * @internal
 */
final class SchemaNameResolver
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

    /** @var array<string, string> */
    private static array $classNamespaceCache = [];

    /** @var array<string, string|false> */
    private static array $resolvedClassNameCache = [];

    /** @var Closure(string): array<string, mixed>|null */
    private ?Closure $schemaForClass = null;

    public function __construct(
        private readonly SchemaIssueReporter $issues,
    ) {
    }

    /**
     * @param Closure(string): array<string, mixed> $resolver
     */
    public function setSchemaForClass(Closure $resolver): void
    {
        $this->schemaForClass = $resolver;
    }

    /**
     * @return array<string, mixed>
     */
    private function schemaForClass(string $class): array
    {
        if ($this->schemaForClass === null) {
            throw new \LogicException('Schema class resolver is not configured');
        }

        return ($this->schemaForClass)($class);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveName(string $name, ?string $contextClass): array
    {
        $name = ltrim(trim($name), '\\');

        if ($name === '') {
            return $this->issues->unsupported($name, 'Type name must not be empty');
        }

        $lower = strtolower($name);

        if ($lower === 'self' || $lower === 'static') {
            if ($contextClass === null) {
                return $this->issues->unsupported($name, 'Self type without class context');
            }

            return $this->schemaForClass($contextClass);
        }

        if ($lower === 'parent') {
            if ($contextClass === null) {
                return $this->issues->unsupported($name, 'Parent type without class context');
            }

            $parent = get_parent_class($contextClass);

            if ($parent === false) {
                return $this->issues->unsupported($name, 'Class has no parent');
            }

            return $this->schemaForClass($parent);
        }

        $builtin = self::BUILTIN_SCHEMAS[$lower] ?? null;

        if ($builtin !== null) {
            return $builtin;
        }

        $resolvedClass = $this->resolveClassName($name, $contextClass);

        if ($resolvedClass === null) {
            return $this->issues->unsupported($name, 'Unknown or unsupported type');
        }

        if ($resolvedClass === stdClass::class) {
            return ['type' => 'object'];
        }

        if (enum_exists($resolvedClass)) {
            return $this->schemaForClass($resolvedClass);
        }

        if (is_a($resolvedClass, DateTimeInterface::class, true)) {
            return ['type' => 'string', 'format' => 'date-time'];
        }

        if (class_exists($resolvedClass)) {
            return $this->schemaForClass($resolvedClass);
        }

        return $this->issues->unsupported($resolvedClass, 'Unsupported type');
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
}
