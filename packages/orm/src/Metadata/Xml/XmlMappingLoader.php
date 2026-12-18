<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata\Xml;

use DOMDocument;
use DOMElement;
use DOMNode;
use Renesans\Orm\Attribute\Column;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Internal\AssociationUtils;
use Renesans\Orm\Metadata\AssociationMetadata;

final class XmlMappingLoader
{
    /** @var list<string> */
    private readonly array $paths;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $entities = null;

    /** @var array<string, string> */
    private array $entityIndex = [];

    /**
     * @param array<int, mixed> $paths
     */
    public function __construct(array $paths = [])
    {
        $normalized = [];

        foreach ($paths as $path) {
            if (!is_string($path) || trim($path) === '') {
                throw new MappingException('XML mapping path must be a non-empty string');
            }

            if (!file_exists($path)) {
                throw new MappingException("XML mapping path '{$path}' does not exist");
            }

            $normalized[] = $path;
        }

        $this->paths = $normalized;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function load(): array
    {
        if ($this->entities !== null) {
            return $this->entities;
        }

        $entities = [];
        $index = [];

        foreach ($this->resolveFiles() as $file) {
            foreach ($this->parseFile($file) as $entity) {
                $name = $entity['name'];
                $key = strtolower($name);

                if (isset($index[$key])) {
                    throw new MappingException("Duplicate XML mapping for entity '{$name}'");
                }

                $index[$key] = $name;
                $entities[$name] = $entity;
            }
        }

        $this->entities = $entities;
        $this->entityIndex = $index;

        return $this->entities;
    }

    public function has(string $class): bool
    {
        $this->load();
        $normalized = ltrim($class, '\\');

        return isset($this->entityIndex[strtolower($normalized)]);
    }

    /**
     * @return list<string>
     */
    public function classes(): array
    {
        $this->load();

        return array_keys($this->entities);
    }

    /**
     * @return array<string, mixed>
     */
    public function getRaw(string $class): array
    {
        $this->load();
        $normalized = ltrim($class, '\\');
        $key = strtolower($normalized);

        if (!isset($this->entityIndex[$key])) {
            throw new MappingException("No XML mapping found for entity '{$normalized}'");
        }

        return $this->entities[$this->entityIndex[$key]];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getEntityMapping(string $class): ?array
    {
        if (!$this->has($class)) {
            return null;
        }

        return $this->getRaw($class);
    }

    /**
     * @return list<string>
     */
    private function resolveFiles(): array
    {
        $files = [];

        foreach ($this->paths as $path) {
            if (is_dir($path)) {
                $found = glob(rtrim($path, '/\\') . DIRECTORY_SEPARATOR . '*.xml');

                if ($found === false) {
                    throw new MappingException("Unable to read XML mapping directory '{$path}'");
                }

                sort($found, SORT_STRING);

                foreach ($found as $file) {
                    $files[] = $file;
                }

                continue;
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
    private function parseFile(string $file): array
    {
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

        $this->attributes($root, [], $file);
        $entities = [];

        foreach ($this->childElements($root, $file) as $child) {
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
        $attributes = $this->attributes($element, ['name', 'table'], $file);
        $name = ltrim($this->requiredString($attributes, ['name'], 'entity', $file), '\\');

        if ($name === '' || preg_match('/\s/', $name) === 1) {
            throw new MappingException("Invalid entity class name in '{$file}'");
        }

        $tableRaw = $this->attr($attributes, ['table'], 'entity', $file);
        $table = null;

        if ($tableRaw !== null) {
            $table = trim($tableRaw);

            if ($table === '') {
                throw new MappingException("Entity '{$name}' has an empty table name in '{$file}'");
            }
        }

        $table ??= self::tableFromClass($name);
        $properties = [];
        $associations = [];
        $usedNames = [];

        foreach ($this->childElements($element, $file) as $child) {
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

        $attributes = $this->attributes($element, $allowed, $file);
        $name = $this->requiredString($attributes, ['name'], $tag, $file);

        if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $name) !== 1) {
            throw new MappingException("Invalid property name '{$name}' on <{$tag}> in '{$file}'");
        }

        $type = $this->requiredString($attributes, ['type'], $tag, $file);

        if (!in_array($type, Column::TYPES, true)) {
            throw new MappingException("Invalid column type '{$type}' on <{$tag} name=\"{$name}\"> in '{$file}'");
        }

        if ($kind === 'version' && !in_array($type, ['int', 'bigint', 'smallint'], true)) {
            throw new MappingException("Version property '{$name}' must have an integer column type in '{$file}'");
        }

        $column = null;
        $columnRaw = $this->attr($attributes, ['column'], $tag, $file);

        if ($columnRaw !== null) {
            $column = trim($columnRaw);

            if ($column === '') {
                throw new MappingException("Column name must not be empty on <{$tag} name=\"{$name}\"> in '{$file}'");
            }
        }

        $primary = $kind === 'id' ? $this->boolAttr($attributes, ['primary'], $tag, $file, true) : $this->boolAttr($attributes, ['primary'], $tag, $file, false);
        $generated = $kind === 'version' ? false : $this->boolAttr($attributes, ['generated'], $tag, $file, false);
        $nullable = $this->boolAttr($attributes, ['nullable'], $tag, $file, false);
        $unique = $this->boolAttr($attributes, ['unique'], $tag, $file, false);
        $length = $this->intAttr($attributes, ['length'], $tag, $file, null);
        $precision = $this->intAttr($attributes, ['precision'], $tag, $file, null);
        $scale = $this->intAttr($attributes, ['scale'], $tag, $file, null);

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
            $default = $this->parseDefault($attributes['default'], $type, $name, $file);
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
        $attributes = $this->attributes($element, $allowed, $file);
        $field = $this->requiredString($attributes, ['field'], $tag, $file);

        if (preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $field) !== 1) {
            throw new MappingException("Invalid association field '{$field}' on <{$tag}> in '{$file}'");
        }

        $targetEntity = ltrim($this->requiredString($attributes, ['target-entity', 'targetEntity'], $tag, $file), '\\');

        if ($targetEntity === '' || preg_match('/\s/', $targetEntity) === 1) {
            throw new MappingException("Invalid target entity '{$targetEntity}' on <{$tag} field=\"{$field}\"> in '{$file}'");
        }

        $mappedBy = $this->optionalString($attributes, ['mapped-by', 'mappedBy'], $tag, $file);
        $inversedBy = $this->optionalString($attributes, ['inversed-by', 'inversedBy'], $tag, $file);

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

        $cascade = $this->parseCascade($attributes, $tag, $file);
        $fetch = strtolower($this->attr($attributes, ['fetch'], $tag, $file, 'lazy') ?? 'lazy');
        AssociationUtils::validateFetch($fetch);
        $orphanRemoval = $this->boolAttr($attributes, ['orphan-removal', 'orphanRemoval'], $tag, $file, false);
        $nullable = $this->optionalBoolAttr($attributes, ['nullable'], $tag, $file);
        $column = null;
        $columnRaw = $this->attr($attributes, ['column', 'join-column', 'joinColumn'], $tag, $file);

        if ($columnRaw !== null) {
            $column = trim($columnRaw);
            $this->assertNotEmpty($column, 'join column', $tag, $file);

            if (str_contains($column, ',')) {
                throw new MappingException("Attribute on <{$tag} field=\"{$field}\"> must be a single column name in '{$file}'");
            }
        }

        $joinTable = $this->optionalString($attributes, ['join-table', 'joinTable'], $tag, $file);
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

            $joinColumnsRaw = $this->attr($attributes, ['join-columns', 'joinColumns'], $tag, $file);

            if ($joinColumnsRaw !== null) {
                $joinColumns = array_merge($joinColumns, $this->parseColumnList($joinColumnsRaw, 'join-columns', $tag, $file));
            }

            $inverseRaw = $this->attr($attributes, ['inverse-join-column', 'inverseJoinColumn'], $tag, $file);

            if ($inverseRaw !== null) {
                $inverse = trim($inverseRaw);
                $this->assertNotEmpty($inverse, 'inverse join column', $tag, $file);

                if (str_contains($inverse, ',')) {
                    throw new MappingException("Attribute on <{$tag} field=\"{$field}\"> must be a single column name in '{$file}'");
                }

                $inverseJoinColumns[] = $inverse;
            }

            $inverseListRaw = $this->attr($attributes, ['inverse-join-columns', 'inverseJoinColumns'], $tag, $file);

            if ($inverseListRaw !== null) {
                $inverseJoinColumns = array_merge($inverseJoinColumns, $this->parseColumnList($inverseListRaw, 'inverse-join-columns', $tag, $file));
            }
        }

        $orderByRaw = $this->attr($attributes, ['order-by', 'orderBy'], $tag, $file);

        if ($orderByRaw !== null) {
            $orderBy = $this->parseOrderByString($orderByRaw, $tag, $field, $file);
        }

        foreach ($this->childElements($element, $file) as $child) {
            if ($child->tagName === 'order-by') {
                if ($type !== AssociationMetadata::ONE_TO_MANY && $type !== AssociationMetadata::MANY_TO_MANY) {
                    throw new MappingException("Unknown element <order-by> inside <{$tag}> in '{$file}'");
                }

                $childAttributes = $this->attributes($child, ['field', 'direction'], $file);
                $orderField = $this->requiredString($childAttributes, ['field'], 'order-by', $file);
                $direction = strtoupper($this->attr($childAttributes, ['direction'], 'order-by', $file, 'ASC') ?? 'ASC');

                if ($direction !== 'ASC' && $direction !== 'DESC') {
                    throw new MappingException("Invalid order-by direction '{$direction}' in '{$file}'");
                }

                if (isset($orderBy[$orderField])) {
                    throw new MappingException("Duplicate order-by field '{$orderField}' in '{$file}'");
                }

                $orderBy[$orderField] = $direction;

                continue;
            }

            if ($child->tagName === 'join-column' || $child->tagName === 'inverse-join-column') {
                if ($type !== AssociationMetadata::MANY_TO_MANY && $type !== AssociationMetadata::ONE_TO_ONE && $type !== AssociationMetadata::MANY_TO_ONE) {
                    throw new MappingException("Unknown element <{$child->tagName}> inside <{$tag}> in '{$file}'");
                }

                $childAttributes = $this->attributes($child, ['name'], $file);
                $columnName = $this->requiredString($childAttributes, ['name'], $child->tagName, $file);

                if ($child->tagName === 'join-column') {
                    if ($type === AssociationMetadata::MANY_TO_MANY) {
                        $joinColumns[] = $columnName;
                    } elseif ($column === null) {
                        $column = $columnName;
                    } else {
                        throw new MappingException("Duplicate join column definition for '{$field}' in '{$file}'");
                    }
                } else {
                    if ($type !== AssociationMetadata::MANY_TO_MANY) {
                        throw new MappingException("Unknown element <inverse-join-column> inside <{$tag}> in '{$file}'");
                    }

                    $inverseJoinColumns[] = $columnName;
                }

                continue;
            }

            throw new MappingException("Unknown element <{$child->tagName}> inside <{$tag}> in '{$file}'");
        }

        if ($type === AssociationMetadata::MANY_TO_MANY) {
            $this->assertUniqueColumns($joinColumns, 'join-columns', $field, $file);
            $this->assertUniqueColumns($inverseJoinColumns, 'inverse-join-columns', $field, $file);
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
     * @param array<string, string> $attributes
     * @return list<string>
     */
    private function parseCascade(array $attributes, string $tag, string $file): array
    {
        $raw = $this->attr($attributes, ['cascade'], $tag, $file);

        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $result = [];

        foreach (explode(',', $raw) as $part) {
            $value = strtolower(trim($part));

            if ($value === '') {
                throw new MappingException("Invalid cascade value '' on <{$tag}> in '{$file}'");
            }

            $result[] = $value;
        }

        AssociationUtils::validateCascade($result);

        return array_values(array_unique($result));
    }

    /**
     * @return list<string>
     */
    private function parseColumnList(string $raw, string $attribute, string $tag, string $file): array
    {
        if (trim($raw) === '') {
            throw new MappingException("Attribute '{$attribute}' must not be empty on <{$tag}> in '{$file}'");
        }

        $result = [];

        foreach (explode(',', $raw) as $part) {
            $value = trim($part);

            if ($value === '') {
                throw new MappingException("Invalid column list in '{$attribute}' on <{$tag}> in '{$file}'");
            }

            $result[] = $value;
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function parseOrderByString(string $raw, string $tag, string $field, string $file): array
    {
        if (trim($raw) === '') {
            throw new MappingException("Attribute 'order-by' must not be empty on <{$tag} field=\"{$field}\"> in '{$file}'");
        }

        $result = [];

        foreach (explode(',', $raw) as $part) {
            $items = preg_split('/\s+/', trim($part)) ?: [];
            $count = count($items);

            if ($count === 0 || $count > 2 || $items[0] === '') {
                throw new MappingException("Invalid order-by definition '{$part}' on <{$tag} field=\"{$field}\"> in '{$file}'");
            }

            $orderField = $items[0];
            $direction = strtoupper($items[1] ?? 'ASC');

            if ($direction !== 'ASC' && $direction !== 'DESC') {
                throw new MappingException("Invalid order-by direction '{$items[1]}' on <{$tag} field=\"{$field}\"> in '{$file}'");
            }

            if (isset($result[$orderField])) {
                throw new MappingException("Duplicate order-by field '{$orderField}' in '{$file}'");
            }

            $result[$orderField] = $direction;
        }

        return $result;
    }

    private function parseDefault(string $raw, string $type, string $property, string $file): mixed
    {
        if (in_array($type, ['int', 'bigint', 'smallint'], true)) {
            $trimmed = trim($raw);

            if (preg_match('/^-?\d+$/', $trimmed) !== 1) {
                throw new MappingException("Invalid default value '{$raw}' for integer property '{$property}' in '{$file}'");
            }

            return (int) $trimmed;
        }

        if ($type === 'float' || $type === 'decimal') {
            $trimmed = trim($raw);

            if ($trimmed === '' || !is_numeric($trimmed)) {
                throw new MappingException("Invalid default value '{$raw}' for numeric property '{$property}' in '{$file}'");
            }

            return (float) $trimmed;
        }

        if ($type === 'bool') {
            $lower = strtolower(trim($raw));

            return match ($lower) {
                'true', '1' => true,
                'false', '0' => false,
                default => throw new MappingException("Invalid default value '{$raw}' for boolean property '{$property}' in '{$file}'"),
            };
        }

        if ($type === 'json') {
            try {
                return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                throw new MappingException("Invalid default JSON value for property '{$property}' in '{$file}': {$error->getMessage()}", 0, $error);
            }
        }

        return $raw;
    }

    /**
     * @param list<string> $columns
     */
    private function assertUniqueColumns(array $columns, string $context, string $field, string $file): void
    {
        $seen = [];

        foreach ($columns as $column) {
            $key = strtolower($column);

            if (isset($seen[$key])) {
                throw new MappingException("Duplicate {$context} '{$column}' on association '{$field}' in '{$file}'");
            }

            $seen[$key] = true;
        }
    }

    /**
     * @param list<string> $allowed
     * @return array<string, string>
     */
    private function attributes(DOMElement $element, array $allowed, string $file): array
    {
        $result = [];

        foreach ($element->attributes as $attribute) {
            $name = $attribute->nodeName;

            if (!in_array($name, $allowed, true)) {
                throw new MappingException(
                    "Unknown attribute '{$name}' on <{$element->tagName}> in '{$file}'",
                );
            }

            $result[$name] = $attribute->nodeValue ?? '';
        }

        return $result;
    }

    /**
     * @return list<DOMElement>
     */
    private function childElements(DOMElement $parent, string $file): array
    {
        $result = [];

        /** @var DOMNode $node */
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $result[] = $node;

                continue;
            }

            if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
                if (trim($node->nodeValue ?? '') !== '') {
                    throw new MappingException("Unexpected text content inside <{$parent->tagName}> in '{$file}'");
                }

                continue;
            }

            if ($node->nodeType === XML_COMMENT_NODE || $node->nodeType === XML_PI_NODE) {
                continue;
            }

            throw new MappingException("Unexpected XML node inside <{$parent->tagName}> in '{$file}'");
        }

        return $result;
    }

    /**
     * @param array<string, string> $attributes
     * @param list<string> $names
     */
    private function attr(array $attributes, array $names, string $element, string $file, ?string $default = null): ?string
    {
        $found = null;
        $used = null;

        foreach ($names as $name) {
            if (!array_key_exists($name, $attributes)) {
                continue;
            }

            if ($used !== null) {
                throw new MappingException(
                    "Duplicate attribute '{$used}'/'{$name}' on <{$element}> in '{$file}'",
                );
            }

            $used = $name;
            $found = $attributes[$name];
        }

        return $used === null ? $default : $found;
    }

    /**
     * @param array<string, string> $attributes
     * @param list<string> $names
     */
    private function requiredString(array $attributes, array $names, string $element, string $file): string
    {
        $value = $this->attr($attributes, $names, $element, $file);

        if ($value === null || trim($value) === '') {
            throw new MappingException("Element <{$element}> is missing required attribute '{$names[0]}' in '{$file}'");
        }

        return trim($value);
    }

    /**
     * @param array<string, string> $attributes
     * @param list<string> $names
     */
    private function optionalString(array $attributes, array $names, string $element, string $file): ?string
    {
        $value = $this->attr($attributes, $names, $element, $file);

        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        return $trimmed;
    }

    /**
     * @param array<string, string> $attributes
     * @param list<string> $names
     */
    private function boolAttr(array $attributes, array $names, string $element, string $file, bool $default): bool
    {
        $value = $this->attr($attributes, $names, $element, $file);

        if ($value === null) {
            return $default;
        }

        return $this->parseBool($value, $names[0], $element, $file);
    }

    /**
     * @param array<string, string> $attributes
     * @param list<string> $names
     */
    private function optionalBoolAttr(array $attributes, array $names, string $element, string $file): ?bool
    {
        $value = $this->attr($attributes, $names, $element, $file);

        if ($value === null) {
            return null;
        }

        return $this->parseBool($value, $names[0], $element, $file);
    }

    private function parseBool(string $value, string $attribute, string $element, string $file): bool
    {
        $lower = strtolower(trim($value));

        return match ($lower) {
            'true', '1' => true,
            'false', '0' => false,
            default => throw new MappingException(
                "Invalid boolean value '{$value}' for attribute '{$attribute}' on <{$element}> in '{$file}'",
            ),
        };
    }

    /**
     * @param array<string, string> $attributes
     * @param list<string> $names
     */
    private function intAttr(array $attributes, array $names, string $element, string $file, ?int $default): ?int
    {
        $value = $this->attr($attributes, $names, $element, $file);

        if ($value === null) {
            return $default;
        }

        $trimmed = trim($value);

        if (preg_match('/^-?\d+$/', $trimmed) !== 1) {
            throw new MappingException(
                "Invalid integer value '{$value}' for attribute '{$names[0]}' on <{$element}> in '{$file}'",
            );
        }

        return (int) $trimmed;
    }

    private function assertNotEmpty(string $value, string $context, string $element, string $file): void
    {
        if ($value === '') {
            throw new MappingException("Empty {$context} on <{$element}> in '{$file}'");
        }
    }

    private static function tableFromClass(string $class): string
    {
        $position = strrpos($class, '\\');
        $short = $position === false ? $class : substr($class, $position + 1);

        return self::toSnake($short);
    }

    private static function toSnake(string $name): string
    {
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $name);

        return strtolower($snake ?? $name);
    }
}
