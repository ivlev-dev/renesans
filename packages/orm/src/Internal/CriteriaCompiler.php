<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use Renesans\Orm\EntityManager;
use Renesans\Orm\Exception\MappingException;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;

/**
 * Compiles doctrine-like criteria arrays into parameterized SQL conditions.
 *
 * Supported value forms:
 *   ['field' => 'value']                       -> field = ?
 *   ['field' => null]                          -> field IS NULL
 *   ['field' => [1, 2]]                        -> field IN (?, ?)
 *   ['field' => ['>=' => 5, '<' => 10]]        -> field >= ? AND field < ?
 *   ['field' => ['$gte' => 5]]                 -> same as '>='
 *   ['field' => ['IN' => [1, 2], '!= ' => ...]]
 *   ['OR' => [['a' => 1], ['b' => 2]]]         -> (a = ? OR b = ?)
 *   ['$or' => ['a' => 1, 'b' => 2]]            -> (a = ? OR b = ?)
 *
 * Operators: =, !=, <>, >, >=, <, <=, IN, NOT IN, LIKE, NOT LIKE, IS NULL,
 * IS NOT NULL, BETWEEN, NOT BETWEEN and $eq/$ne/$gt/$gte/$lt/$lte/$in/$nin/
 * $like/$between aliases.
 */
final class CriteriaCompiler
{
    private readonly string $driver;

    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly ClassMetadata $metadata,
        private readonly ?string $alias = null,
    ) {
        $this->driver = SqlHelper::normalizeDriver($entityManager->getConnection()->getDriverName());
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @return array{sql: string, params: list<mixed>}
     */
    public function compile(array $criteria): array
    {
        $parts = [];
        $params = [];

        foreach ($criteria as $field => $value) {
            if (!is_string($field) || trim($field) === '') {
                throw new MappingException('Criteria field name must be a non-empty string');
            }

            $group = $this->groupOperator($field);

            if ($group !== null) {
                $groupSql = $this->compileGroup($group, $value, $params);

                if ($groupSql !== null) {
                    $parts[] = $groupSql;
                }

                continue;
            }

            foreach ($this->compileField($field, $value, $params) as $condition) {
                $parts[] = $condition;
            }
        }

        return [
            'sql' => implode(' AND ', $parts),
            'params' => $params,
        ];
    }

    private function groupOperator(string $field): ?string
    {
        $normalized = strtoupper($field);
        $normalized = str_starts_with($normalized, '$') ? substr($normalized, 1) : $normalized;

        if ($normalized === 'OR') {
            return 'OR';
        }

        if ($normalized === 'AND') {
            return 'AND';
        }

        return null;
    }

    /**
     * @param list<mixed> $params
     */
    private function compileGroup(string $group, mixed $value, array &$params): ?string
    {
        if (!is_array($value)) {
            throw new MappingException("Criteria '$group' group must be an array");
        }

        $entries = $this->groupEntries($value);
        $compiled = [];

        foreach ($entries as $entry) {
            $result = $this->compile($entry);

            if ($result['sql'] === '') {
                continue;
            }

            $compiled[] = '(' . $result['sql'] . ')';

            foreach ($result['params'] as $param) {
                $params[] = $param;
            }
        }

        if ($compiled === []) {
            return $group === 'OR' ? '1 = 0' : null;
        }

        return '(' . implode($group === 'OR' ? ' OR ' : ' AND ', $compiled) . ')';
    }

    /**
     * @param array<array-key, mixed> $value
     * @return list<array<array-key, mixed>>
     */
    private function groupEntries(array $value): array
    {
        if (array_is_list($value)) {
            $entries = [];

            foreach ($value as $item) {
                if (!is_array($item)) {
                    throw new MappingException('Criteria group items must be arrays');
                }

                $entries[] = $item;
            }

            return $entries;
        }

        $entries = [];

        foreach ($value as $field => $item) {
            if (!is_string($field)) {
                throw new MappingException('Criteria group field names must be strings');
            }

            $entries[] = [$field => $item];
        }

        return $entries;
    }

    /**
     * @param list<mixed> $params
     * @return list<string>
     */
    private function compileField(string $field, mixed $value, array &$params): array
    {
        $resolved = $this->resolveField($field);
        $column = $this->columnSql($resolved);
        $conditions = [];

        if (!is_array($value)) {
            if ($value === null) {
                return [$column . ' IS NULL'];
            }

            $conditions[] = $column . ' = ?';
            $params[] = $this->toDatabase($value, $resolved);

            return $conditions;
        }

        if ($value === []) {
            return ['1 = 0'];
        }

        $operators = $this->normalizeOperators($value);

        if ($operators === null) {
            $placeholders = [];

            foreach (array_values($value) as $item) {
                $placeholders[] = '?';
                $params[] = $this->toDatabase($item, $resolved);
            }

            return [$column . ' IN (' . implode(', ', $placeholders) . ')'];
        }

        foreach ($operators as $operator => $operand) {
            $conditions[] = $this->compileOperator($column, $operator, $operand, $resolved, $params);
        }

        return $conditions;
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<string, mixed>|null null means the array is a plain IN-list
     */
    private function normalizeOperators(array $value): ?array
    {
        if (array_is_list($value)) {
            return null;
        }

        $operators = [];
        $hasOperator = false;
        $hasUnknown = false;

        foreach ($value as $key => $operand) {
            if (!is_string($key)) {
                $hasUnknown = true;
                continue;
            }

            $operator = $this->normalizeOperator($key);

            if ($operator === null) {
                $hasUnknown = true;

                if (str_starts_with(trim($key), '$')) {
                    throw new MappingException("Unknown criteria operator '$key'");
                }

                continue;
            }

            $hasOperator = true;
            $operators[$operator] = $operand;
        }

        if ($hasOperator && $hasUnknown) {
            throw new MappingException('Criteria array mixes operators with unknown or non-operator keys');
        }

        if (!$hasOperator) {
            return null;
        }

        return $operators;
    }

    private function normalizeOperator(string $operator): ?string
    {
        $normalized = strtoupper(trim($operator));
        $normalized = str_starts_with($normalized, '$') ? substr($normalized, 1) : $normalized;
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;

        return match ($normalized) {
            '=', 'EQ' => '=',
            '!=', '<>', 'NE' => '!=',
            '>', 'GT' => '>',
            '>=', 'GTE' => '>=',
            '<', 'LT' => '<',
            '<=', 'LTE' => '<=',
            'IN' => 'IN',
            'NOT IN', 'NIN' => 'NOT IN',
            'LIKE' => 'LIKE',
            'NOT LIKE' => 'NOT LIKE',
            'IS NULL' => 'IS NULL',
            'IS NOT NULL' => 'IS NOT NULL',
            'BETWEEN' => 'BETWEEN',
            'NOT BETWEEN' => 'NOT BETWEEN',
            default => null,
        };
    }

    /**
     * @param array{column: string, type: string, association: ?AssociationMetadata, identifierType: ?string} $resolved
     * @param list<mixed> $params
     */
    private function compileOperator(
        string $column,
        string $operator,
        mixed $operand,
        array $resolved,
        array &$params,
    ): string {
        if ($operator === '=') {
            if ($operand === null) {
                return $column . ' IS NULL';
            }

            $params[] = $this->toDatabase($operand, $resolved);

            return $column . ' = ?';
        }

        if ($operator === '!=') {
            if ($operand === null) {
                return $column . ' IS NOT NULL';
            }

            $params[] = $this->toDatabase($operand, $resolved);

            return $column . ' != ?';
        }

        if (in_array($operator, ['>', '>=', '<', '<='], true)) {
            if ($operand === null) {
                throw new MappingException("Criteria operator '$operator' cannot be used with null");
            }

            $params[] = $this->toDatabase($operand, $resolved);

            return $column . ' ' . $operator . ' ?';
        }

        if ($operator === 'IN' || $operator === 'NOT IN') {
            if (!is_array($operand)) {
                throw new MappingException("Criteria operator '$operator' expects an array value");
            }

            if ($operand === []) {
                return $operator === 'IN' ? '1 = 0' : '1 = 1';
            }

            $placeholders = [];

            foreach ($operand as $item) {
                $placeholders[] = '?';
                $params[] = $this->toDatabase($item, $resolved);
            }

            return $column . ' ' . $operator . ' (' . implode(', ', $placeholders) . ')';
        }

        if ($operator === 'LIKE' || $operator === 'NOT LIKE') {
            if ($operand === null || is_array($operand) || is_object($operand)) {
                throw new MappingException("Criteria operator '$operator' expects a scalar value");
            }

            $params[] = $this->toDatabase($operand, $resolved);

            return $column . ' ' . $operator . ' ?';
        }

        if ($operator === 'IS NULL' || $operator === 'IS NOT NULL') {
            if (!is_bool($operand)) {
                throw new MappingException("Criteria operator '$operator' expects a boolean value");
            }

            $isNull = $operator === 'IS NULL' ? $operand : !$operand;

            return $column . ($isNull ? ' IS NULL' : ' IS NOT NULL');
        }

        if ($operator === 'BETWEEN' || $operator === 'NOT BETWEEN') {
            if (!is_array($operand) || count($operand) !== 2) {
                throw new MappingException("Criteria operator '$operator' expects a two-element array");
            }

            $bounds = array_values($operand);
            $params[] = $this->toDatabase($bounds[0], $resolved);
            $params[] = $this->toDatabase($bounds[1], $resolved);

            return $column . ' ' . $operator . ' ? AND ?';
        }

        throw new MappingException("Unsupported criteria operator '$operator'");
    }

    /**
     * @return array{column: string, type: string, association: ?AssociationMetadata, identifierType: ?string}
     */
    private function resolveField(string $field): array
    {
        $property = $this->metadata->getProperty($field);

        if ($property !== null) {
            return [
                'column' => $property->columnName,
                'type' => $property->type,
                'association' => null,
                'identifierType' => null,
            ];
        }

        $association = $this->metadata->getAssociation($field);

        if ($association !== null && $association->columnName !== null) {
            return [
                'column' => $association->columnName,
                'type' => 'string',
                'association' => $association,
                'identifierType' => $this->entityManager->targetIdentifierType($association),
            ];
        }

        $byColumn = $this->metadata->getPropertyNameByColumn($field);

        if ($byColumn !== null) {
            $property = $this->metadata->properties[$byColumn] ?? null;

            if ($property !== null) {
                return [
                    'column' => $property->columnName,
                    'type' => $property->type,
                    'association' => null,
                    'identifierType' => null,
                ];
            }
        }

        throw new MappingException("Unknown field '$field' for entity '{$this->metadata->className}'");
    }

    /**
     * @param array{column: string, type: string, association: ?AssociationMetadata, identifierType: ?string} $resolved
     */
    private function columnSql(array $resolved): string
    {
        $column = $this->alias !== null
            ? $this->alias . '.' . SqlHelper::quoteColumn($resolved['column'], $this->driver)
            : SqlHelper::quoteColumn($resolved['column'], $this->driver);

        return $column;
    }

    /**
     * @param array{column: string, type: string, association: ?AssociationMetadata, identifierType: ?string} $resolved
     */
    private function toDatabase(mixed $value, array $resolved): mixed
    {
        $association = $resolved['association'];

        if ($association !== null) {
            if (is_object($value)) {
                $identifier = $this->entityManager->associationIdentifier($association, $value);

                if ($identifier['value'] === null) {
                    throw new OrmException(
                        "Association '{$association->propertyName}' object has no identifier",
                    );
                }

                return $identifier['value'];
            }

            return TypeConverter::toDatabase($value, $resolved['identifierType'] ?? 'string');
        }

        return TypeConverter::toDatabase($value, $resolved['type']);
    }
}
