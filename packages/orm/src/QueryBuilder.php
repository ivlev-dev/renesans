<?php

declare(strict_types=1);

namespace Renesans\Orm;

use BackedEnum;
use DateTimeInterface;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Internal\SqlHelper;
use Renesans\Orm\Metadata\AssociationMetadata;
use Renesans\Orm\Metadata\ClassMetadata;
use WeakMap;

final class QueryBuilder
{
    private const MAX_CACHED_IDENTIFIER_SQL = 256;

    /** @var WeakMap<ClassMetadata, array<string, string>>|null */
    private static ?WeakMap $identifierSqlCache = null;

    private readonly string $driver;

    private readonly string $rootAlias;

    /** @var array<string, ClassMetadata> */
    private array $aliases = [];

    private ?string $selectExpr = null;

    /** @var list<string> */
    private array $addSelects = [];

    /**
     * @var list<array{
     *     type: string,
     *     baseAlias: string,
     *     association: AssociationMetadata,
     *     alias: string,
     *     condition: ?string
     * }>
     */
    private array $joins = [];

    /** @var list<array{expr: string, bool: string, params: list<mixed>}> */
    private array $whereClauses = [];

    /** @var list<array{expr: string, bool: string, params: list<mixed>}> */
    private array $havingClauses = [];

    /** @var array<string, mixed> */
    private array $parameters = [];

    /** @var list<string> */
    private array $orderByParts = [];

    /** @var list<string> */
    private array $groupByParts = [];

    private ?int $firstResult = null;

    private ?int $maxResults = null;

    public function __construct(
        private readonly EntityManager $entityManager,
        string $entityClass,
        string $alias = 'e',
    ) {
        if (trim($alias) === '') {
            throw new OrmException('QueryBuilder alias must not be empty');
        }

        $metadata = $this->entityManager->getClassMetadata($entityClass);
        $this->driver = SqlHelper::normalizeDriver($this->entityManager->getConnection()->getDriverName());
        $this->rootAlias = $alias;
        $this->aliases[$alias] = $metadata;
    }

    public function select(?string $expr = null): self
    {
        $this->selectExpr = $expr;

        return $this;
    }

    public function addSelect(string $expr): self
    {
        $this->addSelects[] = $expr;

        return $this;
    }

    public function join(string $association, string $alias, ?string $conditionType = null, ?string $condition = null): self
    {
        return $this->addJoin($association, $alias, $conditionType ?? 'INNER', $condition);
    }

    public function innerJoin(string $association, string $alias, ?string $condition = null): self
    {
        return $this->addJoin($association, $alias, 'INNER', $condition);
    }

    public function leftJoin(string $association, string $alias, ?string $condition = null): self
    {
        return $this->addJoin($association, $alias, 'LEFT', $condition);
    }

    public function where(string $expr, mixed ...$params): self
    {
        $this->whereClauses = [];

        return $this->andWhere($expr, ...$params);
    }

    public function andWhere(string $expr, mixed ...$params): self
    {
        $this->whereClauses[] = ['expr' => $expr, 'bool' => 'AND', 'params' => array_values($params)];

        return $this;
    }

    public function orWhere(string $expr, mixed ...$params): self
    {
        $this->whereClauses[] = ['expr' => $expr, 'bool' => 'OR', 'params' => array_values($params)];

        return $this;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function setParameters(array $params): self
    {
        foreach ($params as $name => $value) {
            $this->setParameter((string) $name, $value);
        }

        return $this;
    }

    public function setParameter(string $name, mixed $value): self
    {
        $this->parameters[ltrim($name, ':')] = $value;

        return $this;
    }

    public function orderBy(string $expr, ?string $direction = null): self
    {
        $this->orderByParts = [];

        return $this->addOrderBy($expr, $direction);
    }

    public function addOrderBy(string $expr, ?string $direction = null): self
    {
        if ($direction !== null) {
            $upper = strtoupper($direction);

            if ($upper !== 'ASC' && $upper !== 'DESC') {
                throw new OrmException("Invalid order direction '$direction'");
            }

            $this->orderByParts[] = $expr . ' ' . $upper;
        } else {
            $this->orderByParts[] = $expr;
        }

        return $this;
    }

    public function groupBy(string $expr): self
    {
        $this->groupByParts = [];

        return $this->addGroupBy($expr);
    }

    public function addGroupBy(string $expr): self
    {
        $this->groupByParts[] = $expr;

        return $this;
    }

    public function having(string $expr, mixed ...$params): self
    {
        $this->havingClauses = [];

        return $this->andHaving($expr, ...$params);
    }

    public function andHaving(string $expr, mixed ...$params): self
    {
        $this->havingClauses[] = ['expr' => $expr, 'bool' => 'AND', 'params' => array_values($params)];

        return $this;
    }

    public function orHaving(string $expr, mixed ...$params): self
    {
        $this->havingClauses[] = ['expr' => $expr, 'bool' => 'OR', 'params' => array_values($params)];

        return $this;
    }

    public function setFirstResult(?int $firstResult): self
    {
        if ($firstResult !== null && $firstResult < 0) {
            throw new OrmException('First result must not be negative');
        }

        $this->firstResult = $firstResult;

        return $this;
    }

    public function setMaxResults(?int $maxResults): self
    {
        if ($maxResults !== null && $maxResults < 0) {
            throw new OrmException('Max results must not be negative');
        }

        $this->maxResults = $maxResults;

        return $this;
    }

    public function getQuery(): Query
    {
        [$sql, $parameters, $entitySelect] = $this->compile();

        return new Query(
            $this->entityManager,
            $this->aliases[$this->rootAlias],
            $sql,
            $parameters,
            $entitySelect,
        );
    }

    public function getSQL(): string
    {
        return $this->getQuery()->getSQL();
    }

    /**
     * @return list<mixed>
     */
    public function getParameters(): array
    {
        return $this->getQuery()->getParameters();
    }

    /**
     * @return array<int, mixed>
     */
    public function getResult(): array
    {
        return $this->getQuery()->getResult();
    }

    public function getOneOrNullResult(): ?object
    {
        return $this->getQuery()->getOneOrNullResult();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getArrayResult(): array
    {
        return $this->getQuery()->getArrayResult();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getScalarResult(): array
    {
        return $this->getQuery()->getScalarResult();
    }

    public function getSingleScalarResult(): mixed
    {
        return $this->getQuery()->getSingleScalarResult();
    }

    private function addJoin(string $association, string $alias, string $conditionType, ?string $condition): self
    {
        if (trim($alias) === '') {
            throw new OrmException('Join alias must not be empty');
        }

        if (isset($this->aliases[$alias])) {
            throw new OrmException("Join alias '$alias' is already used");
        }

        $baseAlias = $this->rootAlias;
        $associationName = $association;

        if (str_contains($association, '.')) {
            [$prefix, $rest] = explode('.', $association, 2);

            if (isset($this->aliases[$prefix])) {
                $baseAlias = $prefix;
                $associationName = $rest;
            }
        }

        $baseMetadata = $this->aliases[$baseAlias] ?? null;

        if ($baseMetadata === null) {
            throw new OrmException("Unknown alias '$baseAlias' in join");
        }

        $associationMetadata = $baseMetadata->getAssociation($associationName);

        if ($associationMetadata === null) {
            throw new OrmException(
                "Association '$associationName' does not exist on entity '{$baseMetadata->className}'",
            );
        }

        $upper = strtoupper($conditionType);

        if ($upper !== 'INNER' && $upper !== 'LEFT') {
            throw new OrmException("Invalid join condition type '$conditionType'");
        }

        $targetMetadata = $this->entityManager->getClassMetadata($associationMetadata->targetEntity);
        $this->aliases[$alias] = $targetMetadata;

        $this->joins[] = [
            'type' => $upper,
            'baseAlias' => $baseAlias,
            'association' => $associationMetadata,
            'alias' => $alias,
            'condition' => $condition,
        ];

        return $this;
    }

    /**
     * @return array{0: string, 1: list<mixed>, 2: bool}
     */
    private function compile(): array
    {
        $driver = $this->driver;
        $alias = $this->rootAlias;
        $defaultSelect = $this->selectExpr === null && $this->addSelects === [];
        $selectExpr = $this->selectExpr;
        $entitySelect = $defaultSelect;

        if ($selectExpr !== null) {
            $trimmed = trim($selectExpr);
            $isRootSelect = $trimmed === $alias || $trimmed === $alias . '.*';

            if ($isRootSelect && $this->addSelects === []) {
                $entitySelect = true;
                $selectExpr = $alias . '.*';
            } elseif (!$isRootSelect) {
                $entitySelect = false;
            }
        }

        if ($defaultSelect) {
            $selectSql = $alias . '.*';
        } else {
            $selectSql = $this->replaceIdentifiers((string) $selectExpr, $this->aliases);

            if ($selectSql === '') {
                $selectSql = $alias . '.*';
            }

            foreach ($this->addSelects as $add) {
                $selectSql .= ', ' . $this->replaceIdentifiers($add, $this->aliases);
            }
        }

        $rootMetadata = $this->aliases[$alias];
        $sql = 'SELECT ' . $selectSql . ' FROM ' . SqlHelper::quoteTable($rootMetadata->tableName, $driver) . ' ' . $alias;

        foreach ($this->joins as $join) {
            $sql .= ' ' . $this->buildJoinSql($join, $this->aliases);
        }

        if ($this->whereClauses !== []) {
            $sql .= ' WHERE ' . $this->buildConditionSql($this->whereClauses, $this->aliases);
        }

        if ($this->groupByParts !== []) {
            $groupParts = [];

            foreach ($this->groupByParts as $part) {
                $groupParts[] = $this->replaceIdentifiers($part, $this->aliases);
            }

            $sql .= ' GROUP BY ' . implode(', ', $groupParts);
        }

        if ($this->havingClauses !== []) {
            $sql .= ' HAVING ' . $this->buildConditionSql($this->havingClauses, $this->aliases);
        }

        if ($this->orderByParts !== []) {
            $orderParts = [];

            foreach ($this->orderByParts as $part) {
                $orderParts[] = $this->replaceIdentifiers($part, $this->aliases);
            }

            $sql .= ' ORDER BY ' . implode(', ', $orderParts);
        }

        $sql .= $this->buildLimitOffset();

        $positional = [];

        foreach ($this->whereClauses as $clause) {
            foreach ($clause['params'] as $value) {
                $positional[] = $value;
            }
        }

        foreach ($this->havingClauses as $clause) {
            foreach ($clause['params'] as $value) {
                $positional[] = $value;
            }
        }

        [$sql, $parameters] = $this->bindParameters($sql, $positional);

        return [$sql, $parameters, $entitySelect];
    }

    /**
     * @param array{
     *     type: string,
     *     baseAlias: string,
     *     association: AssociationMetadata,
     *     alias: string,
     *     condition: ?string
     * } $join
     * @param array<string, ClassMetadata> $aliases
     */
    private function buildJoinSql(array $join, array $aliases): string
    {
        $driver = $this->driver;
        $baseAlias = $join['baseAlias'];
        $baseMetadata = $aliases[$baseAlias];
        $targetAlias = $join['alias'];
        $targetMetadata = $aliases[$targetAlias];
        $association = $join['association'];
        $type = $join['type'];
        $baseIdColumn = $this->singleIdColumn($baseMetadata);
        $targetIdColumn = $this->singleIdColumn($targetMetadata);

        if ($association->type === AssociationMetadata::MANY_TO_MANY) {
            if ($association->joinTable === null || $association->joinColumns === [] || $association->inverseJoinColumns === []) {
                throw new OrmException("ManyToMany association '{$association->propertyName}' is missing join table configuration");
            }

            if ($association->owning) {
                $ownerColumn = $association->joinColumns[0];
                $targetColumn = $association->inverseJoinColumns[0];
            } else {
                $ownerColumn = $association->inverseJoinColumns[0];
                $targetColumn = $association->joinColumns[0];
            }

            $joinAlias = 'jt_' . $targetAlias;
            $sql = ' ' . $type . ' JOIN ' . SqlHelper::quoteTable($association->joinTable, $driver) . ' ' . $joinAlias
                . ' ON ' . $joinAlias . '.' . SqlHelper::quoteColumn($ownerColumn, $driver)
                . ' = ' . $baseAlias . '.' . SqlHelper::quoteColumn($baseIdColumn, $driver);

            if ($join['condition'] !== null) {
                $sql .= ' AND (' . $this->replaceIdentifiers($join['condition'], $aliases) . ')';
            }

            $sql .= ' ' . $type . ' JOIN ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver) . ' ' . $targetAlias
                . ' ON ' . $targetAlias . '.' . SqlHelper::quoteColumn($targetIdColumn, $driver)
                . ' = ' . $joinAlias . '.' . SqlHelper::quoteColumn($targetColumn, $driver);

            return $sql;
        }

        $sql = ' ' . $type . ' JOIN ' . SqlHelper::quoteTable($targetMetadata->tableName, $driver) . ' ' . $targetAlias;

        if ($association->columnName !== null) {
            $on = $targetAlias . '.' . SqlHelper::quoteColumn($targetIdColumn, $driver)
                . ' = ' . $baseAlias . '.' . SqlHelper::quoteColumn($association->columnName, $driver);
        } elseif ($association->mappedBy !== null) {
            $owningAssociation = $targetMetadata->getAssociation($association->mappedBy);

            if ($owningAssociation === null || $owningAssociation->columnName === null) {
                throw new OrmException("Association '{$association->propertyName}' has invalid mappedBy");
            }

            $on = $baseAlias . '.' . SqlHelper::quoteColumn($baseIdColumn, $driver)
                . ' = ' . $targetAlias . '.' . SqlHelper::quoteColumn($owningAssociation->columnName, $driver);
        } else {
            throw new OrmException("Cannot join association '{$association->propertyName}'");
        }

        $sql .= ' ON ' . $on;

        if ($join['condition'] !== null) {
            $sql .= ' AND (' . $this->replaceIdentifiers($join['condition'], $aliases) . ')';
        }

        return $sql;
    }

    /**
     * @param list<array{expr: string, bool: string, params: list<mixed>}> $clauses
     * @param array<string, ClassMetadata> $aliases
     */
    private function buildConditionSql(array $clauses, array $aliases): string
    {
        $parts = [];

        foreach ($clauses as $index => $clause) {
            $expr = '(' . $this->replaceIdentifiers($clause['expr'], $aliases) . ')';

            if ($index === 0) {
                $parts[] = $expr;
            } else {
                $parts[] = $clause['bool'] . ' ' . $expr;
            }
        }

        return implode(' ', $parts);
    }

    /**
     * @param array<string, ClassMetadata> $aliases
     */
    private function replaceIdentifiers(string $sql, array $aliases): string
    {
        if (count($aliases) !== 1) {
            return $this->replaceIdentifiersUncached($sql, $aliases);
        }

        $alias = array_key_first($aliases);
        $metadata = $aliases[$alias];
        $cacheKey = $this->driver . "\0" . (string) $alias . "\0" . $sql;
        self::$identifierSqlCache ??= new WeakMap();
        $entries = self::$identifierSqlCache[$metadata] ?? [];

        if (isset($entries[$cacheKey])) {
            return $entries[$cacheKey];
        }

        $resolved = $this->replaceIdentifiersUncached($sql, $aliases);

        if (count($entries) >= self::MAX_CACHED_IDENTIFIER_SQL) {
            array_shift($entries);
        }

        $entries[$cacheKey] = $resolved;
        self::$identifierSqlCache[$metadata] = $entries;

        return $resolved;
    }

    /**
     * @param array<string, ClassMetadata> $aliases
     */
    private function replaceIdentifiersUncached(string $sql, array $aliases): string
    {
        $driver = $this->driver;

        $result = preg_replace_callback(
            '/\b([a-zA-Z_][a-zA-Z0-9_]*)\.([a-zA-Z_][a-zA-Z0-9_]*|\*)\b/',
            static function (array $matches) use ($aliases, $driver): string {
                $alias = $matches[1];
                $property = $matches[2];

                if ($property === '*') {
                    return $matches[0];
                }

                $metadata = $aliases[$alias] ?? null;

                if ($metadata === null) {
                    return $matches[0];
                }

                $column = $metadata->getColumnName($property);

                if ($column === null) {
                    return $matches[0];
                }

                return $alias . '.' . SqlHelper::quoteColumn($column, $driver);
            },
            $sql,
        );

        return $result ?? $sql;
    }

    /**
     * @param list<mixed> $positional
     * @return array{0: string, 1: list<mixed>}
     */
    private function bindParameters(string $sql, array $positional): array
    {
        $length = strlen($sql);
        $output = '';
        $values = [];
        $positionalIndex = 0;
        $index = 0;

        while ($index < $length) {
            $span = strcspn($sql, "'\"`:?", $index);

            if ($span > 0) {
                $output .= substr($sql, $index, $span);
                $index += $span;

                if ($index >= $length) {
                    break;
                }
            }

            $char = $sql[$index];

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $output .= $char;
                $index++;

                while ($index < $length) {
                    $position = strpos($sql, $quote, $index);

                    if ($position === false) {
                        $output .= substr($sql, $index);
                        $index = $length;
                        break;
                    }

                    $output .= substr($sql, $index, $position - $index + 1);
                    $index = $position + 1;

                    if ($index < $length && $sql[$index] === $quote) {
                        $output .= $quote;
                        $index++;

                        continue;
                    }

                    break;
                }

                continue;
            }

            if ($char === ':' && $index + 1 < $length && $sql[$index + 1] === ':') {
                $output .= '::';
                $index += 2;

                continue;
            }

            if ($char === ':' && $index + 1 < $length && (ctype_alpha($sql[$index + 1]) || $sql[$index + 1] === '_')) {
                $start = $index + 2;
                $identifierLength = strspn($sql, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_', $start);
                $end = $start + $identifierLength;
                $name = substr($sql, $index + 1, $end - $index - 1);

                if (!array_key_exists($name, $this->parameters)) {
                    throw new OrmException("Unknown query parameter ':$name'");
                }

                $output .= '?';
                $values[] = $this->normalizeParameter($this->parameters[$name]);
                $index = $end;

                continue;
            }

            if ($char === '?') {
                if (!array_key_exists($positionalIndex, $positional)) {
                    throw new OrmException('Missing positional query parameter at index ' . $positionalIndex);
                }

                $output .= '?';
                $values[] = $this->normalizeParameter($positional[$positionalIndex]);
                $positionalIndex++;
                $index++;

                continue;
            }

            $output .= $char;
            $index++;
        }

        return [$output, $values];
    }

    private function normalizeParameter(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if (is_array($value)) {
            throw new OrmException('Array query parameters are not supported; use multiple placeholders');
        }

        if (is_object($value)) {
            throw new OrmException('Object query parameters are not supported: ' . $value::class);
        }

        return $value;
    }

    private function singleIdColumn(ClassMetadata $metadata): string
    {
        if (count($metadata->idProperties) !== 1) {
            throw new OrmException(
                "Entity '{$metadata->className}' requires a single identifier for joins",
            );
        }

        return $metadata->properties[$metadata->idProperties[0]]->columnName;
    }

    private function buildLimitOffset(): string
    {
        $sql = '';

        if ($this->maxResults !== null) {
            $sql .= ' LIMIT ' . $this->maxResults;
        }

        if ($this->firstResult !== null && $this->firstResult > 0) {
            if ($this->maxResults === null) {
                if ($this->driver === 'mysql') {
                    $sql .= ' LIMIT 18446744073709551615 OFFSET ' . $this->firstResult;
                } elseif ($this->driver === 'sqlite') {
                    $sql .= ' LIMIT -1 OFFSET ' . $this->firstResult;
                } else {
                    $sql .= ' OFFSET ' . $this->firstResult;
                }
            } else {
                $sql .= ' OFFSET ' . $this->firstResult;
            }
        }

        return $sql;
    }
}
