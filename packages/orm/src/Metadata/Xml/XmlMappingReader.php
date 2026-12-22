<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata\Xml;

use DOMElement;
use DOMNode;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Internal\AssociationUtils;

/**
 * Low-level XML attribute/element readers and scalar value parsers for ORM mappings.
 *
 * @internal
 */
final class XmlMappingReader
{
    /**
     * @param array<string, string> $attributes
     * @return list<string>
     */
    public function parseCascade(array $attributes, string $tag, string $file): array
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
    public function parseColumnList(string $raw, string $attribute, string $tag, string $file): array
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
    public function parseOrderByString(string $raw, string $tag, string $field, string $file): array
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

    public function parseDefault(string $raw, string $type, string $property, string $file): mixed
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
    public function assertUniqueColumns(array $columns, string $context, string $field, string $file): void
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
    public function attributes(DOMElement $element, array $allowed, string $file): array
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
    public function childElements(DOMElement $parent, string $file): array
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
    public function attr(array $attributes, array $names, string $element, string $file, ?string $default = null): ?string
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
    public function requiredString(array $attributes, array $names, string $element, string $file): string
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
    public function optionalString(array $attributes, array $names, string $element, string $file): ?string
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
    public function boolAttr(array $attributes, array $names, string $element, string $file, bool $default): bool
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
    public function optionalBoolAttr(array $attributes, array $names, string $element, string $file): ?bool
    {
        $value = $this->attr($attributes, $names, $element, $file);

        if ($value === null) {
            return null;
        }

        return $this->parseBool($value, $names[0], $element, $file);
    }

    public function parseBool(string $value, string $attribute, string $element, string $file): bool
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
    public function intAttr(array $attributes, array $names, string $element, string $file, ?int $default): ?int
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

    public function assertNotEmpty(string $value, string $context, string $element, string $file): void
    {
        if ($value === '') {
            throw new MappingException("Empty {$context} on <{$element}> in '{$file}'");
        }
    }

    public static function tableFromClass(string $class): string
    {
        $position = strrpos($class, '\\');
        $short = $position === false ? $class : substr($class, $position + 1);

        return self::toSnake($short);
    }

    public static function toSnake(string $name): string
    {
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $name);

        return strtolower($snake ?? $name);
    }
}
