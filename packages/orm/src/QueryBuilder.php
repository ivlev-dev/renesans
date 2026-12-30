<?php

declare(strict_types=1);

namespace Renesans\Orm;

use BackedEnum;
use DateTimeInterface;
use Renesans\Orm\Exception\OrmException;
use Renesans\Orm\Internal\CriteriaCompiler;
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

    /** @var array<string, mixed> */
    private array $setValues = [];

    private bool $withDeleted = false;

    private bool $onlyDeleted = false;

    public function __construct(
        private readonly EntityManager $entityManager,
        string $entityClass,
        string $alias = 'e',
    ) {
        self::assertValidAlias($alias);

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

    public function withDeleted(bool $withDeleted = true): self
    {
        $this->withDeleted = $withDeleted;

        return $this;
    }

    public function onlyDeleted(bool $onlyDeleted = true): self
    {
        $this->onlyDeleted = $onlyDeleted;

        return $this;
    }

    /**
     * @param array<array-key, mixed> $criteria
     */
    public function whereCriteria(array $criteria): self
    {
        $this->whereClauses = [];

        return $this->addCriteriaClause($criteria, 'AND');
    }

    /**
     * @param array<array-key, mixed> $criteria
     */
    public function andWhereCriteria(array $criteria): self
    {
        return $this->addCriteriaClause($criteria, 'AND');
    }

    /**
     * @param array<array-key, mixed> $criteria
     */
    public function orWhereCriteria(array $criteria): self
    {
        return $this->addCriteriaClause($criteria, 'OR');
    }

    public function set(string $field, mixed $value): self
    {
        if (trim($field) === '') {
            throw new OrmException('Update field name must not be empty');
        }

        $metadata = $this->aliases[$this->rootAlias];
        $property = $field;

        if (str_contains($property, '.')) {
            [$prefix, $rest] = explode('.', $property, 2);

            if ($prefix === $this->rootAlias) {
                $property = $rest;
            }
        }

        $column = $metadata->getColumnName($property);

        if ($column === null) {
            $byColumn = $metadata->getPropertyNameByColumn($property);

            if ($byColumn !== null) {
                $column = $metadata->getColumnName($byColumn);
            }
        }

        if ($column === null) {
            throw new OrmException("Unknown field '$field' for entity '{$metadata->className}'");
        }

        $this->setValues[$column] = $value;

        return $this;
    }

    /**
     * Executes a bulk UPDATE for the current where()/andWhere()/orWhere() conditions
     * and returns the number of affected rows.
     *
     * Bulk DML bypasses the UnitOfWork, events, optimistic locking and the identity
     * map; call EntityManager::clear() or detach() if affected entities are managed.
     */
    public function update(): int
    {
        if ($this->setValues === []) {
            throw new OrmException('No fields to update; call set() before update()');
        }

        $this->assertDmlSupported('UPDATE');
        $metadata = $this->aliases[$this->rootAlias];
        $driver = $this->driver;
        $assignments = [];
        $namedParameters = $this->parameters;
        $index = 0;

        foreach ($this->setValues as $column => $value) {
            $key = '__renesans_set_' . $index++;
            $assignments[] = SqlHelper::quoteColumn($column, $driver) . ' = :' . $key;
            $namedParameters[$key] = $value;
        }

        $sql = 'UPDATE ' . SqlHelper::quoteTable($metadata->tableName, $driver)
            . ' SET ' . implode(', ', $assignments);
        $clauses = $this->resolveWhereClauses($metadata);

        if ($clauses !== []) {
            $sql .= ' WHERE ' . $this->buildDmlConditionSql($clauses, $metadata);
        }

        $positional = $this->collectClauseParameters($clauses);
        [$sql, $parameters] = $this->bindParameters($sql, $positional, $namedParameters);

        return $this->entityManager->getConnection()->execute($sql, $parameters)->affectedRows();
    }

    /**
     * Executes a bulk DELETE for the current where()/andWhere()/orWhere() conditions
     * and returns the number of affected rows.
     *
     * Bulk DML bypasses the UnitOfWork, events, cascades, soft-delete handling and
     * the identity map; call EntityManager::clear() or detach() if affected entities
     * are managed.
     */
    public function delete(): int
    {
        if ($this->setValues !== []) {
            throw new OrmException('Cannot call delete() after set(); use a separate QueryBuilder instance');
        }

        $this->assertDmlSupported('DELETE');
        $metadata = $this->aliases[$this->rootAlias];
        $sql = 'DELETE FROM ' . SqlHelper::quoteTable($metadata->tableName, $this->driver);
        $clauses = $this->resolveWhereClauses($metadata);

        if ($clauses !== []) {
            $sql .= ' WHERE ' . $this->buildDmlConditionSql($clauses, $metadata);
        }

        $positional = $this->collectClauseParameters($clauses);
        [$sql, $parameters] = $this->bindParameters($sql, $positional);

        return $this->entityManager->getConnection()->execute($sql, $parameters)->affectedRows();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function paginate(
        int $page = 1,
        int $perPage = Paginator::DEFAULT_PER_PAGE,
        array $options = [],
    ): Paginator {
        return $this->getQuery()->paginate($page, $perPage, $options);
    }

    public function getQuery(): Query
    {
        [$sql, $parameters, $entitySelect] = $this->compile();
        $snapshot = clone $this;

        $countProvider = function () use ($snapshot): int {
            $builder = clone $snapshot;
            $builder->firstResult = null;
            $builder->maxResults = null;
            $builder->orderByParts = [];
            [$innerSql, $innerParameters] = $builder->compile();
            $countSql = 'SELECT COUNT(*) FROM (' . $innerSql . ') AS __renesans_count';
            $value = $this->entityManager->getConnection()->query($countSql, $innerParameters)->scalar();

            return (int) $value;
        };

        $pageProvider = function (int $page, int $perPage) use ($snapshot): array {
            $builder = clone $snapshot;
            $builder->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage);
            [$pageSql, $pageParameters, $pageEntitySelect] = $builder->compile();

            return [$pageSql, $pageParameters, $pageEntitySelect];
        };

        return new Query(
            $this->entityManager,
            $this->aliases[$this->rootAlias],
            $sql,
            $parameters,
            $entitySelect,
            $countProvider,
            $pageProvider,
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
        $builder = clone $this;

        if ($builder->maxResults === null || $builder->maxResults > 1) {
            $builder->maxResults = 1;
        }

        return $builder->getQuery()->getOneOrNullResult();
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
        self::assertValidAlias($alias);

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

    private function hasToManyJoin(): bool
    {
        foreach ($this->joins as $join) {
            if ($join['association']->isToMany()) {
                return true;
            }
        }

        return false;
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

        if ($entitySelect && $this->hasToManyJoin()) {
            return $this->compileToManyEntitySelect();
        }

        $rootMetadata = $this->aliases[$alias];
        $sql = 'SELECT ' . $selectSql . ' FROM ' . SqlHelper::quoteTable($rootMetadata->tableName, $driver) . ' ' . $alias;

        foreach ($this->joins as $join) {
            $sql .= ' ' . $this->buildJoinSql($join, $this->aliases);
        }

        $whereClauses = $this->resolveWhereClauses($rootMetadata);

        if ($whereClauses !== []) {
            $sql .= ' WHERE ' . $this->buildConditionSql($whereClauses, $this->aliases);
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

        $positional = $this->collectClauseParameters($whereClauses);
        $havingPositional = $this->collectClauseParameters($this->havingClauses);

        foreach ($havingPositional as $value) {
            $positional[] = $value;
        }

        [$sql, $parameters] = $this->bindParameters($sql, $positional);

        return [$sql, $parameters, $entitySelect];
    }

    /**
     * @return array{0: string, 1: list<mixed>, 2: bool}
     */
    private function compileToManyEntitySelect(): array
    {
        $driver = $this->driver;
        $alias = $this->rootAlias;
        $rootMetadata = $this->aliases[$alias];
        $candidatesAlias = '__renesans_candidates';
        $rootsAlias = '__renesans_roots';
        $idColumns = $rootMetadata->getIdentifierColumnNames();
        $innerSelect = [];
        $candidateSelect = [];
        $partitionColumns = [];
        $joinConditions = [];

        foreach ($idColumns as $index => $column) {
            $generated = '__renesans_id_' . $index;
            $quoted = $alias . '.' . SqlHelper::quoteColumn($column, $driver);
            $innerSelect[] = $quoted . ' AS ' . $generated;
            $candidateSelect[] = $candidatesAlias . '.' . $generated;
            $partitionColumns[] = $quoted;
            $joinConditions[] = $rootsAlias . '.' . $generated . ' = ' . $quoted;
        }

        $orderParts = $this->parseOrderByParts();
        $resolvedOrders = [];

        foreach ($orderParts as $index => $order) {
            $resolved = $this->replaceIdentifiers($order['expr'], $this->aliases);
            $generated = '__renesans_order_' . $index;
            $resolvedOrders[] = ['expr' => $resolved, 'direction' => $order['direction']];
            $innerSelect[] = $resolved . ' AS ' . $generated;
            $candidateSelect[] = $candidatesAlias . '.' . $generated;
        }

        $windowOrder = '';

        if ($resolvedOrders !== []) {
            $windowParts = [];

            foreach ($resolvedOrders as $order) {
                $windowParts[] = $order['expr'] . ($order['direction'] === null ? '' : ' ' . $order['direction']);
            }

            $windowOrder = ' ORDER BY ' . implode(', ', $windowParts);
        }

        $innerSelect[] = 'ROW_NUMBER() OVER (PARTITION BY ' . implode(', ', $partitionColumns) . $windowOrder
            . ') AS __renesans_row_number';
        $innerSql = 'SELECT ' . implode(', ', $innerSelect)
            . ' FROM ' . SqlHelper::quoteTable($rootMetadata->tableName, $driver) . ' ' . $alias;

        foreach ($this->joins as $join) {
            $innerSql .= ' ' . $this->buildJoinSql($join, $this->aliases);
        }

        $whereClauses = $this->resolveWhereClauses($rootMetadata);

        if ($whereClauses !== []) {
            $innerSql .= ' WHERE ' . $this->buildConditionSql($whereClauses, $this->aliases);
        }

        if ($this->groupByParts !== []) {
            $groupParts = [];

            foreach ($this->groupByParts as $part) {
                $groupParts[] = $this->replaceIdentifiers($part, $this->aliases);
            }

            $innerSql .= ' GROUP BY ' . implode(', ', $groupParts);
        }

        if ($this->havingClauses !== []) {
            $innerSql .= ' HAVING ' . $this->buildConditionSql($this->havingClauses, $this->aliases);
        }

        $derivedSql = 'SELECT ' . implode(', ', $candidateSelect)
            . ' FROM (' . $innerSql . ') ' . $candidatesAlias
            . ' WHERE ' . $candidatesAlias . '.__renesans_row_number = 1';

        if ($resolvedOrders !== []) {
            $derivedSql .= ' ORDER BY ' . $this->buildOrderByAliases($candidatesAlias, $resolvedOrders);
        }

        $derivedSql .= $this->buildLimitOffset();
        $sql = 'SELECT ' . $alias . '.* FROM ' . SqlHelper::quoteTable($rootMetadata->tableName, $driver) . ' ' . $alias
            . ' INNER JOIN (' . $derivedSql . ') ' . $rootsAlias
            . ' ON ' . implode(' AND ', $joinConditions);

        if ($resolvedOrders !== []) {
            $sql .= ' ORDER BY ' . $this->buildOrderByAliases($rootsAlias, $resolvedOrders);
        }

        $positional = $this->collectClauseParameters($whereClauses);
        $havingPositional = $this->collectClauseParameters($this->havingClauses);

        foreach ($havingPositional as $value) {
            $positional[] = $value;
        }

        [$sql, $parameters] = $this->bindParameters($sql, $positional);

        return [$sql, $parameters, true];
    }

    /**
     * @return list<array{expr: string, direction: ?string}>
     */
    private function parseOrderByParts(): array
    {
        $parsed = [];

        foreach ($this->orderByParts as $part) {
            $expr = trim($part);
            $direction = null;
            $matches = [];

            if (preg_match('/^(.*?)\s+(ASC|DESC)$/i', $expr, $matches) === 1) {
                $expr = $matches[1];
                $direction = strtoupper($matches[2]);
            }

            $parsed[] = ['expr' => $expr, 'direction' => $direction];
        }

        return $parsed;
    }

    /**
     * @param list<array{expr: string, direction: ?string}> $orders
     */
    private function buildOrderByAliases(string $tableAlias, array $orders): string
    {
        $parts = [];

        foreach ($orders as $index => $order) {
            $parts[] = $tableAlias . '.__renesans_order_' . $index
                . ($order['direction'] === null ? '' : ' ' . $order['direction']);
        }

        return implode(', ', $parts);
    }

    /**
     * @param array<array-key, mixed> $criteria
     */
    private function addCriteriaClause(array $criteria, string $boolean): self
    {

        $compiled = (new CriteriaCompiler(
            $this->entityManager,
            $this->aliases[$this->rootAlias],
            $this->rootAlias,
        ))->compile($criteria);

        if ($compiled['sql'] === '') {
            return $this;
        }

        $this->whereClauses[] = [
            'expr' => $compiled['sql'],
            'bool' => $boolean,
            'params' => $compiled['params'],
        ];

        return $this;
    }

    private function assertDmlSupported(string $operation): void
    {
        if ($this->joins !== []) {
            throw new OrmException("$operation with joins is not supported");
        }

        if ($this->groupByParts !== [] || $this->havingClauses !== []) {
            throw new OrmException("$operation with GROUP BY/HAVING is not supported");
        }

        if ($this->orderByParts !== [] || $this->firstResult !== null || $this->maxResults !== null) {
            throw new OrmException("$operation with ORDER BY/LIMIT/OFFSET is not supported");
        }
    }

    /**
     * @return list<array{expr: string, bool: string, params: list<mixed>}>
     */
    private function resolveWhereClauses(ClassMetadata $rootMetadata): array
    {
        if ($this->withDeleted && $this->onlyDeleted) {
            throw new OrmException('Options withDeleted and onlyDeleted are mutually exclusive');
        }

        $clauses = $this->whereClauses;
        $softCondition = $this->buildSoftDeleteCondition($rootMetadata);

        if ($softCondition !== null) {
            $clauses[] = ['expr' => $softCondition, 'bool' => 'AND', 'params' => []];
        }

        return $clauses;
    }

    private function buildSoftDeleteCondition(ClassMetadata $metadata): ?string
    {
        if ($metadata->softDeleteProperty === null || $this->withDeleted) {
            return null;
        }

        $column = $metadata->getSoftDeleteColumnName();

        if ($column === null) {
            return null;
        }

        return $this->rootAlias . '.' . SqlHelper::quoteColumn($column, $this->driver)
            . ($this->onlyDeleted ? ' IS NOT NULL' : ' IS NULL');
    }

    /**
     * @param list<array{expr: string, bool: string, params: list<mixed>}> $clauses
     * @return list<mixed>
     */
    private function collectClauseParameters(array $clauses): array
    {
        $positional = [];

        foreach ($clauses as $clause) {
            foreach ($clause['params'] as $value) {
                $positional[] = $value;
            }
        }

        return $positional;
    }

    /**
     * @param list<array{expr: string, bool: string, params: list<mixed>}> $clauses
     */
    private function buildDmlConditionSql(array $clauses, ClassMetadata $metadata): string
    {
        $parts = [];

        foreach ($clauses as $index => $clause) {
            $expr = '(' . $this->replaceDmlIdentifiers($clause['expr'], $metadata) . ')';

            if ($index === 0) {
                $parts[] = $expr;
            } else {
                $parts[] = $clause['bool'] . ' ' . $expr;
            }
        }

        return implode(' ', $parts);
    }

    private function replaceDmlIdentifiers(string $sql, ClassMetadata $metadata): string
    {
        $driver = $this->driver;
        $rootAlias = $this->rootAlias;
        $result = preg_replace_callback(
            '/\b([a-zA-Z_][a-zA-Z0-9_]*)\.(?:"([a-zA-Z_][a-zA-Z0-9_]*)"|`([a-zA-Z_][a-zA-Z0-9_]*)`|([a-zA-Z_][a-zA-Z0-9_]*|\*))/',
            static function (array $matches) use ($metadata, $driver, $rootAlias): string {
                $alias = $matches[1];
                $doubleQuoted = $matches[2] ?? '';
                $backtickQuoted = $matches[3] ?? '';
                $plain = $matches[4] ?? '';
                $property = $doubleQuoted !== '' ? $doubleQuoted : ($backtickQuoted !== '' ? $backtickQuoted : $plain);

                if ($property === '*' || $alias !== $rootAlias) {
                    return $matches[0];
                }

                $column = $metadata->getColumnName($property);

                if ($column === null) {
                    $byColumn = $metadata->getPropertyNameByColumn($property);

                    if ($byColumn === null) {
                        return $matches[0];
                    }

                    $column = $metadata->getColumnName($byColumn);

                    if ($column === null) {
                        return $matches[0];
                    }
                }

                return SqlHelper::quoteColumn($column, $driver);
            },
            $sql,
        );

        return $result ?? $sql;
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
        $length = \strlen($sql);
        $output = '';
        $index = 0;

        while ($index < $length) {
            $span = \strcspn($sql, "'\"`$:/#-", $index);

            if ($span > 0) {
                $segment = \substr($sql, $index, $span);
                $output .= self::replaceIdentifierSegment($segment, $aliases, $driver);
                $index += $span;

                if ($index >= $length) {
                    break;
                }
            }

            $char = $sql[$index];

            if ($char === "'" || $char === '"' || $char === '`') {
                [$chunk, $index] = self::copyQuotedSegment($sql, $index, $char, $char === "'");
                $output .= $chunk;
                continue;
            }

            if ($char === '-' && $index + 1 < $length && $sql[$index + 1] === '-') {
                $end = \strpos($sql, "\n", $index);
                $end = $end === false ? $length : $end + 1;
                $output .= \substr($sql, $index, $end - $index);
                $index = $end;
                continue;
            }

            if ($char === '/' && $index + 1 < $length && $sql[$index + 1] === '*') {
                $end = \strpos($sql, '*/', $index + 2);
                $end = $end === false ? $length : $end + 2;
                $output .= \substr($sql, $index, $end - $index);
                $index = $end;
                continue;
            }

            if ($char === '#') {
                $end = \strpos($sql, "\n", $index);
                $end = $end === false ? $length : $end + 1;
                $output .= \substr($sql, $index, $end - $index);
                $index = $end;
                continue;
            }

            if ($char === '$') {
                $dollar = self::copyDollarSegment($sql, $index, $length);

                if ($dollar !== null) {
                    $output .= $dollar[0];
                    $index = $dollar[1];
                    continue;
                }
            }

            $output .= $char;
            $index++;
        }

        return $output;
    }

    /**
     * @param array<string, ClassMetadata> $aliases
     */
    private static function replaceIdentifierSegment(string $segment, array $aliases, string $driver): string
    {
        $result = \preg_replace_callback(
            '/\b([a-zA-Z_][a-zA-Z0-9_]*)\.([a-zA-Z_][a-zA-Z0-9_]*|\*)\b/',
            static function (array $matches) use ($aliases, $driver): string {
                $alias = $matches[1];
                $property = $matches[2];
                $metadata = $aliases[$alias] ?? null;

                if ($property === '*' || $metadata === null) {
                    return $matches[0];
                }

                $column = $metadata->getColumnName($property);

                if ($column === null) {
                    return $matches[0];
                }

                return $alias . '.' . SqlHelper::quoteColumn($column, $driver);
            },
            $segment,
        );

        return $result ?? $segment;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function copyQuotedSegment(string $sql, int $index, string $quote, bool $allowBackslash): array
    {
        $length = \strlen($sql);
        $start = $index;
        $index++;

        while ($index < $length) {
            $char = $sql[$index];

            if ($char === '\\' && $allowBackslash && $index + 1 < $length) {
                $index += 2;
                continue;
            }

            if ($char === $quote) {
                if ($index + 1 < $length && $sql[$index + 1] === $quote) {
                    $index += 2;
                    continue;
                }

                $index++;

                return [\substr($sql, $start, $index - $start), $index];
            }

            $index++;
        }

        return [\substr($sql, $start), $length];
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private static function copyDollarSegment(string $sql, int $index, int $length): ?array
    {
        if (\preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $matches, 0, $index) !== 1) {
            return null;
        }

        $tag = $matches[0];
        $end = \strpos($sql, $tag, $index + \strlen($tag));

        if ($end === false) {
            return [\substr($sql, $index), $length];
        }

        $end += \strlen($tag);

        return [\substr($sql, $index, $end - $index), $end];
    }

    /**
     * @param list<mixed> $positional
     * @param array<string, mixed>|null $namedParameters
     * @return array{0: string, 1: list<mixed>}
     */
    private function bindParameters(string $sql, array $positional, ?array $namedParameters = null): array
    {
        $parameters = $namedParameters ?? $this->parameters;
        $length = \strlen($sql);
        $output = '';
        $values = [];
        $positionalIndex = 0;
        $index = 0;

        while ($index < $length) {
            $span = \strcspn($sql, "'\"`$:/#-?:", $index);

            if ($span > 0) {
                $output .= \substr($sql, $index, $span);
                $index += $span;

                if ($index >= $length) {
                    break;
                }
            }

            $char = $sql[$index];

            if ($char === "'" || $char === '"' || $char === '`') {
                [$chunk, $index] = self::copyQuotedSegment($sql, $index, $char, $char === "'");
                $output .= $chunk;
                continue;
            }

            if ($char === '-' && $index + 1 < $length && $sql[$index + 1] === '-') {
                $end = \strpos($sql, "\n", $index);
                $end = $end === false ? $length : $end + 1;
                $output .= \substr($sql, $index, $end - $index);
                $index = $end;
                continue;
            }

            if ($char === '/' && $index + 1 < $length && $sql[$index + 1] === '*') {
                $end = \strpos($sql, '*/', $index + 2);
                $end = $end === false ? $length : $end + 2;
                $output .= \substr($sql, $index, $end - $index);
                $index = $end;
                continue;
            }

            if ($char === '#') {
                $end = \strpos($sql, "\n", $index);
                $end = $end === false ? $length : $end + 1;
                $output .= \substr($sql, $index, $end - $index);
                $index = $end;
                continue;
            }

            if ($char === '$') {
                $dollar = self::copyDollarSegment($sql, $index, $length);

                if ($dollar !== null) {
                    $output .= $dollar[0];
                    $index = $dollar[1];
                    continue;
                }
            }

            if ($char === ':' && $index + 1 < $length && $sql[$index + 1] === ':') {
                $output .= '::';
                $index += 2;
                continue;
            }

            if ($char === ':' && $index + 1 < $length && (ctype_alpha($sql[$index + 1]) || $sql[$index + 1] === '_')) {
                $start = $index + 2;
                $identifierLength = \strspn($sql, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_', $start);
                $end = $start + $identifierLength;
                $name = \substr($sql, $index + 1, $end - $index - 1);

                if (!\array_key_exists($name, $parameters)) {
                    throw new OrmException("Unknown query parameter ':$name'");
                }

                $output .= '?';
                $values[] = $this->normalizeParameter($parameters[$name]);
                $index = $end;
                continue;
            }

            if ($char === '?') {
                if (!\array_key_exists($positionalIndex, $positional)) {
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

    private static function assertValidAlias(string $alias): void
    {
        if (trim($alias) === '') {
            throw new OrmException('QueryBuilder alias must not be empty');
        }

        if (\preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            throw new OrmException("Invalid QueryBuilder alias '{$alias}'");
        }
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
