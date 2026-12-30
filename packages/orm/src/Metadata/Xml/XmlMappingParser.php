<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata\Xml;

use DOMDocument;
use DOMElement;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Internal\AssociationUtils;
use Renesans\Orm\Metadata\AssociationMetadata;

/**
 * Parses XML mapping files into raw entity mapping arrays.
 *
 * @internal
 */
final class XmlMappingParser
{
    /** @var list<string> */
    private readonly array $paths;

    private readonly XmlMappingReader $reader;

    /**
     * @param list<string> $paths
     */
    public function __construct(array $paths)
    {
        $this->paths = $paths;
        $this->reader = new XmlMappingReader();
    }

    /**
     * @return list<string>
     */
    public function resolveFiles(): array
    {
        $files = [];

        foreach ($this->paths as $path) {
            if (is_dir($path)) {
                $directory = realpath($path);

                if ($directory === false) {
                    throw new MappingException("Unable to resolve XML mapping directory '{$path}'");
                }

                $found = glob(rtrim($path, '/\\') . DIRECTORY_SEPARATOR . '*.xml');

                if ($found === false) {
                    throw new MappingException("Unable to read XML mapping directory '{$path}'");
                }

                sort($found, SORT_STRING);

                foreach ($found as $file) {
                    if (is_link($file)) {
                        throw new MappingException("XML mapping file '{$file}' must not be a symbolic link");
                    }

                    $real = realpath($file);

                    if ($real === false || !str_starts_with($real, rtrim($directory, '/\\') . DIRECTORY_SEPARATOR)) {
                        throw new MappingException("XML mapping file '{$file}' is outside the mapping directory");
                    }

                    $files[] = $real;
                }

                continue;
            }

            if (is_link($path)) {
                throw new MappingException("XML mapping file '{$path}' must not be a symbolic link");
            }

            if (is_file($path)) {
                $files[] = $path;

                continue;
            }

            throw new MappingException("XML mapping path '{$path}' does not exist");
        }

        $result = [];
        $seen = [];

        foreach ($files as $file) {
            $real = realpath($file);
            $key = $real === false ? $file : $real;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $result[] = $file;
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parseFile(string $file): array
    {
        $size = self::quietIntOrFalse(fn (): int|false => filesize($file));

        if ($size !== false && $size > 1_048_576) {
            throw new MappingException("XML mapping file '{$file}' exceeds maximum size");
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $content = @file_get_contents($file);

        if ($content === false) {
            throw new MappingException("Unable to read XML mapping file '{$file}'");
        }

        if (trim($content) === '') {
            throw new MappingException("XML mapping file '{$file}' is empty");
        }

        if (preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $content) === 1) {
            throw new MappingException("XML mapping file '{$file}' must not contain DOCTYPE or ENTITY declarations");
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $document = new DOMDocument();
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        $document->validateOnParse = false;

        $loaded = $document->loadXML($content, LIBXML_NONET | LIBXML_NOCDATA);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded || $errors !== []) {
            $message = $errors !== [] ? trim($errors[0]->message) : 'invalid XML document';
            throw new MappingException("Failed to parse XML mapping file '{$file}': {$message}");
        }

        if ($document->doctype !== null) {
            throw new MappingException("XML mapping file '{$file}' must not contain a DOCTYPE declaration");
        }

        $root = $document->documentElement;

        if ($root === null || $root->tagName !== 'entities') {
            throw new MappingException("XML mapping file '{$file}' must have <entities> as root element");
        }

        $this->reader->attributes($root, [], $file);
        $entities = [];

        foreach ($this->reader->childElements($root, $file) as $child) {
            if ($child->tagName !== 'entity') {
                throw new MappingException("Unknown element <{$child->tagName}> inside <entities> in '{$file}'");
            }

            $entities[] = $this->parseEntity($child, $file);
        }

        return $entities;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseEntity(DOMElement $element, string $file): array
    {
        $attributes = $this->reader->attributes($element, ['name', 'table', 'repository-class', 'repositoryClass'], $file);
        $name = ltrim($this->reader->requiredString($attributes, ['name'], 'entity', $file), '\\');

        if ($name === '' || preg_match('/\s/', $name) === 1) {
            throw new MappingException("Invalid entity class name in '{$file}'");
        }

        $tableRaw = $this->reader->attr($attributes, ['table'], 'entity', $file);
        $table = null;

        if ($tableRaw !== null) {
            $table = trim($tableRaw);

            if ($table === '') {
                throw new MappingException("Entity '{$name}' has an empty table name in '{$file}'");
            }
        }

        $table ??= XmlMappingReader::tableFromClass($name);
        $repositoryClass = $this->reader->optionalString(
            $attributes,
            ['repository-class', 'repositoryClass'],
            'entity',
            $file,
        );

        if ($repositoryClass !== null) {
            $repositoryClass = ltrim(trim($repositoryClass), '\\');

            if ($repositoryClass === '') {
                throw new MappingException("Entity '{$name}' has an empty repository class in '{$file}'");
            }
        }

        $softDeleteProperty = null;
        $properties = [];
        $associations = [];
        $usedNames = [];

        foreach ($this->reader->childElements($element, $file) as $child) {
            if ($child->tagName === 'soft-delete') {
                if ($softDeleteProperty !== null) {
                    throw new MappingException("Entity '{$name}' declares multiple <soft-delete> elements in '{$file}'");
                }

                $softAttributes = $this->reader->attributes($child, ['field', 'name'], $file);
                $softDeleteProperty = $this->reader->requiredString($softAttributes, ['field', 'name'], 'soft-delete', $file);
                continue;
            }

            if ($child->tagName === 'id' || $child->tagName === 'field' || $child->tagName === 'version') {
                $property = $this->parseProperty($child, $file, $child->tagName);
                $fieldName = $property['name'];
                $isAssociation = false;
            } else {
                $association = match ($child->tagName) {
                    'one-to-one' => $this->parseAssociation($child, $file, AssociationMetadata::ONE_TO_ONE),
                    'many-to-one' => $this->parseAssociation($child, $file, AssociationMetadata::MANY_TO_ONE),
                    'one-to-many' => $this->parseAssociation($child, $file, AssociationMetadata::ONE_TO_MANY),
                    'many-to-many' => $this->parseAssociation($child, $file, AssociationMetadata::MANY_TO_MANY),
                    default => throw new MappingException(
                        "Unknown element <{$child->tagName}> inside <entity> in '{$file}'",
                    ),
                };
                $fieldName = $association['field'];
                $isAssociation = true;
            }

            $key = strtolower($fieldName);

            if (isset($usedNames[$key])) {
                throw new MappingException("Duplicate field '{$fieldName}' in entity '{$name}' in '{$file}'");
            }

            $usedNames[$key] = true;

            if ($isAssociation) {
                $associations[] = $association;
            } else {
                $properties[] = $property;
            }
        }

        return [
            'name' => $name,
            'table' => $table,
            'repositoryClass' => $repositoryClass,
            'softDeleteProperty' => $softDeleteProperty,
            'properties' => $properties,
            'associations' => $associations,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseProperty(DOMElement $element, string $file, string $kind): array
    {
        $tag = $element->tagName;
        $allowed = ['name', 'type', 'column', 'nullable', 'default', 'unique', 'length', 'precision', 'scale'];

        if ($kind !== 'version') {
            $allowed[] = 'primary';
            $allowed[] = 'generated';
        }

        $attributes = $this->reader->attributes($element, $allowed, $file);
        $name = $this->reader->requiredString($attributes, ['name'], $tag, $file);

        if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $name) !== 1) {
            throw new MappingException("Invalid property name '{$name}' on <{$tag}> in '{$file}'");
        }

        $type = $this->reader->requiredString($attributes, ['type'], $tag, $file);

        if (!in_array($type, Column::TYPES, true)) {
            throw new MappingException("Invalid column type '{$type}' on <{$tag} name=\"{$name}\"> in '{$file}'");
        }

        if ($kind === 'version' && !in_array($type, ['int', 'bigint', 'smallint'], true)) {
            throw new MappingException("Version property '{$name}' must have an integer column type in '{$file}'");
        }

        $column = null;
        $columnRaw = $this->reader->attr($attributes, ['column'], $tag, $file);

        if ($columnRaw !== null) {
            $column = trim($columnRaw);

            if ($column === '') {
                throw new MappingException("Column name must not be empty on <{$tag} name=\"{$name}\"> in '{$file}'");
            }
        }

        $primary = $kind === 'id' ? $this->reader->boolAttr($attributes, ['primary'], $tag, $file, true) : $this->reader->boolAttr($attributes, ['primary'], $tag, $file, false);
        $generated = $kind === 'version' ? false : $this->reader->boolAttr($attributes, ['generated'], $tag, $file, false);
        $nullable = $this->reader->boolAttr($attributes, ['nullable'], $tag, $file, false);
        $unique = $this->reader->boolAttr($attributes, ['unique'], $tag, $file, false);
        $length = $this->reader->intAttr($attributes, ['length'], $tag, $file, null);
        $precision = $this->reader->intAttr($attributes, ['precision'], $tag, $file, null);
        $scale = $this->reader->intAttr($attributes, ['scale'], $tag, $file, null);

        if ($length !== null && $length < 1) {
            throw new MappingException("Column length must be a positive integer on <{$tag} name=\"{$name}\"> in '{$file}'");
        }

        if ($precision !== null && $precision < 1) {
            throw new MappingException("Column precision must be a positive integer on <{$tag} name=\"{$name}\"> in '{$file}'");
        }

        if ($scale !== null && $scale < 0) {
            throw new MappingException("Column scale must not be negative on <{$tag} name=\"{$name}\"> in '{$file}'");
        }

        if ($precision !== null && $scale !== null && $scale > $precision) {
            throw new MappingException("Column scale must not exceed precision on <{$tag} name=\"{$name}\"> in '{$file}'");
        }

        if ($generated && !$primary) {
            throw new MappingException("Generated column must be a primary key on <{$tag} name=\"{$name}\"> in '{$file}'");
        }

        $default = null;

        if (array_key_exists('default', $attributes)) {
            $default = $this->reader->parseDefault($attributes['default'], $type, $name, $file);
        }

        return [
            'name' => $name,
            'column' => $column,
            'type' => $type,
            'primary' => $primary,
            'generated' => $generated,
            'nullable' => $nullable,
            'length' => $length,
            'precision' => $precision,
            'scale' => $scale,
            'default' => $default,
            'unique' => $unique,
            'isVersion' => $kind === 'version',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseAssociation(DOMElement $element, string $file, string $type): array
    {
        $tag = $element->tagName;
        $allowed = match ($type) {
            AssociationMetadata::ONE_TO_ONE => [
                'field', 'target-entity', 'targetEntity', 'mapped-by', 'mappedBy',
                'inversed-by', 'inversedBy', 'cascade', 'orphan-removal', 'orphanRemoval',
                'fetch', 'nullable', 'column', 'join-column', 'joinColumn',
            ],
            AssociationMetadata::MANY_TO_ONE => [
                'field', 'target-entity', 'targetEntity', 'column', 'join-column', 'joinColumn',
                'inversed-by', 'inversedBy', 'nullable', 'cascade', 'fetch',
            ],
            AssociationMetadata::ONE_TO_MANY => [
                'field', 'target-entity', 'targetEntity', 'mapped-by', 'mappedBy',
                'cascade', 'orphan-removal', 'orphanRemoval', 'fetch', 'order-by', 'orderBy',
                'nullable',
            ],
            AssociationMetadata::MANY_TO_MANY => [
                'field', 'target-entity', 'targetEntity', 'join-table', 'joinTable',
                'join-column', 'joinColumn', 'join-columns', 'joinColumns',
                'inverse-join-column', 'inverseJoinColumn', 'inverse-join-columns', 'inverseJoinColumns',
                'mapped-by', 'mappedBy', 'inversed-by', 'inversedBy', 'cascade', 'fetch',
                'orphan-removal', 'orphanRemoval', 'nullable', 'order-by', 'orderBy',
            ],
            default => throw new MappingException("Unsupported association type '{$type}' in '{$file}'"),
        };
        $attributes = $this->reader->attributes($element, $allowed, $file);
        $field = $this->reader->requiredString($attributes, ['field'], $tag, $file);

        if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $field) !== 1) {
            throw new MappingException("Invalid association field '{$field}' on <{$tag}> in '{$file}'");
        }

        $targetEntity = ltrim($this->reader->requiredString($attributes, ['target-entity', 'targetEntity'], $tag, $file), '\\');

        if ($targetEntity === '' || preg_match('/\s/', $targetEntity) === 1) {
            throw new MappingException("Invalid target entity '{$targetEntity}' on <{$tag} field=\"{$field}\"> in '{$file}'");
        }

        $mappedBy = $this->reader->optionalString($attributes, ['mapped-by', 'mappedBy'], $tag, $file);
        $inversedBy = $this->reader->optionalString($attributes, ['inversed-by', 'inversedBy'], $tag, $file);

        if ($type === AssociationMetadata::ONE_TO_MANY && $mappedBy === null) {
            throw new MappingException("OneToMany '{$field}' must define mappedBy in '{$file}'");
        }

        if (
            ($type === AssociationMetadata::ONE_TO_ONE || $type === AssociationMetadata::MANY_TO_MANY)
            && $mappedBy !== null
            && $inversedBy !== null
        ) {
            throw new MappingException("<{$tag} field=\"{$field}\"> cannot define both mappedBy and inversedBy in '{$file}'");
        }

        $cascade = $this->reader->parseCascade($attributes, $tag, $file);
        $fetch = strtolower($this->reader->attr($attributes, ['fetch'], $tag, $file, 'lazy') ?? 'lazy');
        AssociationUtils::validateFetch($fetch);
        $orphanRemoval = $this->reader->boolAttr($attributes, ['orphan-removal', 'orphanRemoval'], $tag, $file, false);
        $nullable = $this->reader->optionalBoolAttr($attributes, ['nullable'], $tag, $file);
        $column = null;
        $columnRaw = $this->reader->attr($attributes, ['column', 'join-column', 'joinColumn'], $tag, $file);

        if ($columnRaw !== null) {
            $column = trim($columnRaw);
            $this->reader->assertNotEmpty($column, 'join column', $tag, $file);

            if (str_contains($column, ',')) {
                throw new MappingException("Attribute on <{$tag} field=\"{$field}\"> must be a single column name in '{$file}'");
            }
        }

        $joinTable = $this->reader->optionalString($attributes, ['join-table', 'joinTable'], $tag, $file);
        $joinColumns = [];
        $inverseJoinColumns = [];
        $orderBy = [];

        if ($type === AssociationMetadata::ONE_TO_ONE || $type === AssociationMetadata::MANY_TO_ONE) {
            if ($joinTable !== null) {
                throw new MappingException("Association '{$field}' cannot define join-table in '{$file}'");
            }
        }

        if ($type === AssociationMetadata::MANY_TO_MANY) {
            if ($column !== null) {
                $joinColumns[] = $column;
            }

            $joinColumnsRaw = $this->reader->attr($attributes, ['join-columns', 'joinColumns'], $tag, $file);

            if ($joinColumnsRaw !== null) {
                $joinColumns = array_merge($joinColumns, $this->reader->parseColumnList($joinColumnsRaw, 'join-columns', $tag, $file));
            }

            $inverseRaw = $this->reader->attr($attributes, ['inverse-join-column', 'inverseJoinColumn'], $tag, $file);

            if ($inverseRaw !== null) {
                $inverse = trim($inverseRaw);
                $this->reader->assertNotEmpty($inverse, 'inverse join column', $tag, $file);

                if (str_contains($inverse, ',')) {
                    throw new MappingException("Attribute on <{$tag} field=\"{$field}\"> must be a single column name in '{$file}'");
                }

                $inverseJoinColumns[] = $inverse;
            }

            $inverseListRaw = $this->reader->attr($attributes, ['inverse-join-columns', 'inverseJoinColumns'], $tag, $file);

            if ($inverseListRaw !== null) {
                $inverseJoinColumns = array_merge($inverseJoinColumns, $this->reader->parseColumnList($inverseListRaw, 'inverse-join-columns', $tag, $file));
            }
        }

        $orderByRaw = $this->reader->attr($attributes, ['order-by', 'orderBy'], $tag, $file);

        if ($orderByRaw !== null) {
            $orderBy = $this->reader->parseOrderByString($orderByRaw, $tag, $field, $file);
        }

        foreach ($this->reader->childElements($element, $file) as $child) {
            if ($child->tagName === 'order-by') {
                $this->parseOrderByChild($child, $type, $tag, $file, $orderBy);

                continue;
            }

            if ($child->tagName === 'join-column' || $child->tagName === 'inverse-join-column') {
                $this->parseJoinColumnChild(
                    $child,
                    $type,
                    $tag,
                    $field,
                    $file,
                    $column,
                    $joinColumns,
                    $inverseJoinColumns,
                );

                continue;
            }

            throw new MappingException("Unknown element <{$child->tagName}> inside <{$tag}> in '{$file}'");
        }

        if ($type === AssociationMetadata::MANY_TO_MANY) {
            $this->reader->assertUniqueColumns($joinColumns, 'join-columns', $field, $file);
            $this->reader->assertUniqueColumns($inverseJoinColumns, 'inverse-join-columns', $field, $file);
        }

        if ($type === AssociationMetadata::ONE_TO_MANY && $column !== null) {
            throw new MappingException("OneToMany '{$field}' cannot define a join column in '{$file}'");
        }

        return [
            'field' => $field,
            'type' => $type,
            'targetEntity' => $targetEntity,
            'mappedBy' => $mappedBy,
            'inversedBy' => $inversedBy,
            'cascade' => $cascade,
            'orphanRemoval' => $orphanRemoval,
            'fetch' => $fetch,
            'nullable' => $nullable,
            'column' => $type === AssociationMetadata::MANY_TO_MANY ? null : $column,
            'joinTable' => $joinTable,
            'joinColumns' => $joinColumns,
            'inverseJoinColumns' => $inverseJoinColumns,
            'orderBy' => $orderBy,
        ];
    }

    /**
     * @param array<string, string> $orderBy
     */
    private function parseOrderByChild(
        DOMElement $child,
        string $type,
        string $tag,
        string $file,
        array &$orderBy,
    ): void {
        if ($type !== AssociationMetadata::ONE_TO_MANY && $type !== AssociationMetadata::MANY_TO_MANY) {
            throw new MappingException("Unknown element <order-by> inside <{$tag}> in '{$file}'");
        }

        $childAttributes = $this->reader->attributes($child, ['field', 'direction'], $file);
        $orderField = $this->reader->requiredString($childAttributes, ['field'], 'order-by', $file);
        $direction = strtoupper($this->reader->attr($childAttributes, ['direction'], 'order-by', $file, 'ASC') ?? 'ASC');

        if ($direction !== 'ASC' && $direction !== 'DESC') {
            throw new MappingException("Invalid order-by direction '{$direction}' in '{$file}'");
        }

        if (isset($orderBy[$orderField])) {
            throw new MappingException("Duplicate order-by field '{$orderField}' in '{$file}'");
        }

        $orderBy[$orderField] = $direction;
    }

    /**
     * @param list<string> $joinColumns
     * @param list<string> $inverseJoinColumns
     */
    private function parseJoinColumnChild(
        DOMElement $child,
        string $type,
        string $tag,
        string $field,
        string $file,
        ?string &$column,
        array &$joinColumns,
        array &$inverseJoinColumns,
    ): void {
        if ($type !== AssociationMetadata::MANY_TO_MANY && $type !== AssociationMetadata::ONE_TO_ONE && $type !== AssociationMetadata::MANY_TO_ONE) {
            throw new MappingException("Unknown element <{$child->tagName}> inside <{$tag}> in '{$file}'");
        }

        $childAttributes = $this->reader->attributes($child, ['name'], $file);
        $columnName = $this->reader->requiredString($childAttributes, ['name'], $child->tagName, $file);

        if ($child->tagName === 'join-column') {
            if ($type === AssociationMetadata::MANY_TO_MANY) {
                $joinColumns[] = $columnName;
            } elseif ($column === null) {
                $column = $columnName;
            } else {
                throw new MappingException("Duplicate join column definition for '{$field}' in '{$file}'");
            }

            return;
        }

        if ($type !== AssociationMetadata::MANY_TO_MANY) {
            throw new MappingException("Unknown element <inverse-join-column> inside <{$tag}> in '{$file}'");
        }

        $inverseJoinColumns[] = $columnName;
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_int($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
